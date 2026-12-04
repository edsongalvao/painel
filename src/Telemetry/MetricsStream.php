<?php

declare(strict_types=1);

namespace Panel\Telemetry;

/**
 * Stream de métricas por Server-Sent Events.
 *
 * A conexão é deliberadamente curta: o servidor entrega os eventos por um
 * tempo limitado e o navegador reabre a conexão com recuo exponencial. Isso
 * mantém o worker do FrankenPHP livre e evita consumidores duplicados.
 *
 * O limite de assinantes é compartilhado entre os workers por um contador em
 * arquivo. Ele não pode ser um estado estático: no modo Worker o FrankenPHP
 * usa threads, e cada thread tem o seu próprio estado PHP — um contador
 * estático contaria assinantes por thread e o limite nunca seria atingido.
 * O `flock` serializa a leitura e a escrita entre threads e processos.
 */
final class MetricsStream
{
    public const MAX_DURATION_SECONDS = 20;

    public const INTERVAL_SECONDS = 2;

    public const HEARTBEAT_SECONDS = 5;

    public const MAX_PER_USER = 2;

    /** Contagem vencida é descartada: um worker morto não pode segurar vaga. */
    private const EXPIRY_SECONDS = 120;

    private string $stateDir;

    public function __construct(
        private readonly int $maxDuration = self::MAX_DURATION_SECONDS,
        private readonly int $interval = self::INTERVAL_SECONDS,
        private readonly int $heartbeat = self::HEARTBEAT_SECONDS,
        ?string $stateDir = null,
    ) {
        $this->stateDir = rtrim($stateDir ?? (sys_get_temp_dir() . '/tinypanel-streams'), '/');
    }

    /**
     * Diretório onde o contador de assinantes é mantido.
     */
    public function stateDirectory(): string
    {
        return $this->stateDir;
    }

    /**
     * Reserva uma vaga de assinante para o usuário.
     */
    public function acquire(int $userId): bool
    {
        $handle = $this->openCounter($userId);

        if ($handle === null) {
            return false;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                fclose($handle);

                return false;
            }

            $state = $this->readState($handle);
            $count = $state['count'];
            $updated = $state['updated'];

            if ($updated === null || (time() - $updated) > self::EXPIRY_SECONDS) {
                $count = 0;
            }

            if ($count >= self::MAX_PER_USER) {
                flock($handle, LOCK_UN);
                fclose($handle);

                return false;
            }

            $this->writeState($handle, $count + 1);
            flock($handle, LOCK_UN);
            fclose($handle);

            return true;
        } catch (\Throwable) {
            fclose($handle);

            return false;
        }
    }

    public function release(int $userId): void
    {
        $handle = $this->openCounter($userId);

        if ($handle === null) {
            return;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                fclose($handle);

                return;
            }

            $state = $this->readState($handle);
            $count = max(0, $state['count'] - 1);

            $this->writeState($handle, $count);
            flock($handle, LOCK_UN);
            fclose($handle);
        } catch (\Throwable) {
            fclose($handle);
        }
    }

    /**
     * Assinantes ativos registrados para o usuário.
     */
    public function activeFor(int $userId): int
    {
        $handle = $this->openCounter($userId);

        if ($handle === null) {
            return 0;
        }

        try {
            if (!flock($handle, LOCK_SH)) {
                fclose($handle);

                return 0;
            }

            $state = $this->readState($handle);
            flock($handle, LOCK_UN);
            fclose($handle);

            if ($state['updated'] === null || (time() - $state['updated']) > self::EXPIRY_SECONDS) {
                return 0;
            }

            return $state['count'];
        } catch (\Throwable) {
            fclose($handle);

            return 0;
        }
    }

    /**
     * Frames SSE do stream.
     *
     * @param callable(): array<string, mixed> $payload Produz o conteúdo de cada evento
     * @param int $limit Número máximo de eventos, usado nos testes
     *
     * @return \Generator<int, string>
     */
    public function frames(callable $payload, int $limit = PHP_INT_MAX): \Generator
    {
        $started = time();
        $lastBeat = $started;
        $sent = 0;

        while ($sent < $limit) {
            if ($this->maxDuration > 0 && (time() - $started) >= $this->maxDuration) {
                break;
            }

            $data = json_encode(
                $payload(),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );

            yield "event: metrics\ndata: " . ($data === false ? '{}' : $data) . "\n\n";
            $sent++;

            if ((time() - $lastBeat) >= $this->heartbeat) {
                yield ": heartbeat\n\n";
                $lastBeat = time();
            }

            if (connection_aborted() !== 0) {
                break;
            }

            if ($this->interval > 0) {
                sleep($this->interval);
            }
        }
    }

    /**
     * @return resource|null
     */
    private function openCounter(int $userId)
    {
        if (!is_dir($this->stateDir) && !@mkdir($this->stateDir, 0750, true) && !is_dir($this->stateDir)) {
            return null;
        }

        $path = $this->stateDir . '/' . $userId . '.json';
        $handle = @fopen($path, 'c+');

        if ($handle === false) {
            return null;
        }

        @chmod($path, 0640);

        return $handle;
    }

    /**
     * @param resource $handle
     *
     * @return array{count: int, updated: int|null}
     */
    private function readState($handle): array
    {
        rewind($handle);
        $contents = stream_get_contents($handle);

        if ($contents === false || $contents === '') {
            return ['count' => 0, 'updated' => null];
        }

        $decoded = json_decode($contents, true);

        if (!is_array($decoded)) {
            return ['count' => 0, 'updated' => null];
        }

        return [
            'count' => (int) ($decoded['count'] ?? 0),
            'updated' => isset($decoded['updated']) ? (int) $decoded['updated'] : null,
        ];
    }

    /**
     * @param resource $handle
     */
    private function writeState($handle, int $count): void
    {
        $payload = json_encode(['count' => $count, 'updated' => time()]);

        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, $payload === false ? '{}' : $payload);
        fflush($handle);
    }
}

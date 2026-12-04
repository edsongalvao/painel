<?php

declare(strict_types=1);

namespace Panel\Telemetry;

/**
 * Stream de métricas por Server-Sent Events.
 *
 * A conexão é deliberadamente curta: o servidor entrega os eventos por um
 * tempo limitado e o navegador reabre a conexão com recuo exponencial. Isso
 * mantém o worker do FrankenPHP livre e evita consumidores duplicados.
 */
final class MetricsStream
{
    public const MAX_DURATION_SECONDS = 20;

    public const INTERVAL_SECONDS = 2;

    public const HEARTBEAT_SECONDS = 5;

    public const MAX_PER_USER = 2;

    /** @var array<int, int> Assinantes ativos por usuário, no processo. */
    private static array $active = [];

    public function __construct(
        private readonly int $maxDuration = self::MAX_DURATION_SECONDS,
        private readonly int $interval = self::INTERVAL_SECONDS,
        private readonly int $heartbeat = self::HEARTBEAT_SECONDS,
    ) {
    }

    /**
     * Reserva uma vaga de assinante para o usuário.
     */
    public function acquire(int $userId): bool
    {
        $current = self::$active[$userId] ?? 0;

        if ($current >= self::MAX_PER_USER) {
            return false;
        }

        self::$active[$userId] = $current + 1;

        return true;
    }

    public function release(int $userId): void
    {
        $current = self::$active[$userId] ?? 0;

        if ($current <= 1) {
            unset(self::$active[$userId]);

            return;
        }

        self::$active[$userId] = $current - 1;
    }

    public function activeFor(int $userId): int
    {
        return self::$active[$userId] ?? 0;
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
}

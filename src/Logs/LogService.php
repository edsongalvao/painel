<?php

declare(strict_types=1);

namespace Panel\Logs;

use Panel\Database\Database;
use Panel\Docker\DockerService;
use Panel\Security\EnvCipher;
use InvalidArgumentException;
use RuntimeException;

final class LogService
{
    private const SYSTEM_LOGS = [
        'syslog' => '/var/log/syslog',
        'auth' => '/var/log/auth.log',
    ];

    public function __construct(
        private readonly Database $database,
        private readonly DockerService $docker,
        private readonly EnvCipher $cipher
    ) {
    }

    public function read(string $source, int $tail = 100, string $filter = '', ?string $container = null): array
    {
        $tail = max(1, min(200, $tail));
        if (strlen($filter) > 200) {
            throw new InvalidArgumentException('Filtro de log excede 200 caracteres.');
        }

        if (isset(self::SYSTEM_LOGS[$source])) {
            $lines = $this->readSystemLog(self::SYSTEM_LOGS[$source], $tail);
        } elseif ($source === 'docker') {
            if ($container === null || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$/', $container)) {
                throw new InvalidArgumentException('Informe um nome de container válido.');
            }
            $lines = preg_split('/\R/', $this->docker->logs($container, $tail)) ?: [];
        } else {
            throw new InvalidArgumentException('Fonte de logs inválida.');
        }

        $lines = $this->redact($lines);
        if ($filter !== '') {
            $lines = array_values(array_filter(
                $lines,
                static fn (string $line): bool => stripos($line, $filter) !== false
            ));
        }
        return [
            'source' => $source,
            'container' => $source === 'docker' ? $container : null,
            'lines' => array_slice($lines, -$tail),
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    private function readSystemLog(string $path, int $tail): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Fonte de log indisponível.');
        }
        $process = proc_open(
            ['/usr/bin/tail', '-n', (string) $tail, '--', $path],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Não foi possível ler o log do sistema.');
        }
        $output = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($status !== 0) {
            throw new RuntimeException('Falha ao ler o log do sistema.');
        }
        return preg_split('/\R/', trim((string) $output)) ?: [];
    }

    private function redact(array $lines): array
    {
        $secrets = [];
        $apps = $this->database->pdo()->query(
            'SELECT env_ciphertext FROM apps WHERE env_ciphertext IS NOT NULL'
        )->fetchAll();
        foreach ($apps as $app) {
            $env = $this->cipher->decrypt((string) $app['env_ciphertext']);
            foreach (preg_split('/\R/', $env) ?: [] as $entry) {
                $separator = strpos($entry, '=');
                if ($separator !== false) {
                    $value = trim(substr($entry, $separator + 1), " \t\"'");
                    if (strlen($value) >= 4) {
                        $secrets[] = $value;
                    }
                }
            }
        }

        $databases = $this->database->pdo()->query(
            'SELECT credentials_ciphertext FROM databases WHERE credentials_ciphertext IS NOT NULL'
        )->fetchAll();
        foreach ($databases as $database) {
            $credentials = json_decode(
                $this->cipher->decrypt((string) $database['credentials_ciphertext']),
                true
            );
            if (is_array($credentials)) {
                foreach ($credentials as $value) {
                    if (is_string($value) && strlen($value) >= 4) {
                        $secrets[] = $value;
                    }
                }
            }
        }

        $secrets = array_values(array_unique($secrets));
        usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        if ($secrets === []) {
            return $lines;
        }
        return array_map(
            static fn (string $line): string => str_replace($secrets, '[REDACTED]', $line),
            $lines
        );
    }
}

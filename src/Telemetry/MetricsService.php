<?php

declare(strict_types=1);

namespace Panel\Telemetry;

final class MetricsService
{
    private static int $activeSubscribers = 0;
    private const MAX_SUBSCRIBERS = 10;

    public function acquireSubscriber(): bool
    {
        if (self::$activeSubscribers >= self::MAX_SUBSCRIBERS) {
            return false;
        }
        self::$activeSubscribers++;
        return true;
    }

    public function releaseSubscriber(): void
    {
        if (self::$activeSubscribers > 0) {
            self::$activeSubscribers--;
        }
    }

    public function read(): array
    {
        $memory = $this->memory();
        $disk = $this->disk();
        $load = function_exists('sys_getloadavg') ? \sys_getloadavg() : [0.0, 0.0, 0.0];

        return [
            'cpu_percent' => $this->cpuPercent(),
            'ram_used_mb' => $memory['used_mb'],
            'ram_total_mb' => $memory['total_mb'],
            'ram_percent' => $memory['percent'],
            'swap_used_mb' => $memory['swap_used_mb'],
            'swap_total_mb' => $memory['swap_total_mb'],
            'swap_percent' => $memory['swap_percent'],
            'disk_used_gb' => $disk['used_gb'],
            'disk_total_gb' => $disk['total_gb'],
            'disk_percent' => $disk['percent'],
            'load_1m' => (float) ($load[0] ?? 0),
            'load_5m' => (float) ($load[1] ?? 0),
            'load_15m' => (float) ($load[2] ?? 0),
            'sampled_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    public function status(): array
    {
        return [
            'panel' => 'ok',
            'docker' => $this->commandAvailable('/usr/bin/docker', ['info']) ? 'ok' : 'degraded',
            'firewall' => $this->commandAvailable('/usr/sbin/ufw', ['status']) ? 'ok' : 'degraded',
            'proxy' => $this->proxyStatus(),
        ];
    }

    public function history(\Panel\Database\Database $database): array
    {
        $stmt = $database->pdo()->prepare(
            'SELECT sampled_at, cpu_percent, ram_used_mb, ram_percent,
                    swap_used_mb, swap_percent, disk_used_gb, disk_percent,
                    load_1m, load_5m, load_15m
             FROM metric_samples
             WHERE sampled_at >= :threshold
             ORDER BY sampled_at DESC
             LIMIT 1440'
        );
        $stmt->execute([
            'threshold' => gmdate('Y-m-d\TH:i:s\Z', time() - 86400),
        ]);
        return $stmt->fetchAll();
    }

    private function memory(): array
    {
        $values = [];
        $content = @file_get_contents('/proc/meminfo');
        if (is_string($content)) {
            foreach (preg_split('/\R/', $content) ?: [] as $line) {
                if (preg_match('/^([^:]+):\s*(\d+)\s*kB/', $line, $match)) {
                    $values[$match[1]] = (int) $match[2];
                }
            }
        }

        $total = (int) ($values['MemTotal'] ?? 0);
        $available = (int) ($values['MemAvailable'] ?? $values['MemFree'] ?? 0);
        $used = max(0, $total - $available);
        $swapTotal = (int) ($values['SwapTotal'] ?? 0);
        $swapFree = (int) ($values['SwapFree'] ?? 0);
        $swapUsed = max(0, $swapTotal - $swapFree);

        return [
            'used_mb' => $used / 1024,
            'total_mb' => $total / 1024,
            'percent' => $total > 0 ? ($used / $total) * 100 : 0,
            'swap_used_mb' => $swapUsed / 1024,
            'swap_total_mb' => $swapTotal / 1024,
            'swap_percent' => $swapTotal > 0 ? ($swapUsed / $swapTotal) * 100 : 0,
        ];
    }

    private function disk(): array
    {
        $total = (float) @disk_total_space('/');
        $free = (float) @disk_free_space('/');
        $used = max(0, $total - $free);

        return [
            'used_gb' => $used / 1073741824,
            'total_gb' => $total / 1073741824,
            'percent' => $total > 0 ? ($used / $total) * 100 : 0,
        ];
    }

    private function cpuPercent(): float
    {
        $load = function_exists('sys_getloadavg') ? \sys_getloadavg() : [0.0, 0.0, 0.0];
        $cpus = $this->cpuCount();
        if (!$load || $cpus < 1) {
            return 0.0;
        }
        return min(100.0, (((float) $load[0]) / $cpus) * 100);
    }

    private function cpuCount(): int
    {
        $count = 0;
        $content = @file_get_contents('/proc/cpuinfo');
        if (is_string($content)) {
            $count = preg_match_all('/^processor\s*:/m', $content);
        }
        return $count > 0 ? $count : 1;
    }

    private function proxyStatus(): string
    {
        foreach (['/usr/bin/caddy', '/usr/sbin/nginx'] as $binary) {
            if (is_file($binary) && is_executable($binary)) {
                return 'detected';
            }
        }
        return 'not_configured';
    }

    private function commandAvailable(string $binary, array $arguments): bool
    {
        if (!is_file($binary) || !is_executable($binary)) {
            return false;
        }
        $process = proc_open(
            array_merge([$binary], $arguments),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            return false;
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return proc_close($process) === 0;
    }
}

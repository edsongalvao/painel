<?php

declare(strict_types=1);

namespace Panel\Telemetry;

/**
 * Leitura das métricas do host a partir do /proc do Linux.
 *
 * Toda leitura é tolerante a falha: se o arquivo não existir ou não puder ser
 * lido, a métrica correspondente volta como null e a interface mostra o estado
 * degradado em vez de um erro. Nenhum caminho interno é exposto ao painel.
 */
final class ProcMetricsSource implements MetricsSource
{
    public function __construct(private readonly string $procPath = '/proc')
    {
    }

    public function cpuTicks(): ?array
    {
        $line = $this->firstLine($this->procPath . '/stat');

        if ($line === null) {
            return null;
        }

        $fields = preg_split('/\s+/', trim($line));

        if (!is_array($fields) || count($fields) < 5) {
            return null;
        }

        // "cpu user nice system idle iowait irq softirq steal ..."
        $values = array_slice($fields, 1);
        $numbers = [];

        foreach ($values as $value) {
            if (!is_numeric($value)) {
                break;
            }

            $numbers[] = (int) $value;
        }

        if (count($numbers) < 4) {
            return null;
        }

        $idle = $numbers[3] + ($numbers[4] ?? 0);

        return [
            'idle' => $idle,
            'total' => array_sum($numbers),
        ];
    }

    public function memory(): ?array
    {
        $contents = $this->read($this->procPath . '/meminfo');

        if ($contents === null) {
            return null;
        }

        $values = [];

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            if (!preg_match('/^(\w+):\s+(\d+)\s*kB$/', trim($line), $matches)) {
                continue;
            }

            $values[$matches[1]] = (float) $matches[2] / 1024;
        }

        if (!isset($values['MemTotal'])) {
            return null;
        }

        $total = $values['MemTotal'];
        $available = $values['MemAvailable'] ?? ($total - ($values['MemFree'] ?? 0));
        $used = max(0.0, $total - $available);

        $swapTotal = $values['SwapTotal'] ?? 0.0;
        $swapFree = $values['SwapFree'] ?? 0.0;
        $swapUsed = max(0.0, $swapTotal - $swapFree);

        return [
            'total_mb' => round($total, 1),
            'used_mb' => round($used, 1),
            'percent' => $total > 0 ? round(($used / $total) * 100, 1) : 0.0,
            'swap_total_mb' => round($swapTotal, 1),
            'swap_used_mb' => round($swapUsed, 1),
            'swap_percent' => $swapTotal > 0 ? round(($swapUsed / $swapTotal) * 100, 1) : 0.0,
        ];
    }

    public function load(): ?array
    {
        $contents = $this->read($this->procPath . '/loadavg');

        if ($contents === null) {
            return null;
        }

        $fields = preg_split('/\s+/', trim($contents));

        if (!is_array($fields) || count($fields) < 3) {
            return null;
        }

        return [
            'load1' => (float) $fields[0],
            'load5' => (float) $fields[1],
            'load15' => (float) $fields[2],
        ];
    }

    public function disk(string $path): ?array
    {
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        if ($total === false || $free === false || $total <= 0) {
            return null;
        }

        $totalGb = $total / 1073741824;
        $usedGb = max(0.0, ($total - $free) / 1073741824);

        return [
            'total_gb' => round($totalGb, 1),
            'used_gb' => round($usedGb, 1),
            'percent' => round(($usedGb / $totalGb) * 100, 1),
        ];
    }

    public function uptimeSeconds(): ?int
    {
        $contents = $this->read($this->procPath . '/uptime');

        if ($contents === null) {
            return null;
        }

        $fields = preg_split('/\s+/', trim($contents));

        if (!is_array($fields) || !isset($fields[0]) || !is_numeric($fields[0])) {
            return null;
        }

        return (int) (float) $fields[0];
    }

    private function firstLine(string $path): ?string
    {
        $contents = $this->read($path);

        if ($contents === null) {
            return null;
        }

        $lines = preg_split('/\R/', $contents);

        if (!is_array($lines) || $lines === []) {
            return null;
        }

        return $lines[0];
    }

    private function read(string $path): ?string
    {
        if (!is_readable($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        return $contents === false ? null : $contents;
    }
}

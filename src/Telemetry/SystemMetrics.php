<?php

declare(strict_types=1);

namespace Panel\Telemetry;

/**
 * Coletor de métricas do host.
 *
 * Junta a leitura do sistema com o estado acumulado guardado no banco para
 * produzir um retrato único: o que a interface mostra e o que o SSE transmite
 * são sempre o mesmo objeto.
 */
final class SystemMetrics
{
    private const ALERT_THRESHOLD = 80.0;

    public function __construct(
        private readonly MetricsSource $source,
        private readonly MetricStore $store,
        private readonly string $diskPath,
    ) {
    }

    /**
     * Retrato completo das métricas do host.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $memory = $this->source->memory();
        $load = $this->source->load();
        $disk = $this->source->disk($this->diskPath);
        $ticks = $this->source->cpuTicks();
        $cpuPercent = $this->cpuPercent($ticks);

        $degraded = [];

        if ($ticks === null) {
            $degraded[] = 'cpu';
        }

        if ($memory === null) {
            $degraded[] = 'ram';
        }

        if ($disk === null) {
            $degraded[] = 'disco';
        }

        if ($load === null) {
            $degraded[] = 'load';
        }

        $snapshot = [
            'cpu_percent' => $cpuPercent ?? 0.0,
            'ram_used_mb' => $memory['used_mb'] ?? 0.0,
            'ram_total_mb' => $memory['total_mb'] ?? 0.0,
            'ram_percent' => $memory['percent'] ?? 0.0,
            'swap_used_mb' => $memory['swap_used_mb'] ?? 0.0,
            'swap_total_mb' => $memory['swap_total_mb'] ?? 0.0,
            'swap_percent' => $memory['swap_percent'] ?? 0.0,
            'disk_used_gb' => $disk['used_gb'] ?? 0.0,
            'disk_total_gb' => $disk['total_gb'] ?? 0.0,
            'disk_percent' => $disk['percent'] ?? 0.0,
            'load1' => $load['load1'] ?? 0.0,
            'load5' => $load['load5'] ?? 0.0,
            'load15' => $load['load15'] ?? 0.0,
            'uptime_seconds' => $this->source->uptimeSeconds(),
            'collected_at' => gmdate('Y-m-d H:i:s'),
            'available' => $degraded === [],
            'degraded' => $degraded,
        ];

        $snapshot['alerts'] = $this->alerts($snapshot);

        return $snapshot;
    }

    /**
     * Registra a amostra do histórico, respeitando uma por minuto.
     *
     * @param array<string, mixed> $snapshot
     */
    public function record(array $snapshot): bool
    {
        return $this->store->record($snapshot);
    }

    /**
     * @param array<string, mixed> $snapshot
     *
     * @return list<array{metric: string, level: string, message: string}>
     */
    public function alerts(array $snapshot): array
    {
        $alerts = [];

        if ((float) ($snapshot['ram_percent'] ?? 0) >= self::ALERT_THRESHOLD) {
            $alerts[] = [
                'metric' => 'ram',
                'level' => 'warning',
                'message' => 'Memória em uso acima de 80% (' . self::format($snapshot['ram_percent'] ?? 0) . '%).',
            ];
        }

        if ((float) ($snapshot['disk_percent'] ?? 0) >= self::ALERT_THRESHOLD) {
            $alerts[] = [
                'metric' => 'disk',
                'level' => 'warning',
                'message' => 'Disco em uso acima de 80% (' . self::format($snapshot['disk_percent'] ?? 0) . '%).',
            ];
        }

        return $alerts;
    }

    /**
     * Percentual de CPU entre a leitura anterior e a atual.
     *
     * O primeiro retrato não tem janela de comparação e devolve zero; quando
     * os contadores não avançam, o último percentual conhecido é preservado.
     *
     * @param array{idle: int, total: int}|null $ticks
     */
    private function cpuPercent(?array $ticks): float
    {
        if ($ticks === null) {
            return 0.0;
        }

        $previous = $this->store->loadCpuState();

        if ($previous === null) {
            $this->store->saveCpuState($ticks + ['percent' => 0.0]);

            return 0.0;
        }

        $totalDelta = $ticks['total'] - $previous['total'];
        $idleDelta = $ticks['idle'] - $previous['idle'];

        if ($totalDelta <= 0) {
            return (float) ($previous['percent'] ?? 0.0);
        }

        $usage = (($totalDelta - $idleDelta) / $totalDelta) * 100;
        $percent = round(max(0.0, min(100.0, $usage)), 1);

        $this->store->saveCpuState($ticks + ['percent' => $percent]);

        return $percent;
    }

    private static function format(mixed $value): string
    {
        return number_format((float) $value, 1, ',', '.') . '%';
    }
}

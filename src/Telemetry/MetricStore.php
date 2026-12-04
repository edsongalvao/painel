<?php

declare(strict_types=1);

namespace Panel\Telemetry;

use Panel\Database\Database;

/**
 * Persistência do histórico de métricas.
 *
 * O histórico é append-only e limitado a uma amostra por minuto; a retenção
 * máxima é de 24 horas. O estado acumulado da CPU fica em `settings` para que
 * o percentual de uso continue correto depois de um reinício do worker.
 */
final class MetricStore
{
    private const CPU_STATE_KEY = 'telemetry.cpu_state';

    private const MIN_INTERVAL_SECONDS = 60;

    private const RETENTION_HOURS = 24;

    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Grava uma amostra, respeitando o intervalo mínimo de um minuto.
     *
     * @param array<string, mixed> $snapshot
     *
     * @return bool true quando a amostra foi gravada
     */
    public function record(array $snapshot): bool
    {
        $this->prune();

        $last = $this->lastSampleAt();

        if ($last !== null && (time() - strtotime($last . ' UTC')) < self::MIN_INTERVAL_SECONDS) {
            return false;
        }

        $this->database->execute(
            'INSERT INTO metric_samples
                (cpu_percent, ram_used_mb, ram_percent, swap_used_mb, swap_percent,
                 disk_used_gb, disk_percent, load1, load5, load15, created_at)
             VALUES
                (:cpu_percent, :ram_used_mb, :ram_percent, :swap_used_mb, :swap_percent,
                 :disk_used_gb, :disk_percent, :load1, :load5, :load15, :created_at)',
            [
                'cpu_percent' => (float) ($snapshot['cpu_percent'] ?? 0),
                'ram_used_mb' => (float) ($snapshot['ram_used_mb'] ?? 0),
                'ram_percent' => (float) ($snapshot['ram_percent'] ?? 0),
                'swap_used_mb' => (float) ($snapshot['swap_used_mb'] ?? 0),
                'swap_percent' => (float) ($snapshot['swap_percent'] ?? 0),
                'disk_used_gb' => (float) ($snapshot['disk_used_gb'] ?? 0),
                'disk_percent' => (float) ($snapshot['disk_percent'] ?? 0),
                'load1' => (float) ($snapshot['load1'] ?? 0),
                'load5' => (float) ($snapshot['load5'] ?? 0),
                'load15' => (float) ($snapshot['load15'] ?? 0),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]
        );

        return true;
    }

    /**
     * Amostras recentes, da mais antiga para a mais nova.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $minutes = 1440): array
    {
        $since = gmdate('Y-m-d H:i:s', time() - ($minutes * 60));

        $rows = $this->database->fetchAll(
            'SELECT * FROM metric_samples WHERE created_at >= :since ORDER BY id ASC',
            ['since' => $since]
        );

        return $rows;
    }

    /**
     * Remove as amostras fora da janela de retenção.
     */
    public function prune(): int
    {
        $limit = gmdate('Y-m-d H:i:s', time() - (self::RETENTION_HOURS * 3600));

        $statement = $this->database->execute(
            'DELETE FROM metric_samples WHERE created_at < :limit',
            ['limit' => $limit]
        );

        return $statement->rowCount();
    }

    public function sampleCount(): int
    {
        return (int) $this->database->fetchValue('SELECT COUNT(*) FROM metric_samples');
    }

    public function lastSampleAt(): ?string
    {
        $value = $this->database->fetchValue('SELECT created_at FROM metric_samples ORDER BY id DESC LIMIT 1');

        return $value === null ? null : (string) $value;
    }

    /**
     * Base da leitura acumulada da CPU usada no cálculo do percentual.
     *
     * @return array{idle: int, total: int, percent: float}|null
     */
    public function loadCpuState(): ?array
    {
        $row = $this->database->fetchOne(
            'SELECT value FROM settings WHERE key = :key',
            ['key' => self::CPU_STATE_KEY]
        );

        if ($row === null || !is_string($row['value'])) {
            return null;
        }

        $decoded = json_decode($row['value'], true);

        if (!is_array($decoded) || !isset($decoded['idle'], $decoded['total'])) {
            return null;
        }

        return [
            'idle' => (int) $decoded['idle'],
            'total' => (int) $decoded['total'],
            'percent' => (float) ($decoded['percent'] ?? 0),
        ];
    }

    /**
     * @param array{idle: int, total: int, percent?: float} $state
     */
    public function saveCpuState(array $state): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $value = json_encode([
            'idle' => $state['idle'],
            'total' => $state['total'],
            'percent' => (float) ($state['percent'] ?? 0),
        ]);

        $this->database->execute(
            'INSERT INTO settings (key, value, updated_at) VALUES (:key, :value, :updated_at)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
            [
                'key' => self::CPU_STATE_KEY,
                'value' => $value === false ? '{}' : $value,
                'updated_at' => $now,
            ]
        );
    }
}

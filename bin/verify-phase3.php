<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$databasePath = sys_get_temp_dir() . '/vps-panel-phase3-' . bin2hex(random_bytes(8)) . '.sqlite';
$database = new \Panel\Database\Database($databasePath);
$database->migrate();

$requiredTables = ['users', 'sessions', 'audit_logs', 'apps', 'databases', 'firewall_rules', 'metric_samples'];
foreach ($requiredTables as $table) {
    $row = $database->pdo()->query(
        "SELECT COUNT(*) AS total FROM sqlite_master
         WHERE type = 'table' AND name = " . $database->pdo()->quote($table)
    )->fetch();
    if ((int) ($row['total'] ?? 0) !== 1) {
        throw new RuntimeException('Tabela ausente: ' . $table);
    }
}

$journal = $database->pdo()->query('PRAGMA journal_mode')->fetchColumn();
if (strtolower((string) $journal) !== 'wal') {
    throw new RuntimeException('SQLite não está em WAL mode.');
}

$metric = [
    'sampled_at' => '2026-12-03T13:00:15Z',
    'cpu_percent' => 12.5,
    'ram_used_mb' => 512,
    'ram_percent' => 50,
    'swap_used_mb' => 0,
    'swap_percent' => 0,
    'disk_used_gb' => 10,
    'disk_percent' => 20,
    'load_1m' => 0.2,
    'load_5m' => 0.3,
    'load_15m' => 0.4,
];
if (!$database->recordMetric($metric)) {
    throw new RuntimeException('Primeira amostra não foi registrada.');
}
$metric['sampled_at'] = '2026-12-03T13:00:45Z';
if ($database->recordMetric($metric)) {
    throw new RuntimeException('Limite de uma amostra por minuto foi ignorado.');
}

$retentionRow = $database->pdo()->prepare(
    'UPDATE metric_samples SET sampled_at = :old WHERE id = 1'
);
$retentionRow->execute(['old' => '2020-01-01T00:00:00Z']);
$removed = $database->pruneMetricSamples();
if ($removed !== 1) {
    throw new RuntimeException('Retenção de 24 horas não removeu a amostra antiga.');
}

$database->transaction(static function (PDO $pdo): void {
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $stmt = $pdo->prepare(
        'INSERT INTO apps (name, preset, compose_path, status, created_at, updated_at)
         VALUES (:name, :preset, :compose_path, :status, :created_at, :updated_at)'
    );
    $stmt->execute([
        'name' => 'phase3-app',
        'preset' => 'node-api',
        'compose_path' => '/tmp/phase3-compose.yml',
        'status' => 'stopped',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
});

if (PHP_OS_FAMILY !== 'Windows') {
    $mode = substr(sprintf('%o', fileperms($databasePath) & 0777), -4);
    if ($mode !== '600') {
        throw new RuntimeException('Permissão do banco inesperada: ' . $mode);
    }
}

@unlink($databasePath);
@unlink($databasePath . '-wal');
@unlink($databasePath . '-shm');

echo "Fase 3: verificação concluída\n";

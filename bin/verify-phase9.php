<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$index = file_get_contents(dirname(__DIR__) . '/public/index.php');
$logService = file_get_contents(dirname(__DIR__) . '/src/Logs/LogService.php');
$maintenance = file_get_contents(dirname(__DIR__) . '/src/Maintenance/MaintenanceService.php');
$cli = file_get_contents(dirname(__DIR__) . '/bin/maintenance-cli.php');

foreach (['/api/logs', '/events/logs', 'logs.view', 'log-error'] as $needle) {
    if (!str_contains((string) $index, $needle)) {
        throw new RuntimeException('Rota de logs ausente: ' . $needle);
    }
}
foreach (['/var/log/syslog', '/var/log/auth.log', 'docker', '[REDACTED]'] as $needle) {
    if (!str_contains((string) $logService, $needle)) {
        throw new RuntimeException('Fonte ou redação de logs ausente: ' . $needle);
    }
}
foreach (['--backup', '--prune', '--all', '86400', 'dangling=true', '.sql.gz', '.rdb'] as $needle) {
    if (!str_contains((string) $maintenance . (string) $cli, $needle)) {
        throw new RuntimeException('Rotina de manutenção ausente: ' . $needle);
    }
}

$logDatabasePath = sys_get_temp_dir() . '/vps-panel-phase9-' . bin2hex(random_bytes(6)) . '.sqlite';
$database = new \Panel\Database\Database($logDatabasePath);
$database->migrate();
$keyDirectory = sys_get_temp_dir() . '/vps-panel-phase9-key-' . bin2hex(random_bytes(6));
$keyPath = $keyDirectory . '/env.key';
$cipher = new \Panel\Security\EnvCipher($keyPath);
$stmt = $database->pdo()->prepare(
    'INSERT INTO apps (name, preset, compose_path, status, env_ciphertext, created_at, updated_at)
     VALUES (:name, :preset, :compose_path, :status, :env_ciphertext, :created_at, :updated_at)'
);
$now = gmdate('Y-m-d\TH:i:s\Z');
$stmt->execute([
    'name' => 'phase9-redaction',
    'preset' => 'node-api',
    'compose_path' => '/tmp/phase9-compose.yaml',
    'status' => 'running',
    'env_ciphertext' => $cipher->encrypt("API_TOKEN=phase9-sensitive-token\n"),
    'created_at' => $now,
    'updated_at' => $now,
]);
$logs = new \Panel\Logs\LogService(
    $database,
    new \Panel\Docker\DockerService(),
    $cipher
);
try {
    $logs->read('invalid-source');
    throw new RuntimeException('Fonte de logs não permitida foi aceita.');
} catch (InvalidArgumentException $exception) {
    if ($exception->getMessage() === 'Fonte de logs não permitida foi aceita.') {
        throw $exception;
    }
}
$redact = new ReflectionMethod($logs, 'redact');
$redactedLines = $redact->invoke($logs, ['request token=phase9-sensitive-token']);
if (!str_contains($redactedLines[0], '[REDACTED]')
    || str_contains($redactedLines[0], 'phase9-sensitive-token')) {
    throw new RuntimeException('Logs não ocultaram segredo de ambiente.');
}

@unlink($logDatabasePath);
@unlink($logDatabasePath . '-wal');
@unlink($logDatabasePath . '-shm');
@unlink($keyPath);
@rmdir($keyDirectory);

echo "Fase 9: verificação concluída\n";

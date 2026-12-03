<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$command = $argv[1] ?? '';
if (!in_array($command, ['--backup', '--prune', '--all', '--help'], true) || count($argv) !== 2) {
    fwrite(STDERR, "Uso: php bin/maintenance-cli.php --backup|--prune|--all|--help\n");
    exit(64);
}
if ($command === '--help') {
    echo "Opções: --backup, --prune, --all\n";
    exit(0);
}

try {
    $database = new \Panel\Database\Database();
    $database->migrate();
    $maintenance = new \Panel\Maintenance\MaintenanceService(
        $database,
        new \Panel\Audit\AuditLogger($database),
        new \Panel\Docker\DockerService(),
        new \Panel\Security\EnvCipher(getenv('PANEL_ENV_KEY') ?: '/etc/vps-panel/env.key')
    );

    if ($command === '--backup' || $command === '--all') {
        $files = $maintenance->backup();
        foreach ($files as $file) {
            echo 'Backup criado: ' . basename($file) . PHP_EOL;
        }
    }
    if ($command === '--prune' || $command === '--all') {
        $result = $maintenance->prune();
        echo json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }
} catch (Throwable $exception) {
    $reference = bin2hex(random_bytes(8));
    error_log('Maintenance failure [' . $reference . ']: ' . get_class($exception));
    fwrite(STDERR, 'Falha na manutenção. Referência: ' . $reference . PHP_EOL);
    exit(1);
}

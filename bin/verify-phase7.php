<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$databasePath = sys_get_temp_dir() . '/vps-panel-phase7-' . bin2hex(random_bytes(6)) . '.sqlite';
$database = new \Panel\Database\Database($databasePath);
$database->migrate();

$cipher = new \Panel\Security\EnvCipher(sys_get_temp_dir() . '/vps-panel-phase7-' . bin2hex(random_bytes(6)) . '.key');
$docker = new \Panel\Docker\DockerService();

if (!method_exists($docker, 'start') || !method_exists($docker, 'stop') ||
    !method_exists($docker, 'restart') || !method_exists($docker, 'remove') ||
    !method_exists($docker, 'inspect') || !method_exists($docker, 'logs')) {
    throw new RuntimeException('Operações Docker incompletas.');
}

$service = new \Panel\Docker\DatabaseService($database, $docker, $cipher);
foreach (['postgresql', 'mysql', 'redis'] as $engine) {
    if (!str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Docker/DatabaseService.php'), $engine)) {
        throw new RuntimeException('Engine não suportada: ' . $engine);
    }
}

$index = file_get_contents(dirname(__DIR__) . '/public/index.php');
foreach (['/api/databases', '/api/container/action', '/api/container/', 'database.manage', 'confirmed'] as $needle) {
    if (!str_contains((string) $index, $needle)) {
        throw new RuntimeException('Rota Docker/Banco ausente: ' . $needle);
    }
}

@unlink($databasePath);
@unlink($databasePath . '-wal');
@unlink($databasePath . '-shm');

echo "Fase 7: verificação concluída\n";

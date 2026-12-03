<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$metrics = new \Panel\Telemetry\MetricsService();
$metric = $metrics->read();

foreach ([
    'cpu_percent',
    'ram_used_mb',
    'ram_percent',
    'swap_used_mb',
    'swap_percent',
    'disk_used_gb',
    'disk_percent',
    'load_1m',
    'load_5m',
    'load_15m',
] as $key) {
    if (!array_key_exists($key, $metric)) {
        throw new RuntimeException('Métrica ausente: ' . $key);
    }
}

$status = $metrics->status();
foreach (['panel', 'docker', 'firewall', 'proxy'] as $key) {
    if (!array_key_exists($key, $status)) {
        throw new RuntimeException('Status ausente: ' . $key);
    }
}

$index = file_get_contents(dirname(__DIR__) . '/public/index.php');
foreach (['/events/metrics', '/api/metrics', '/api/diagnostics', 'text/event-stream', 'heartbeat'] as $needle) {
    if (!str_contains((string) $index, $needle)) {
        throw new RuntimeException('Rota/SSE ausente: ' . $needle);
    }
}

echo "Fase 5: verificação concluída\n";

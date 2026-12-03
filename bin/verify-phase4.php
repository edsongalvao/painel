<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$required = [
    'public/assets/app.css',
    'public/assets/app.js',
    'public/assets/alpine.min.js',
    'public/assets/htmx.min.js',
    'public/assets/daisyui.min.css',
    'public/assets/tailwind.min.js',
];

foreach ($required as $file) {
    $path = dirname(__DIR__) . '/' . $file;
    if (!is_file($path) || filesize($path) === 0) {
        throw new RuntimeException('Asset obrigatório ausente: ' . $file);
    }
}

$index = file_get_contents(dirname(__DIR__) . '/public/index.php');
$checks = [
    '/assets/app.css',
    '/assets/app.js',
    '/assets/alpine.min.js',
    '/assets/htmx.min.js',
    '/assets/daisyui.min.css',
    '/assets/tailwind.min.js',
    'hx-get="/partial/overview"',
    'x-data="{ deploy:false',
];
foreach ($checks as $check) {
    if (!str_contains((string) $index, $check)) {
        throw new RuntimeException('Interface não contém: ' . $check);
    }
}

echo "Fase 4: verificação concluída\n";

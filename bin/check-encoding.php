<?php

declare(strict_types=1);

/**
 * Verificador de codificação: procura por texto UTF-8 duplamente codificado
 * (mojibake) nos arquivos do projeto.
 *
 * Uso: php bin/check-encoding.php
 */

$panelDir = dirname(__DIR__);

$files = [
    'src/System/Application.php',
    'src/Http/Pages.php',
    'src/Database/Migrator.php',
    'src/System/Config.php',
    'src/Proxy/ProxyService.php',
    'src/Proxy/ManagedCaddyfile.php',
    'src/Proxy/DnsSource.php',
    'src/Proxy/PublicIpSource.php',
    'tests/proxy.php',
    'bin/panel-wrapper.sh',
    'bin/panel-cli.php',
    'deploy/install.sh',
    'public/assets/app.js',
    'config/systemd/tinypanel-proxy.service',
];

$failures = 0;

foreach ($files as $file) {
    $path = $panelDir . '/' . $file;
    $contents = (string) file_get_contents($path);

    $hits = [];

    if (preg_match_all('/.{0,30}(?:\xC3\x83|\xC3\x82).{0,30}/u', $contents, $matches) === 1) {
        $hits = $matches[0];
    }

    if ($hits === []) {
        printf("  ok    %s\n", $file);

        continue;
    }

    $failures++;
    printf("  MOJIBAKE %s (%d ocorrência(s)): %s\n", $file, count($hits), $hits[0]);
}

printf("\n  %d arquivo(s) com problema\n", $failures);

exit($failures === 0 ? 0 : 1);

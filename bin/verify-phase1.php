<?php

declare(strict_types=1);

/**
 * Verificador da Fase 1: estrutura do projeto, runtime e front controller.
 *
 * Uso:
 *   php bin/verify-phase1.php
 *
 * Em uma máquina com PHP diferente de 8.6 use
 * PANEL_ALLOW_UNSUPPORTED_PHP=1 para que a versão seja um aviso, não uma falha.
 */

namespace Panel;

use Panel\Http\Request;
use Panel\System\Application;

$panelDir = dirname(__DIR__);
$failures = [];
$warnings = [];
$checks = 0;

$allowUnsupportedPhp = in_array(
    getenv('PANEL_ALLOW_UNSUPPORTED_PHP'),
    ['1', 'true'],
    true
) || in_array(getenv('PANEL_RELEASE_ALLOW_UNSUPPORTED_PHP'), ['1', 'true'], true);

$check = static function (string $name, bool $passed, string $detail = '') use (&$failures, &$warnings, &$checks): void {
    $checks++;

    if ($passed) {
        printf("  ok    %s\n", $name);

        return;
    }

    if ($detail !== '' && str_starts_with($detail, '@')) {
        $warnings[] = $name;
        printf("  aviso %s (%s)\n", $name, substr($detail, 1));

        return;
    }

    $failures[] = $name;
    printf("  FALHA %s%s\n", $name, $detail === '' ? '' : " — {$detail}");
};

echo "Fase 1 — estrutura e runtime\n\n";

echo "Runtime\n";

$check(
    'PHP 8.6 ou superior',
    PHP_VERSION_ID >= 80600,
    PHP_VERSION_ID >= 80600 ? '' : '@' . PHP_VERSION . ' (esperado 8.6+)'
);

foreach (['pdo', 'pdo_sqlite', 'openssl', 'curl', 'mbstring', 'json'] as $extension) {
    $check('extensão ' . $extension, extension_loaded($extension));
}

$check(
    'FrankenPHP disponível (função de worker)',
    function_exists('frankenphp_handle_request'),
    '@não detectado fora do FrankenPHP; o front controller cai no modo clássico'
);

echo "\nEstrutura\n";

$requiredPaths = [
    'composer.json',
    'VERSION',
    'public/index.php',
    'public/assets',
    'src/bootstrap.php',
    'src/Http/Request.php',
    'src/Http/Response.php',
    'src/Http/Router.php',
    'src/System/Application.php',
    'src/System/Config.php',
    'config/Caddyfile',
    'config/systemd/tinypanel.service',
    'bin/panel-wrapper.sh',
    'deploy/install.sh',
    'deploy/runtime.lock',
];

foreach ($requiredPaths as $path) {
    $check($path, file_exists($panelDir . '/' . $path));
}

$strictTypes = [];

foreach (['src/bootstrap.php', 'src/Http/Request.php', 'src/Http/Response.php', 'src/Http/Router.php', 'src/System/Application.php', 'src/System/Config.php', 'public/index.php'] as $path) {
    $contents = (string) file_get_contents($panelDir . '/' . $path);

    if (!str_contains($contents, 'declare(strict_types=1);')) {
        $strictTypes[] = $path;
    }
}

$check('declare(strict_types=1) nos arquivos PHP', $strictTypes === [], implode(', ', $strictTypes));

$composer = json_decode((string) file_get_contents($panelDir . '/composer.json'), true);

$check('composer.json válido', is_array($composer));
$check('PSR-4 Panel\\ → src/', ($composer['autoload']['psr-4']['Panel\\'] ?? null) === 'src/');
$check('PHP ^8.6 no composer.json', ($composer['require']['php'] ?? null) === '^8.6');

echo "\nRuntime fixado\n";

$lockPath = $panelDir . '/deploy/runtime.lock';
$lock = [];

if (is_file($lockPath)) {
    foreach (file($lockPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $lock[trim($key)] = trim($value);
    }
}

$check('runtime.lock com versão do FrankenPHP', ($lock['FRANKENPHP_VERSION'] ?? '') !== '');
$check(
    'checksum x86_64 válido',
    (bool) preg_match('/^[0-9a-f]{64}$/', $lock['FRANKENPHP_SHA256_X86_64'] ?? '')
);
$check(
    'checksum aarch64 válido',
    (bool) preg_match('/^[0-9a-f]{64}$/', $lock['FRANKENPHP_SHA256_AARCH64'] ?? '')
);

$installer = (string) file_get_contents($panelDir . '/deploy/install.sh');

$check(
    'install.sh fixa a mesma versão do runtime.lock',
    str_contains($installer, (string) ($lock['FRANKENPHP_VERSION'] ?? '@'))
);

echo "\nFront controller\n";

/** @var Application $application */
$application = require $panelDir . '/src/bootstrap.php';

$health = $application->handle(Request::fromArray('GET', '/health'));
$healthPayload = json_decode($health->body(), true);

$check('GET /health responde 200', $health->status() === 200);
$check('GET /health devolve JSON válido', is_array($healthPayload));
$check('GET /health reporta status ok', ($healthPayload['status'] ?? null) === 'ok');
$check('GET /health não expõe detalhes do runtime', !isset($healthPayload['php']));

$protected = $application->handle(Request::fromArray('GET', '/api/status'));
$check('rota protegida exige sessão', $protected->status() === 401);

$home = $application->handle(Request::fromArray('GET', '/'));
$check('GET / redireciona para o login sem sessão', $home->status() === 302);
$check(
    'GET / redireciona para /login',
    (string) $home->header('location') === '/login?next=%2F'
);

$missing = $application->handle(Request::fromArray('GET', '/rota-inexistente'));
$check('rota inexistente responde 404', $missing->status() === 404);

$notAllowed = $application->handle(Request::fromArray('POST', '/health'));
$check('método não permitido responde 405', $notAllowed->status() === 405);

$application->terminate();

$echo = "\n";
printf("%d verificações, %d falhas, %d avisos\n", $checks, count($failures), count($warnings));

if ($failures !== []) {
    printf("Fase 1 reprovada: %s\n", implode(', ', $failures));

    exit(1);
}

if ($warnings !== [] && !$allowUnsupportedPhp) {
    printf("Avisos que exigem atenção: %s\n", implode(', ', $warnings));
}

echo "Fase 1 aprovada.\n";

exit(0);

<?php

declare(strict_types=1);

/**
 * Bootstrap do TinyPanel.
 *
 * Executado uma única vez por processo no modo Worker do FrankenPHP e uma vez
 * por requisição no modo clássico. Nenhum estado global é mantido aqui: o
 * objeto Application devolvido é reinicializado a cada requisição pelo
 * front controller (public/index.php).
 */

namespace Panel;

use Panel\System\Application;

/** Versão mínima do PHP exigida pelo painel (PHP 8.6). */
const MINIMUM_PHP_VERSION_ID = 80600;

$panelDir = dirname(__DIR__);
$autoload = $panelDir . '/vendor/autoload.php';

$allowUnsupportedPhp = in_array(
    getenv('PANEL_ALLOW_UNSUPPORTED_PHP'),
    ['1', 'true'],
    true
) || in_array(getenv('PANEL_RELEASE_ALLOW_UNSUPPORTED_PHP'), ['1', 'true'], true);

if (PHP_VERSION_ID < MINIMUM_PHP_VERSION_ID && !$allowUnsupportedPhp) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');

    exit(sprintf(
        "TinyPanel exige PHP 8.6 ou superior (série 8.x). Versão atual: %s.\n"
        . "Use o FrankenPHP v1.14.1 (PHP 8.6) fixado pelo instalador.\n",
        PHP_VERSION
    ));
}

if (is_file($autoload)) {
    require_once $autoload;
} else {
    // Fallback PSR-4 para ambientes sem "composer install" (desenvolvimento e
    // emergências). O instalador garante que vendor/ existe em produção.
    spl_autoload_register(static function (string $class): void {
        if (!str_starts_with($class, 'Panel\\')) {
            return;
        }

        $relative = str_replace('\\', '/', substr($class, strlen('Panel\\')));
        $file = __DIR__ . '/' . $relative . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    });
}

return Application::create($panelDir);

<?php

declare(strict_types=1);

/**
 * Bootstrap do TinyPanel.
 *
 * Executado uma única vez por processo no modo Worker do FrankenPHP e uma vez
 * por requisição no modo clássico. Nenhum estado global é mantido aqui: o
 * objeto Application devolvido é reinicializado a cada requisição pelo
 * front controller (public/index.php). A única exceção é a marca do modo
 * Worker, que precisa existir antes da criação da aplicação.
 */

namespace Panel;

use Panel\System\Application;

/** Versão mínima do PHP exigida pelo painel (PHP 8.6). */
const MINIMUM_PHP_VERSION_ID = 80600;

$panelDir = dirname(__DIR__);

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

require_once __DIR__ . '/autoload.php';

// O modo Worker é detectado antes de a aplicação existir: o ServiceStatus
// recebe o modo no construtor e ficaria com o valor obsoleto se a detecção
// viesse depois da criação.
if (function_exists('frankenphp_handle_request')) {
    Application::useWorkerMode();
}

return Application::create($panelDir);

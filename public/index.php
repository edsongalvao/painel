<?php

declare(strict_types=1);

/**
 * Front controller do TinyPanel.
 *
 * Serve os dois modos de execução:
 *
 * - **Worker mode (FrankenPHP):** o processo fica vivo e atende requisições em
 *   sequência, reinicializando o estado de cada requisição.
 * - **Modo clássico:** uma requisição por processo, usado pelo servidor de
 *   desenvolvimento do PHP e por execuções avulsas.
 */

use Panel\Http\Request;
use Panel\Http\Response;
use Panel\Support\Failure;

/** @var \Panel\System\Application $application */
$application = require dirname(__DIR__) . '/src/bootstrap.php';

$handler = static function () use ($application): void {
    try {
        $response = $application->handle(Request::capture());
    } catch (Throwable $exception) {
        // O detalhe da falha vai para o log do servidor — é de lá que o
        // administrador entende o que aconteceu. A resposta é genérica: ela
        // nunca carrega stack trace, caminho interno ou segredo.
        Failure::report($exception, 'falha ao processar requisição');

        $response = Response::json(
            ['status' => 'error', 'message' => 'Falha interna ao processar a requisição.'],
            500
        );
    }

    try {
        $response->send();
    } finally {
        // Descarta o estado que pertence à requisição (modo Worker).
        $application->terminate();
    }
};

if (!function_exists('frankenphp_handle_request')) {
    $handler();

    return;
}

// O modo Worker já foi marcado no bootstrap, antes da criação da aplicação.

$maxRequests = (int) ($_SERVER['MAX_REQUESTS'] ?? 0);
$handled = 0;

while (frankenphp_handle_request($handler)) {
    error_clear_last();

    if (function_exists('http_clear_last_response_headers')) {
        http_clear_last_response_headers();
    }

    if (function_exists('libxml_clear_errors')) {
        libxml_clear_errors();
    }

    gc_collect_cycles();

    if ($maxRequests > 0 && ++$handled >= $maxRequests) {
        break;
    }
}

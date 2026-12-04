<?php

declare(strict_types=1);

$handler = static function (): void {
    try {
        require dirname(__DIR__) . '/public/index.php';
    } catch (\Panel\Http\RequestHalt) {
        // Resposta já emitida pelo front controller.
    } catch (\Throwable $exception) {
        error_log(sprintf(
            'Panel worker failure: %s: %s in %s:%d',
            $exception::class,
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine()
        ));
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=UTF-8');
        }
        echo 'Falha interna.';
    }
};

$maxRequests = (int) ($_SERVER['MAX_REQUESTS'] ?? 0);
$handled = 0;

while (frankenphp_handle_request($handler)) {
    gc_collect_cycles();

    if ($maxRequests > 0 && ++$handled >= $maxRequests) {
        break;
    }
}

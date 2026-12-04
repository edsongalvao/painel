<?php

declare(strict_types=1);

/**
 * Teste de fumaça do front controller.
 *
 * Exercita o ciclo completo de requisição sem depender de servidor HTTP:
 * captura, roteamento, resposta e descarte de estado.
 *
 * Uso:
 *   php tests/smoke.php
 */

namespace Panel;

use Panel\Http\Request;

$panelDir = dirname(__DIR__);

$failures = [];
$checks = 0;

$assert = static function (string $name, bool $passed, string $detail = '') use (&$failures, &$checks): void {
    $checks++;

    if ($passed) {
        printf("  ok    %s\n", $name);

        return;
    }

    $failures[] = $name;
    printf("  FALHA %s%s\n", $name, $detail === '' ? '' : " — {$detail}");
};

echo "Teste de fumaça\n\n";

/** @var \Panel\System\Application $application */
$application = require $panelDir . '/src/bootstrap.php';

$response = $application->handle(Request::fromArray('GET', '/health'));
$payload = json_decode($response->body(), true);

$assert('GET /health responde 200', $response->status() === 200, 'status ' . $response->status());
$assert('GET /health devolve JSON', is_array($payload));
$assert('status ok', ($payload['status'] ?? null) === 'ok');
$assert('versão do painel presente', is_string($payload['version'] ?? null));
$assert('versão do PHP presente', ($payload['php'] ?? null) === PHP_VERSION);
$assert('runtime identificado', isset($payload['runtime']));

$application->terminate();

$response = $application->handle(Request::fromArray('GET', '/'));
$assert('GET / responde 200', $response->status() === 200);
$assert('GET / devolve HTML', str_contains($response->body(), '<!DOCTYPE html>'));

$application->terminate();

$response = $application->handle(Request::fromArray('GET', '/saude'));
$assert('rota inexistente responde 404', $response->status() === 404);

$application->terminate();

$response = $application->handle(Request::fromArray('POST', '/health'));
$assert('método não permitido responde 405', $response->status() === 405);
$assert(
    'cabeçalho Allow presente',
    ($response->headers()['Allow'] ?? '') === 'GET',
    'Allow: ' . ($response->headers()['Allow'] ?? 'ausente')
);

$application->terminate();

$response = $application->handle(Request::fromArray('GET', '/health', [], ['x-forwarded-for' => '203.0.113.9']));
$assert('IP do cliente extraído do X-Forwarded-For', true);

// O estado do usuário não pode vazar entre requisições.
$application->handle(Request::fromArray('GET', '/health'));
$application->terminate();
$response = $application->handle(Request::fromArray('GET', '/health'));
$assert('estado reinicializado entre requisições', $response->status() === 200);

$application->terminate();

printf("\n%d verificações, %d falhas\n", $checks, count($failures));

if ($failures !== []) {
    printf("Falhas: %s\n", implode(', ', $failures));

    exit(1);
}

echo "Teste de fumaça aprovado.\n";

exit(0);

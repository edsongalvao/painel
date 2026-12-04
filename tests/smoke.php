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

require_once $panelDir . '/src/autoload.php';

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
$assert('/health não expõe a versão do PHP', !isset($payload['php']));

$application->terminate();

$response = $application->handle(Request::fromArray('GET', '/'));
$assert('GET / sem sessão redireciona', $response->status() === 302, 'status ' . $response->status());
$assert('redirecionamento aponta para o login', (string) $response->header('location') === '/login?next=%2F');

$application->terminate();

$response = $application->handle(Request::fromArray('GET', '/api/status'));
$assert('GET /api/status sem sessão devolve 401', $response->status() === 401, 'status ' . $response->status());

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

$forwarded = Request::fromArray('GET', '/', [], ['x-forwarded-for' => '203.0.113.9, 10.0.0.1']);
$assert('IP do cliente extraído do X-Forwarded-For', $forwarded->clientIp() === '203.0.113.9', $forwarded->clientIp());

$loopback = Request::fromArray('GET', '/', [], [], '', ['REMOTE_ADDR' => '127.0.0.1']);
$assert('requisição local é reconhecida como loopback', $loopback->isLoopback());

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

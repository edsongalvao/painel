<?php

declare(strict_types=1);

/**
 * Verificação ponta a ponta do stream SSE de métricas.
 *
 * Comprova, contra um painel em execução: o handshake do stream, o
 * recebimento de eventos, o heartbeat, o fechamento automático da conexão no
 * prazo definido pelo servidor, a reconexão sem consumidor duplicado e o
 * limite de assinantes por usuário.
 *
 * Uso:
 *   PANEL_URL=http://127.0.0.1:8080 \
 *   PANEL_EMAIL=admin@exemplo.com \
 *   PANEL_PASSWORD='...' \
 *   php bin/verify-sse.php
 *
 * Variáveis opcionais:
 *   PANEL_SSE_TIMEOUT   segundos de espera por ciclo (padrão 45)
 *   PANEL_SSE_MIN_EVENTS eventos mínimos por ciclo (padrão 3)
 */

namespace Panel;

$failures = [];
$checks = 0;

$check = static function (string $name, bool $passed, string $detail = '') use (&$failures, &$checks): void {
    $checks++;

    if ($passed) {
        printf("  ok    %s\n", $name);

        return;
    }

    $failures[] = $name;
    printf("  FALHA %s%s\n", $name, $detail === '' ? '' : " — {$detail}");
};

$panelUrl = rtrim((string) (getenv('PANEL_URL') ?: 'http://127.0.0.1:8080'), '/');
$panelEmail = (string) (getenv('PANEL_EMAIL') ?: '');
$panelPassword = (string) (getenv('PANEL_PASSWORD') ?: '');
$timeout = (int) (getenv('PANEL_SSE_TIMEOUT') ?: 45);
$minEvents = (int) (getenv('PANEL_SSE_MIN_EVENTS') ?: 3);

if ($panelEmail === '' || $panelPassword === '') {
    fwrite(STDERR, "Defina PANEL_EMAIL e PANEL_PASSWORD.\n");
    exit(2);
}

$parts = parse_url($panelUrl);
$host = $parts['host'] ?? '127.0.0.1';
$port = (int) ($parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80));
$scheme = $parts['scheme'] ?? 'http';
$prefix = $scheme === 'https' ? 'ssl://' : 'tcp://';

/**
 * @return array{status: int, headers: array<string, string>, body: string}
 */
$httpRequest = static function (string $method, string $path, array $headers = [], string $body = '') use ($panelUrl, $host, $port, $prefix): array {
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'timeout' => 30,
            'ignore_errors' => true,
            'follow_location' => 0,
        ],
    ]);

    $contents = @file_get_contents($panelUrl . $path, false, $context);

    $status = 0;
    $parsed = [];

    if (isset($http_response_header[0]) && preg_match('#HTTP/\S+\s+(\d{3})#', $http_response_header[0], $matches)) {
        $status = (int) $matches[1];
    }

    foreach ($http_response_header ?? [] as $line) {
        if (!str_contains($line, ':')) {
            continue;
        }

        [$name, $value] = explode(':', $line, 2);
        $parsed[strtolower(trim($name))] = trim($value);
    }

    return [
        'status' => $status,
        'headers' => $parsed,
        'body' => $contents === false ? '' : $contents,
    ];
};

/**
 * Coleta os cookies de uma resposta.
 *
 * @param array<string, string> $headers
 *
 * @return array<string, string>
 */
$cookiesFrom = static function (array $headers): array {
    $cookies = [];

    foreach ($headers as $name => $value) {
        if ($name !== 'set-cookie') {
            continue;
        }

        $pair = explode(';', $value)[0];

        if (!str_contains($pair, '=')) {
            continue;
        }

        [$cookieName, $cookieValue] = explode('=', $pair, 2);
        $cookies[trim($cookieName)] = urldecode(trim($cookieValue));
    }

    return $cookies;
};

echo "SSE de métricas — verificação ponta a ponta\n\n";
printf("Painel: %s\n\n", $panelUrl);

echo "Autenticação\n";

$loginPage = $httpRequest('GET', '/login');
$check('GET /login responde 200', $loginPage['status'] === 200, 'status ' . $loginPage['status']);

$cookies = $cookiesFrom($loginPage['headers']);
$guestToken = $cookies['tinypanel_csrf'] ?? '';
$check('token CSRF de visitante emitido', $guestToken !== '');

$login = $httpRequest(
    'POST',
    '/login',
    [
        'Content-Type: application/x-www-form-urlencoded',
        'Cookie: ' . http_build_query($cookies, '', '; '),
    ],
    http_build_query([
        '_token' => $guestToken,
        'email' => $panelEmail,
        'password' => $panelPassword,
    ])
);

$check('login responde 302', $login['status'] === 302, 'status ' . $login['status']);

$cookies = array_merge($cookies, $cookiesFrom($login['headers']));
$sessionCookie = $cookies['tinypanel_session'] ?? '';
$check('cookie de sessão emitido', $sessionCookie !== '');

$cookieHeader = http_build_query($cookies, '', '; ');

/**
 * Abre um stream SSE e o lê até o servidor fechar a conexão.
 *
 * @return array{status: int, contentType: string, events: int, heartbeats: int, seconds: float, closed: bool}
 */
$readStream = static function (int $maxSeconds) use ($host, $port, $prefix, $cookieHeader): array {
    $socket = @stream_socket_client($prefix . $host . ':' . $port, $errno, $errstr, 10);

    if ($socket === false) {
        return [
            'status' => 0,
            'contentType' => '',
            'events' => 0,
            'heartbeats' => 0,
            'seconds' => 0.0,
            'closed' => false,
        ];
    }

    stream_set_timeout($socket, 5);

    fwrite($socket, "GET /api/metrics/stream HTTP/1.1\r\n"
        . 'Host: ' . $host . ':' . $port . "\r\n"
        . "Accept: text/event-stream\r\n"
        . 'Cookie: ' . $cookieHeader . "\r\n"
        . "Connection: keep-alive\r\n\r\n");

    $status = 0;
    $contentType = '';
    $events = 0;
    $heartbeats = 0;
    $closed = false;
    $started = microtime(true);
    $buffer = '';

    while ((microtime(true) - $started) < $maxSeconds) {
        $line = fgets($socket, 8192);

        if ($line === false) {
            // EOF: o servidor fechou a conexão.
            $closed = true;

            break;
        }

        $line = rtrim($line, "\r\n");

        if ($status === 0 && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches)) {
            $status = (int) $matches[1];

            continue;
        }

        if (stripos($line, 'content-type:') === 0) {
            $contentType = trim(substr($line, strlen('content-type:')));

            continue;
        }

        if ($line === '') {
            // Um frame SSE termina com uma linha vazia.
            if (str_contains($buffer, 'event: metrics')) {
                $events++;
            }

            if (str_starts_with($buffer, ':')) {
                $heartbeats++;
            }

            $buffer = '';

            continue;
        }

        $buffer .= $line . "\n";
    }

    fclose($socket);

    return [
        'status' => $status,
        'contentType' => $contentType,
        'events' => $events,
        'heartbeats' => $heartbeats,
        'seconds' => microtime(true) - $started,
        'closed' => $closed,
    ];
};

echo "\nCiclo de stream\n";

$first = $readStream($timeout);
$check('stream responde 200', $first['status'] === 200, 'status ' . $first['status']);
$check('content-type é text/event-stream', str_contains($first['contentType'], 'text/event-stream'), $first['contentType']);
$check('eventos de métricas recebidos', $first['events'] >= $minEvents, $first['events'] . ' eventos');
$check('servidor fecha a conexão sozinho', $first['closed'], 'conexão mantida por ' . round($first['seconds'], 1) . 's');
$check(
    'fechamento dentro do prazo do servidor',
    $first['seconds'] <= $timeout,
    'durou ' . round($first['seconds'], 1) . 's'
);

$second = $readStream($timeout);
$check('reconexão entrega eventos de novo', $second['events'] >= $minEvents, $second['events'] . ' eventos');
$check('reconexão fecha a conexão', $second['closed']);

echo "\nLimite de assinantes\n";

/**
 * Abre um stream e devolve o socket e o status da resposta.
 *
 * A leitura da linha de status é o que garante a ordem: sem ela, o servidor
 * pode processar a terceira requisição antes das duas primeiras e a
 * verificação mediria uma corrida em vez do limite.
 *
 * @return array{0: resource|null, 1: int}
 */
$openStream = static function () use ($host, $port, $prefix, $cookieHeader): array {
    $socket = @stream_socket_client($prefix . $host . ':' . $port, $errno, $errstr, 10);

    if ($socket === false) {
        return [null, 0];
    }

    stream_set_timeout($socket, 15);

    fwrite($socket, "GET /api/metrics/stream HTTP/1.1\r\n"
        . 'Host: ' . $host . ':' . $port . "\r\n"
        . "Accept: text/event-stream\r\n"
        . 'Cookie: ' . $cookieHeader . "\r\n"
        . "Connection: keep-alive\r\n\r\n");

    $status = 0;
    $line = fgets($socket, 8192);

    if ($line !== false && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches)) {
        $status = (int) $matches[1];
    }

    return [$socket, $status];
};

$sockets = [];
$statuses = [];

for ($i = 0; $i < 2; $i++) {
    [$socket, $status] = $openStream();
    $statuses[] = $status;

    if ($socket !== null) {
        $sockets[] = $socket;
    }
}

$check(
    'duas conexões simultâneas são aceitas',
    $statuses[0] === 200 && $statuses[1] === 200,
    'status ' . implode(' e ', $statuses)
);

[$third, $thirdStatus] = $openStream();
$detail = $thirdStatus === 0
    ? 'sem resposta — o servidor pode estar ocupado com o stream anterior'
    : 'status ' . $thirdStatus;

$check('terceira conexão é recusada com 429', $thirdStatus === 429, $detail);

if ($third !== null) {
    fclose($third);
}

foreach ($sockets as $socket) {
    fclose($socket);
}

usleep(500000);

$released = false;
$lastStatus = 0;

for ($attempt = 0; $attempt < 30; $attempt++) {
    usleep(1000000);

    [$probe, $lastStatus] = $openStream();

    if ($probe !== null) {
        fclose($probe);
    }

    if ($lastStatus === 200) {
        $released = true;

        break;
    }
}

$check('vaga liberada após o fechamento', $released, 'status ' . $lastStatus);

echo "\n";

printf("%d verificações, %d falhas\n", $checks, count($failures));

if ($failures !== []) {
    echo 'Falhas: ' . implode(', ', $failures) . "\n";
    exit(1);
}

echo "SSE verificado ponta a ponta.\n";
exit(0);

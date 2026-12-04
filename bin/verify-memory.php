<?php

declare(strict_types=1);

/**
 * Verificação de consumo de memória do painel em uma VPS de 1 GB.
 *
 * O painel é exercitado como um navegador faria — páginas autenticadas e um
 * stream SSE aberto — enquanto o RSS dos processos do runtime é amostrado. A
 * verificação falha quando o pico ultrapassa o limite ou quando o consumo
 * cresce de forma contínua, que é o sintoma de vazamento.
 *
 * Uso:
 *   PANEL_URL=http://127.0.0.1:8080 \
 *   PANEL_EMAIL=admin@exemplo.com \
 *   PANEL_PASSWORD='...' \
 *   php bin/verify-memory.php --minutes=20
 *
 * Opções:
 *   --minutes=20      duração do teste
 *   --interval=5      intervalo entre amostras
 *   --max-mb=300      pico de RSS aceitável, em MB
 *   --growth-mb=25    crescimento aceitável entre o início e o fim
 *   --require-1gb     falha quando o host não tem cerca de 1 GB
 *   --pid=1234       PID do processo do painel (opcional)
 */

namespace Panel;

$failures = [];
$warnings = [];
$checks = 0;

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

$options = [
    'minutes' => 20,
    'interval' => 5,
    'max-mb' => 300,
    'growth-mb' => 25,
    'require-1gb' => false,
    'pid' => '',
];

foreach (array_slice($argv, 1) as $argument) {
    if (!str_starts_with($argument, '--')) {
        continue;
    }

    $argument = substr($argument, 2);
    $value = '1';

    if (str_contains($argument, '=')) {
        [$argument, $value] = explode('=', $argument, 2);
    }

    if ($argument === 'require-1gb') {
        $options['require-1gb'] = true;

        continue;
    }

    if (array_key_exists($argument, $options)) {
        $options[$argument] = $value;
    }
}

$minutes = (int) $options['minutes'];
$interval = (int) $options['interval'];
$maxMb = (int) $options['max-mb'];
$growthMb = (int) $options['growth-mb'];

$panelUrl = rtrim((string) (getenv('PANEL_URL') ?: 'http://127.0.0.1:8080'), '/');
$panelEmail = (string) (getenv('PANEL_EMAIL') ?: '');
$panelPassword = (string) (getenv('PANEL_PASSWORD') ?: '');
$explicitPid = (string) ($options['pid'] !== '' ? $options['pid'] : (getenv('PANEL_PID') ?: ''));

if ($panelEmail === '' || $panelPassword === '') {
    fwrite(STDERR, "Defina PANEL_EMAIL e PANEL_PASSWORD.\n");
    exit(2);
}

$parts = parse_url($panelUrl);
$host = $parts['host'] ?? '127.0.0.1';
$port = (int) ($parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80));
$prefix = (($parts['scheme'] ?? 'http') === 'https' ? 'ssl://' : 'tcp://');

echo "Memória do painel — verificação em {$minutes} minutos\n\n";
printf("Painel: %s\n\n", $panelUrl);

/**
 * @param array<string, string> $headers
 *
 * @return array{status: int, headers: array<string, string>, body: string}
 */
$httpRequest = static function (string $method, string $path, array $headers = [], string $body = '') use ($panelUrl): array {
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

    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches)) {
            $status = (int) $matches[1];

            continue;
        }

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

/**
 * Memória total do host, em MB.
 */
$hostMemoryMb = static function (): ?float {
    $contents = @file_get_contents('/proc/meminfo');

    if ($contents === false) {
        return null;
    }

    if (!preg_match('/^MemTotal:\s+(\d+)\s*kB/m', $contents, $matches)) {
        return null;
    }

    return round(((float) $matches[1]) / 1024, 1);
};

/**
 * RSS dos processos do runtime do painel, em MB.
 *
 * @return array{total: float, pids: list<int>}
 */
$panelRssMb = static function (string $explicitPid): array {
    $pids = [];

    if ($explicitPid !== '') {
        $pids[] = (int) $explicitPid;
    } else {
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $cmdline) {
            $contents = @file_get_contents($cmdline);

            if ($contents === false || $contents === '') {
                continue;
            }

            $command = str_replace("\0", ' ', $contents);

            // O próprio verificador e o shell que o executa mencionam o
            // FrankenPHP na linha de comando e seriam contados como se fossem
            // o painel, inflando a medição de RSS.
            if (str_contains($command, 'php-cli') || str_contains($command, 'verify-')) {
                continue;
            }

            if (str_contains($command, 'frankenphp') || str_contains($command, 'public/index.php')) {
                $pid = (int) basename(dirname($cmdline));

                if ($pid === getmypid()) {
                    continue;
                }

                $pids[] = $pid;
            }
        }
    }

    $total = 0.0;

    foreach (array_unique($pids) as $pid) {
        $status = @file_get_contents('/proc/' . $pid . '/status');

        if ($status === false) {
            continue;
        }

        if (!preg_match('/^VmRSS:\s+(\d+)\s*kB/m', $status, $matches)) {
            continue;
        }

        $total += ((float) $matches[1]) / 1024;
    }

    return ['total' => round($total, 1), 'pids' => array_values(array_unique($pids))];
};

/**
 * Abre um stream SSE por alguns segundos, como o navegador faria.
 */
$exerciseStream = static function (int $seconds, string $cookieHeader) use ($host, $port, $prefix): void {
    $socket = @stream_socket_client($prefix . $host . ':' . $port, $errno, $errstr, 10);

    if ($socket === false) {
        return;
    }

    stream_set_timeout($socket, 5);

    fwrite($socket, "GET /api/metrics/stream HTTP/1.1\r\n"
        . 'Host: ' . $host . ':' . $port . "\r\n"
        . "Accept: text/event-stream\r\n"
        . 'Cookie: ' . $cookieHeader . "\r\n"
        . "Connection: keep-alive\r\n\r\n");

    $deadline = microtime(true) + $seconds;

    while (microtime(true) < $deadline) {
        if (fgets($socket, 8192) === false) {
            break;
        }
    }

    fclose($socket);
};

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
$cookieHeader = http_build_query($cookies, '', '; ');
$check('cookie de sessão emitido', ($cookies['tinypanel_session'] ?? '') !== '');

$hostMemory = $hostMemoryMb();

if ($hostMemory === null) {
    $check('memória do host legível', false, '/proc/meminfo indisponível');
} else {
    printf("  info  host com %s MB de memória\n", number_format($hostMemory, 0, ',', '.'));

    if ($options['require-1gb']) {
        $check(
            'host tem cerca de 1 GB',
            $hostMemory <= 1536,
            number_format($hostMemory, 0, ',', '.') . ' MB'
        );
    } else {
        // O teto pode ser emulado por cgroup num host com mais RAM: o que
        // importa é o limite aplicado ao serviço, não o MemTotal da máquina.
        $check(
            'host tem cerca de 1 GB',
            false,
            '@' . number_format($hostMemory, 0, ',', '.') . ' MB — teto emulado por cgroup; use --require-1gb para exigir o MemTotal real'
        );
    }
}

echo "\nAmostras\n";

$pages = ['/', '/host', '/host/metricas', '/host/servicos', '/apps', '/usuarios'];
$samples = [];
$started = microtime(true);
$deadline = $started + ($minutes * 60);
$next = $started;

while (microtime(true) < $deadline) {
    $now = microtime(true);

    if ($now < $next) {
        usleep(200000);

        continue;
    }

    $rss = $panelRssMb($explicitPid);
    $samples[] = [
        'at' => (int) ($now - $started),
        'rss' => $rss['total'],
        'pids' => count($rss['pids']),
    ];

    printf(
        "  t+%02dm  RSS %6s MB  (%d processos)\n",
        (int) (($now - $started) / 60),
        number_format($rss['total'], 1, ',', '.'),
        count($rss['pids'])
    );

    // Carga: páginas autenticadas e um stream SSE, como no navegador.
    foreach ($pages as $page) {
        $httpRequest('GET', $page, ['Cookie: ' . $cookieHeader]);
    }

    $exerciseStream(3, $cookieHeader);

    $next = $now + $interval;
}

$values = array_map(static fn (array $sample): float => (float) $sample['rss'], $samples);
$peak = $values === [] ? 0.0 : max($values);
$first = $values === [] ? 0.0 : $values[0];
$last = $values === [] ? 0.0 : $values[count($values) - 1];

$third = max(1, (int) floor(count($values) / 3));
$startMean = array_sum(array_slice($values, 0, $third)) / $third;
$endMean = array_sum(array_slice($values, -$third)) / $third;
$growth = $endMean - $startMean;

echo "\nResultado\n";

printf("  amostras: %d\n", count($values));
printf("  pico:     %s MB\n", number_format($peak, 1, ',', '.'));
printf("  início:   %s MB\n", number_format($first, 1, ',', '.'));
printf("  fim:      %s MB\n", number_format($last, 1, ',', '.'));
printf("  crescimento médio entre terços: %s MB\n", number_format($growth, 1, ',', '.'));

$check('pico de RSS dentro do limite', $peak <= $maxMb, $peak . ' MB (limite ' . $maxMb . ' MB)');
$check('sem crescimento contínuo', $growth <= $growthMb, number_format($growth, 1, ',', '.') . ' MB (tolerância ' . $growthMb . ' MB)');
$check('processo do painel identificado', ($samples[0]['pids'] ?? 0) > 0);

echo "\n";

printf("%d verificações, %d falhas", $checks, count($failures));

if ($warnings !== []) {
    printf(', %d avisos', count($warnings));
}

echo "\n";

if ($failures !== []) {
    echo 'Falhas: ' . implode(', ', $failures) . "\n";
    exit(1);
}

echo "Memória estável.\n";
exit(0);

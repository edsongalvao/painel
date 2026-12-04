<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($path === '/health') {
    if ($method !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        return;
    }
    header('Content-Type: application/json');
    echo json_encode([
        'status' => 'ok',
        'runtime' => 'frankenphp',
        'mode' => 'worker',
    ], JSON_UNESCAPED_SLASHES);
    return;
}

try {
$database = new \Panel\Database\Database();
$database->migrate();
$sessionManager = new \Panel\Security\SessionManager($database, $_SERVER);
$session = $sessionManager->getOrCreate();
$sessionManager->pruneExpired();
$auth = new \Panel\Auth\AuthService($database);
$audit = new \Panel\Audit\AuditLogger($database);
$gate = new \Panel\Security\GateService();
$user = $auth->findById(isset($session['user_id']) ? (int) $session['user_id'] : null);
$metrics = new \Panel\Telemetry\MetricsService();

$redirect = static function (string $location): never {
    header('Location: ' . $location);
    throw new \Panel\Http\RequestHalt();
};

$json = static function (array $payload, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    throw new \Panel\Http\RequestHalt();
};

$requireCsrf = static function () use ($sessionManager, $session, $json): void {
    $token = $_POST['csrf_token'] ?? null;
    if (!$sessionManager->validateCsrf($session, is_string($token) ? $token : null)) {
        $json(['error' => 'Token CSRF inválido'], 419);
    }
};

$describeFailure = static function (Throwable $exception, string $context): array {
    if ($exception instanceof \Panel\Http\RequestHalt) {
        throw $exception;
    }
    if ($exception instanceof InvalidArgumentException || $exception instanceof DomainException) {
        return [
            'status' => 400,
            'message' => $exception->getMessage(),
        ];
    }

    $reference = bin2hex(random_bytes(8));
    error_log('Panel failure [' . $reference . '] ' . $context . ': ' . get_class($exception));
    return [
        'status' => 500,
        'message' => 'Falha interna. Referência: ' . $reference,
    ];
};

if ($path === '/setup' && $method === 'GET') {
    if ($auth->hasUsers()) {
        $redirect('/login');
    }
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Setup</title><link rel="stylesheet" href="/assets/app.css"></head><body class="auth-page">';
    echo '<main class="card auth-card">';
    echo '<h1>Criar administrador</h1><form method="post">';
    echo \Panel\Security\Csrf::field($session);
    echo '<label class="field">E-mail<input type="email" name="email" required></label>';
    echo '<label class="field">Senha<input type="password" name="password" minlength="12" maxlength="72" required></label>';
    echo '<button class="button" type="submit" style="margin-top:16px">Criar administrador</button></form></main></body></html>';
    return;
}

if ($path === '/setup' && $method === 'POST') {
    $requireCsrf();
    try {
        $created = $auth->createAdmin(
            (string) ($_POST['email'] ?? ''),
            (string) ($_POST['password'] ?? '')
        );
        $session = $sessionManager->bindUser($session, (int) $created['id']);
        $audit->record((int) $created['id'], 'auth.setup_admin', 'users', $session['ip_address']);
        $redirect('/admin');
    } catch (Throwable $exception) {
        $failure = $describeFailure($exception, 'initial setup');
        http_response_code($failure['status']);
        echo htmlspecialchars($failure['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return;
    }
}

if ($path === '/login' && $method === 'GET') {
    if ($user !== null) {
        $redirect('/admin');
    }
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Login</title><link rel="stylesheet" href="/assets/app.css"></head><body class="auth-page">';
    echo '<main class="card auth-card">';
    echo '<h1>Entrar</h1><form method="post">';
    echo \Panel\Security\Csrf::field($session);
    echo '<label class="field">E-mail<input type="email" name="email" required></label>';
    echo '<label class="field">Senha<input type="password" name="password" required></label>';
    echo '<button class="button" type="submit" style="margin-top:16px">Entrar</button></form></main></body></html>';
    return;
}

if ($path === '/login' && $method === 'POST') {
    $requireCsrf();
    $loggedIn = $auth->login(
        (string) ($_POST['email'] ?? ''),
        (string) ($_POST['password'] ?? '')
    );
    if ($loggedIn === null) {
        http_response_code(401);
        echo 'Credenciais inválidas.';
        return;
    }
    $session = $sessionManager->bindUser($session, (int) $loggedIn['id']);
    $audit->record((int) $loggedIn['id'], 'auth.login', 'session', $session['ip_address']);
    $redirect('/admin');
}

if ($path === '/logout' && $method === 'POST') {
    $requireCsrf();
    if ($user !== null) {
        $audit->record((int) $user['id'], 'auth.logout', 'session', $session['ip_address']);
    }
    $sessionManager->destroy($session);
    $redirect('/login');
}

if ($path === '/api/access' && $method === 'GET') {
    if ($user === null) {
        $json(['error' => 'Autenticação requerida'], 401);
    }
    if (!$gate->allows($user, 'telemetry.view')) {
        $json(['error' => 'Acesso negado'], 403);
    }
    $json([
        'role' => $user['role'],
        'permissions' => [
            'telemetry.view' => $gate->allows($user, 'telemetry.view'),
            'logs.view' => $gate->allows($user, 'logs.view'),
            'app.save' => $gate->allows($user, 'app.save'),
            'container.control' => $gate->allows($user, 'container.control'),
            'maintenance.run' => $gate->allows($user, 'maintenance.run'),
            'console.access' => $gate->allows($user, 'console.access'),
        ],
    ]);
}

if ($path === '/partial/overview' && $method === 'GET') {
    if ($user === null || !$gate->allows($user, 'telemetry.view')) {
        http_response_code(401);
        return;
    }
    $metric = $metrics->read();
    $database->recordMetric($metric);
    $database->pruneMetricSamples();
    $ramAlert = $metric['ram_percent'] >= 80;
    $diskAlert = $metric['disk_percent'] >= 80;
    header('Content-Type: text/html; charset=UTF-8');
    echo '<div class="grid grid-4">';
    echo '<article class="card"><div class="card-title">CPU</div><div class="metric">' . number_format($metric['cpu_percent'], 1) . '%</div><div class="muted">Carga: ' . number_format($metric['load_1m'], 2) . '</div></article>';
    echo '<article class="card"><div class="card-title">Memória</div><div class="metric">' . number_format($metric['ram_used_mb'] / 1024, 2) . ' GB</div><div class="muted' . ($ramAlert ? ' style="color:var(--warning)"' : '') . '">' . number_format($metric['ram_percent'], 1) . '% utilizada</div></article>';
    echo '<article class="card"><div class="card-title">Disco</div><div class="metric">' . number_format($metric['disk_used_gb'], 1) . ' GB</div><div class="muted' . ($diskAlert ? ' style="color:var(--warning)"' : '') . '">' . number_format($metric['disk_percent'], 1) . '% utilizado</div></article>';
    echo '<article class="card"><div class="card-title">Status</div><div class="metric status"><span class="status-dot"></span>Online</div><div class="muted">SWAP: ' . number_format($metric['swap_percent'], 1) . '%</div></article>';
    echo '</div>';
    return;
}

if ($path === '/api/metrics' && $method === 'GET') {
    if ($user === null || !$gate->allows($user, 'telemetry.view')) {
        $json(['error' => 'Acesso negado'], 403);
    }
    $metric = $metrics->read();
    $database->recordMetric($metric);
    $database->pruneMetricSamples();
    $json([
        'metric' => $metric,
        'status' => $metrics->status(),
        'history' => $metrics->history($database),
        'alerts' => [
            'ram' => $metric['ram_percent'] >= 80,
            'disk' => $metric['disk_percent'] >= 80,
        ],
    ]);
}

if ($path === '/deploy' && $method === 'POST') {
        if ($user === null) {
            $json(['error' => 'Autenticação requerida'], 401);
        }
        if (!$gate->allows($user, 'app.save')) {
            $json(['error' => 'Acesso negado'], 403);
        }
        $requireCsrf();

        try {
            $name = strtolower(trim((string) ($_POST['name'] ?? '')));
            $preset = (string) ($_POST['preset'] ?? '');
            $domain = trim((string) ($_POST['domain'] ?? ''));
            $envText = (string) ($_POST['env'] ?? '');
            $domain = $domain !== '' ? $domain : null;

            $environment = [];
            foreach (preg_split('/\R/', $envText) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                $separator = strpos($line, '=');
                if ($separator === false) {
                    throw new InvalidArgumentException('Linha de ambiente inválida.');
                }
                $key = strtoupper(trim(substr($line, 0, $separator)));
                $value = trim(substr($line, $separator + 1));
                $environment[$key] = $value;
            }

            $appsDirectory = getenv('PANEL_APPS_DIR') ?: dirname(__DIR__) . '/data/apps';
            $compose = new \Panel\Docker\ComposeService($appsDirectory);
            $compose->ensureNetwork();
            $ingress = (new \Panel\Proxy\PortGuard())->detectIngress();
            if ($domain !== null && ($ingress['80'] || $ingress['443'])) {
                $audit->record((int) $user['id'], 'app.deploy.ingress_detected', $name, $session['ip_address'], [
                    'port_80' => $ingress['80'],
                    'port_443' => $ingress['443'],
                    'proxy_action' => 'preserved',
                ]);
            }
            $files = $compose->create($name, $preset, $domain, $environment);

            $cipher = new \Panel\Security\EnvCipher(
                getenv('PANEL_ENV_KEY') ?: '/etc/vps-panel/env.key'
            );
            $encrypted = $cipher->encrypt($envText);

            $now = gmdate('Y-m-d\TH:i:s\Z');
            $stmt = $database->pdo()->prepare(
                'INSERT INTO apps (name, preset, domain, compose_path, status, env_ciphertext, created_at, updated_at)
                 VALUES (:name, :preset, :domain, :compose_path, \'pending\', :env_ciphertext, :created_at, :updated_at)'
            );
            $stmt->execute([
                'name' => $name,
                'preset' => $preset,
                'domain' => $domain,
                'compose_path' => $files['compose_file'],
                'env_ciphertext' => $encrypted,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $docker = new \Panel\Docker\DockerService();
            $docker->composeUp($files['compose_file'], $environment);

            $database->pdo()->prepare(
                'UPDATE apps SET status = \'running\', updated_at = :updated_at WHERE name = :name'
            )->execute([
                'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'name' => $name,
            ]);
            $audit->record((int) $user['id'], 'app.deploy', $name, $session['ip_address'], [
                'preset' => $preset,
                'domain' => $domain,
            ]);
            $redirect('/admin');
        } catch (Throwable $exception) {
            $failure = $describeFailure($exception, 'application deployment');
            http_response_code($failure['status']);
            echo htmlspecialchars($failure['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return;
        }
}

if ($path === '/api/databases' && $method === 'POST') {
    if ($user === null) {
        $json(['error' => 'Autenticação requerida'], 401);
    }
    if (!$gate->allows($user, 'database.manage')) {
        $json(['error' => 'Acesso negado'], 403);
    }
    $requireCsrf();

    try {
        $name = strtolower(trim((string) ($_POST['name'] ?? '')));
        $engine = (string) ($_POST['engine'] ?? '');
        $cipher = new \Panel\Security\EnvCipher(
            getenv('PANEL_ENV_KEY') ?: '/etc/vps-panel/env.key'
        );
        $service = new \Panel\Docker\DatabaseService(
            $database,
            new \Panel\Docker\DockerService(),
            $cipher
        );
        $created = $service->create($name, $engine);
        $audit->record((int) $user['id'], 'database.create', $name, $session['ip_address'], [
            'engine' => $engine,
            'container' => $created['container_name'],
        ]);
        $json(['status' => 'created', 'database' => $created]);
    } catch (Throwable $exception) {
        $failure = $describeFailure($exception, 'database provisioning');
        $json(['error' => $failure['message']], $failure['status']);
    }
}

if ($path === '/api/container/action' && $method === 'POST') {
    if ($user === null) {
        $json(['error' => 'Autenticação requerida'], 401);
    }
    if (!$gate->allows($user, 'container.control')) {
        $json(['error' => 'Acesso negado'], 403);
    }
    $requireCsrf();

    $container = (string) ($_POST['container'] ?? '');
    $action = (string) ($_POST['action'] ?? '');
    $confirmed = (($_POST['confirmed'] ?? '') === 'yes');
    try {
        $docker = new \Panel\Docker\DockerService();
        match ($action) {
            'start' => $docker->start($container),
            'stop' => $docker->stop($container),
            'restart' => $docker->restart($container),
            'remove' => $confirmed ? $docker->remove($container) : throw new InvalidArgumentException('Remoção requer confirmação.'),
            default => throw new InvalidArgumentException('Ação de container inválida.'),
        };
        $audit->record((int) $user['id'], 'container.' . $action, $container, $session['ip_address']);
        $json(['status' => 'ok', 'action' => $action, 'container' => $container]);
    } catch (Throwable $exception) {
        $failure = $describeFailure($exception, 'container action');
        $json(['error' => $failure['message']], $failure['status']);
    }
}

if (str_starts_with($path, '/api/container/') && str_ends_with($path, '/inspect') && $method === 'GET') {
    if ($user === null || !$gate->allows($user, 'container.control')) {
        $json(['error' => 'Acesso negado'], 403);
    }
    $container = basename(substr($path, 0, -strlen('/inspect')));
    try {
        $details = (new \Panel\Docker\DockerService())->inspect($container);
        $json(['container' => $container, 'details' => $details]);
    } catch (Throwable $exception) {
        $failure = $describeFailure($exception, 'container inspection');
        $json(['error' => $failure['message']], $failure['status']);
    }
}

if ($path === '/api/firewall' && $method === 'GET') {
    if ($user === null || !$gate->allows($user, 'firewall.manage')) {
        $json(['error' => 'Acesso negado'], 403);
    }
    $service = new \Panel\Firewall\FirewallService(
        $database,
        new \Panel\System\WrapperClient()
    );
    $json(['rules' => $service->rules()]);
}

if ($path === '/api/firewall' && $method === 'POST') {
    if ($user === null || !$gate->allows($user, 'firewall.manage')) {
        $json(['error' => 'Acesso negado'], 403);
    }
    $requireCsrf();
    try {
        $action = (string) ($_POST['action'] ?? '');
        $port = filter_var($_POST['port'] ?? null, FILTER_VALIDATE_INT);
        $protocol = (string) ($_POST['protocol'] ?? 'tcp');
        $ruleAction = isset($_POST['rule_action']) ? (string) $_POST['rule_action'] : null;
        if ($port === false) {
            throw new InvalidArgumentException('Porta inválida.');
        }
        $service = new \Panel\Firewall\FirewallService(
            $database,
            new \Panel\System\WrapperClient()
        );
        $service->apply($action, $port, $protocol, $ruleAction);
        $audit->record((int) $user['id'], 'firewall.' . $action, (string) $port, $session['ip_address'], [
            'protocol' => $protocol,
            'rule_action' => $ruleAction,
        ]);
        $json(['status' => 'ok']);
    } catch (Throwable $exception) {
        $failure = $describeFailure($exception, 'firewall action');
        $json(['error' => $failure['message']], $failure['status']);
    }
}

if ($path === '/api/ssh-keys' && $method === 'GET') {
    if ($user === null || !$gate->allows($user, 'ssh.manage')) {
        $json(['error' => 'Acesso negado'], 403);
    }
    $service = new \Panel\Ssh\SshKeyService(
        $database,
        new \Panel\System\WrapperClient()
    );
    $json(['keys' => $service->keys()]);
}

if ($path === '/api/ssh-keys' && $method === 'POST') {
    if ($user === null || !$gate->allows($user, 'ssh.manage')) {
        $json(['error' => 'Acesso negado'], 403);
    }
    $requireCsrf();
    try {
        $service = new \Panel\Ssh\SshKeyService(
            $database,
            new \Panel\System\WrapperClient()
        );
        $fingerprint = $service->add(
            (string) ($_POST['public_key'] ?? ''),
            (string) ($_POST['label'] ?? '')
        );
        $audit->record((int) $user['id'], 'ssh_key.add', $fingerprint, $session['ip_address']);
        $json(['status' => 'created', 'fingerprint' => $fingerprint]);
    } catch (Throwable $exception) {
        $failure = $describeFailure($exception, 'SSH key registration');
        $json(['error' => $failure['message']], $failure['status']);
    }
}

if ($path === '/api/ssh-keys/revoke' && $method === 'POST') {
    if ($user === null || !$gate->allows($user, 'ssh.manage')) {
        $json(['error' => 'Acesso negado'], 403);
    }
    $requireCsrf();
    try {
        $fingerprint = (string) ($_POST['fingerprint'] ?? '');
        (new \Panel\Ssh\SshKeyService(
            $database,
            new \Panel\System\WrapperClient()
        ))->revoke($fingerprint);
        $audit->record((int) $user['id'], 'ssh_key.revoke', $fingerprint, $session['ip_address']);
        $json(['status' => 'revoked']);
    } catch (Throwable $exception) {
        $failure = $describeFailure($exception, 'SSH key revocation');
        $json(['error' => $failure['message']], $failure['status']);
    }
}

if ($path === '/api/logs' && $method === 'GET') {
    if ($user === null || !$gate->allows($user, 'logs.view')) {
        $json(['error' => 'Acesso negado'], 403);
    }
    try {
        $service = new \Panel\Logs\LogService(
            $database,
            new \Panel\Docker\DockerService(),
            new \Panel\Security\EnvCipher(getenv('PANEL_ENV_KEY') ?: '/etc/vps-panel/env.key')
        );
        $result = $service->read(
            (string) ($_GET['source'] ?? 'syslog'),
            (int) ($_GET['tail'] ?? 100),
            (string) ($_GET['filter'] ?? ''),
            isset($_GET['container']) ? (string) $_GET['container'] : null
        );
        $json($result);
    } catch (Throwable $exception) {
        $failure = $describeFailure($exception, 'log query');
        $json(['error' => $failure['message']], $failure['status']);
    }
}

if ($path === '/events/logs' && $method === 'GET') {
    if ($user === null || !$gate->allows($user, 'logs.view')) {
        http_response_code(403);
        echo "event: error\ndata: forbidden\n\n";
        return;
    }
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
    $started = time();
    $lastHash = '';
    $service = new \Panel\Logs\LogService(
        $database,
        new \Panel\Docker\DockerService(),
        new \Panel\Security\EnvCipher(getenv('PANEL_ENV_KEY') ?: '/etc/vps-panel/env.key')
    );
    while (!connection_aborted() && time() - $started < 300) {
        try {
            $result = $service->read(
                (string) ($_GET['source'] ?? 'syslog'),
                (int) ($_GET['tail'] ?? 100),
                (string) ($_GET['filter'] ?? ''),
                isset($_GET['container']) ? (string) $_GET['container'] : null
            );
            $hash = hash('sha256', implode("\n", $result['lines']));
            if ($hash !== $lastHash) {
                echo "event: log\n";
                echo 'data: ' . json_encode($result, JSON_UNESCAPED_SLASHES) . "\n\n";
                $lastHash = $hash;
            } else {
                echo ": heartbeat\n\n";
            }
        } catch (Throwable $exception) {
            $failure = $describeFailure($exception, 'log stream');
            echo "event: log-error\n";
            echo 'data: ' . json_encode(['error' => $failure['message']], JSON_UNESCAPED_SLASHES) . "\n\n";
            break;
        }
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
        sleep(5);
    }
    return;
}

if ($path === '/api/diagnostics' && $method === 'GET') {
    if ($user === null || !$gate->allows($user, 'diagnostics.export')) {
        $json(['error' => 'Acesso negado'], 403);
    }
    $metric = $metrics->read();
    $json([
        'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'runtime' => 'FrankenPHP',
        'php' => PHP_VERSION,
        'metric' => $metric,
        'status' => $metrics->status(),
        'history_count' => count($metrics->history($database)),
    ]);
}

if ($path === '/events/metrics' && $method === 'GET') {
    if ($user === null || !$gate->allows($user, 'telemetry.view')) {
        http_response_code(403);
        echo "event: error\ndata: forbidden\n\n";
        return;
    }
    if (!$metrics->acquireSubscriber()) {
        http_response_code(503);
        echo "event: error\ndata: subscriber-limit\n\n";
        return;
    }

    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
    if (function_exists('header_remove')) {
        header_remove('Content-Encoding');
    }

    $started = time();
    while (!connection_aborted() && time() - $started < 300) {
        $metric = $metrics->read();
        $database->recordMetric($metric);
        $payload = json_encode([
            'metric' => $metric,
            'status' => $metrics->status(),
            'alerts' => [
                'ram' => $metric['ram_percent'] >= 80,
                'disk' => $metric['disk_percent'] >= 80,
            ],
        ], JSON_UNESCAPED_SLASHES);

        echo 'event: metric' . "\n";
        echo 'data: ' . str_replace("\n", '', (string) $payload) . "\n\n";
        echo ": heartbeat\n\n";
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
        sleep(4);
    }
    $metrics->releaseSubscriber();
    return;
}

if ($path === '/admin') {
    if ($user === null) {
        $redirect('/login');
    }
    if (!$gate->allows($user, 'telemetry.view')) {
        http_response_code(403);
        echo 'Acesso negado';
        return;
    }
    header('Content-Type: text/html; charset=UTF-8');
    $email = htmlspecialchars($user['email'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $role = htmlspecialchars($user['role'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $csrf = \Panel\Security\Csrf::field($session);
    $consoleNav = '';
    $consoleAssets = '';
    $consolePanel = '';
    if ($role === 'admin') {
        $consoleNav = '<a href="#console">Console WebSocket</a>';
        $consoleAssets = '<link rel="stylesheet" href="/assets/xterm.css"><script src="/assets/xterm.js" defer></script><script src="/assets/xterm-addon-fit.js" defer></script>';
        $consolePanel = <<<'HTML'
          <article class="card console-card" id="console">
            <div class="console-heading">
              <div><div class="card-title">Console administrativa</div><strong>WebSocket isolado · validade de 15 minutos</strong></div>
              <div class="console-actions">
                <button class="button" id="console-connect" type="button">Conectar</button>
                <button class="button secondary" id="console-disconnect" type="button" disabled>Desconectar</button>
              </div>
            </div>
            <p class="muted">Acesso exclusivo para admin. Apenas comandos de consulta permitidos; comandos arbitrários não são executados.</p>
            <div id="console-status" class="console-status" role="status" aria-live="polite">Desconectado</div>
            <form id="console-auth-form" class="console-auth" hidden>
              <label class="field">Confirme sua senha<input id="console-password" type="password" autocomplete="current-password" maxlength="1024" required></label>
              <button class="button" type="submit">Reautenticar</button>
            </form>
            <div id="console-terminal" class="console-terminal" aria-label="Terminal administrativo"></div>
          </article>
HTML;
    }
    echo <<<HTML
<!doctype html>
<html lang="pt-BR" class="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>VPS Admin</title>
  <link rel="stylesheet" href="/assets/daisyui.min.css">
  <script src="/assets/htmx.min.js" defer></script>
  <script src="/assets/alpine.min.js" defer></script>
  <script src="/assets/tailwind.min.js" defer></script>
  <link rel="stylesheet" href="/assets/app.css">
  {$consoleAssets}
</head>
<body x-data="{ deploy:false, drawer:false, sidebar:false }">
  <div class="app-shell">
    <aside class="sidebar" :class="sidebar ? 'open' : ''">
      <div class="brand"><span class="brand-mark">V</span><span>VPS ADMIN</span></div>
      <nav class="nav">
        <a class="active" href="/admin">Visão geral</a>
        <a href="#apps">Aplicações</a>
        <a href="#databases">Bancos</a>
        <a href="#logs">Logs</a>
        {$consoleNav}
        <a href="#firewall">Firewall</a>
        <a href="#ssh-keys">Chaves SSH</a>
      </nav>
    </aside>
    <main class="main">
      <header class="topbar">
        <div style="display:flex;align-items:center;gap:10px">
          <button class="icon-button mobile-menu" @click="sidebar=!sidebar" aria-label="Abrir menu">☰</button>
          <strong>Visão geral da VPS</strong>
        </div>
        <div style="display:flex;align-items:center;gap:8px">
          <button class="button" @click="deploy=true">Novo Deploy</button>
          <form method="post" action="/logout" style="margin:0" data-console-logout>{$csrf}<button class="button secondary" type="submit">Sair</button></form>
        </div>
      </header>
      <div class="content">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
          <div><div class="card-title">Servidor</div><strong>Cluster SION</strong></div>
          <span class="status"><span class="status-dot"></span> Tudo operacional</span>
        </div>
        <section id="overview" hx-get="/partial/overview" hx-trigger="load, every 4s" hx-swap="innerHTML">
          <div class="grid grid-4">
            <article class="card"><div class="card-title">Carregando</div><div class="metric">...</div></article>
            <article class="card"><div class="card-title">Carregando</div><div class="metric">...</div></article>
            <article class="card"><div class="card-title">Carregando</div><div class="metric">...</div></article>
            <article class="card"><div class="card-title">Carregando</div><div class="metric">...</div></article>
          </div>
        </section>
        <section id="apps" style="margin-top:24px">
          <article class="card">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
              <strong>Aplicações e containers</strong>
              <button class="button secondary" @click="drawer=true">Ver detalhes</button>
            </div>
            <div class="hide-mobile">
              <table class="table">
                <thead><tr><th>Aplicação</th><th>Tipo</th><th>Status</th><th>RAM</th></tr></thead>
                <tbody>
                  <tr><td>nano-app</td><td>Node.js</td><td><span class="status"><span class="status-dot"></span>Online</span></td><td>137 MB</td></tr>
                  <tr><td>postgres-db</td><td>PostgreSQL</td><td><span class="status"><span class="status-dot"></span>Online</span></td><td>312 MB</td></tr>
                </tbody>
              </table>
            </div>
            <form method="post" action="/api/container/action" style="display:flex;gap:8px;margin-top:12px">
              {$csrf}
              <input type="hidden" name="container" value="nano-app">
              <button class="button secondary" type="submit" name="action" value="restart">Reiniciar</button>
              <button class="button secondary" type="submit" name="action" value="stop">Parar</button>
              <input type="hidden" name="confirmed" value="yes">
              <button class="button danger" type="submit" name="action" value="remove" data-confirm-remove>Remover</button>
            </form>
          </article>
        </section>
        <section class="grid grid-3" style="margin-top:24px">
          <article class="card"><div class="card-title">Usuário</div><div style="margin-top:8px">{$email}</div><div class="muted" style="margin-top:4px">Papel: {$role}</div></article>
          <article class="card" id="logs">
            <div class="card-title">Logs do sistema e Docker</div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px">
              <select id="log-source" class="field" style="margin:0;min-width:120px">
                <option value="syslog">Syslog</option>
                <option value="auth">Auth</option>
                <option value="docker">Docker</option>
              </select>
              <input id="log-container" placeholder="Container Docker" style="border:1px solid var(--line);border-radius:10px;background:var(--panel-2);color:var(--text);padding:10px">
              <input id="log-filter" placeholder="Filtrar texto" style="border:1px solid var(--line);border-radius:10px;background:var(--panel-2);color:var(--text);padding:10px">
              <button class="button secondary" type="button" data-log-stream>Acompanhar</button>
            </div>
            <pre id="log-output" style="max-height:280px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;background:var(--bg);padding:12px;border-radius:10px;margin-top:12px">Selecione uma fonte e acompanhe os eventos.</pre>
          </article>
          <article class="card" id="databases">
            <div class="card-title">Bancos Docker</div>
            <form method="post" action="/api/databases" style="margin-top:8px">
              {$csrf}
              <label class="field">Nome<input name="name" required placeholder="banco-principal"></label>
              <label class="field">Engine<select name="engine"><option value="postgresql">PostgreSQL</option><option value="mysql">MySQL</option><option value="redis">Redis</option></select></label>
              <button class="button" type="submit" style="margin-top:12px">Provisionar</button>
            </form>
          </article>
          <article class="card" id="firewall">
            <div class="card-title">Firewall UFW</div>
            <form method="post" action="/api/firewall" style="margin-top:8px">
              {$csrf}
              <label class="field">Ação<select name="action"><option value="allow">Permitir</option><option value="deny">Bloquear</option></select></label>
              <label class="field">Porta<input name="port" type="number" min="1" max="65535" required placeholder="443"></label>
              <label class="field">Protocolo<select name="protocol"><option value="tcp">TCP</option><option value="udp">UDP</option></select></label>
              <button class="button" type="submit" style="margin-top:12px">Aplicar regra</button>
            </form>
            <form method="post" action="/api/firewall" style="margin-top:12px">
              {$csrf}
              <input type="hidden" name="action" value="delete">
              <label class="field">Remover regra<select name="rule_action"><option value="allow">allow</option><option value="deny">deny</option></select></label>
              <label class="field">Porta<input name="port" type="number" min="1" max="65535" required placeholder="443"></label>
              <label class="field">Protocolo<select name="protocol"><option value="tcp">TCP</option><option value="udp">UDP</option></select></label>
              <button class="button danger" type="submit" style="margin-top:12px">Remover regra</button>
            </form>
          </article>
          <article class="card" id="ssh-keys">
            <div class="card-title">Chaves SSH</div>
            <form method="post" action="/api/ssh-keys" style="margin-top:8px">
              {$csrf}
              <label class="field">Rótulo<input name="label" required maxlength="100" placeholder="Notebook pessoal"></label>
              <label class="field">Chave pública<textarea name="public_key" rows="3" required></textarea></label>
              <button class="button" type="submit" style="margin-top:12px">Cadastrar chave</button>
            </form>
          </article>
        </section>
        {$consolePanel}
      </div>
    </main>
  </div>
  <div class="drawer-backdrop" x-show="drawer" @click="drawer=false"></div>
  <aside class="drawer" x-show="drawer" x-transition>
    <div style="display:flex;justify-content:space-between;align-items:center"><strong>Detalhes do container</strong><button class="icon-button" @click="drawer=false">×</button></div>
    <div class="card" style="margin-top:16px"><div class="card-title">Container</div><div style="margin-top:8px">nano-app</div><div class="muted">node:22-alpine</div></div>
  </aside>
  <div class="modal-backdrop" x-show="deploy" @click.self="deploy=false" x-transition>
    <form class="modal" method="post" action="/deploy">
      {$csrf}
      <div style="display:flex;justify-content:space-between"><strong>Novo Deploy</strong><button type="button" class="icon-button" @click="deploy=false">×</button></div>
      <label class="field">Nome da aplicação<input name="name" required placeholder="ex: api-prod"></label>
      <label class="field">Preset<select name="preset"><option>php-frankenphp</option><option>node-api</option><option>python-asgi</option><option>queue-worker</option></select></label>
      <label class="field">Domínio<input name="domain" placeholder="app.example.com"></label>
      <label class="field">Variáveis de ambiente<textarea name="env" rows="5" style="border:1px solid var(--line);border-radius:10px;background:var(--panel-2);color:var(--text);padding:10px"></textarea></label>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:16px"><button type="button" class="button secondary" @click="deploy=false">Cancelar</button><button type="submit" class="button">Criar Deploy</button></div>
    </form>
  </div>
  <script src="/assets/app.js"></script>
</body>
</html>
HTML;
    return;
}

header('Content-Type: text/html; charset=UTF-8');
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>VPS Admin</title>
</head>
<body>
    <main>
        <h1>Painel VPS Admin</h1>
        <p>FrankenPHP Worker mode ativo.</p>
    </main>
</body>
</html>
<?php
} catch (\Panel\Http\RequestHalt) {
    // A resposta (redirect, JSON ou encerramento antecipado) já foi emitida.
} catch (\Throwable $exception) {
    $reference = bin2hex(random_bytes(8));
    error_log(sprintf(
        'Panel failure [%s]: %s: %s in %s:%d',
        $reference,
        $exception::class,
        $exception->getMessage(),
        $exception->getFile(),
        $exception->getLine()
    ));
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    echo 'Falha interna. Referência: ' . $reference;
}

<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$directory = sys_get_temp_dir() . '/vps-panel-phase11-' . bin2hex(random_bytes(8));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Não foi possível criar o diretório de verificação.');
}

$databasePath = $directory . '/panel.sqlite';
$keyPath = $directory . '/env.key';
$composeDirectory = $directory . '/apps';
$backupDirectory = $directory . '/backups';
$databaseLink = $directory . '/database-link.sqlite';
$keyLink = $directory . '/key-link';

try {
    $database = new \Panel\Database\Database($databasePath);
    $database->migrate();
    $auth = new \Panel\Auth\AuthService($database);
    $admin = $auth->createAdmin('phase11@example.test', 'hardening-test-password');

    $_COOKIE = [];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_USER_AGENT'] = 'phase11-verification';
    $sessions = new \Panel\Security\SessionManager($database, $_SERVER);
    $session = $sessions->getOrCreate();
    $anonymousId = $session['id'];
    $anonymousToken = $session['csrf_token'];
    $authenticatedSession = $sessions->bindUser($session, (int) $admin['id']);
    $assert($authenticatedSession['id'] !== $anonymousId, 'Login não rotacionou o ID da sessão.');
    $assert($authenticatedSession['csrf_token'] !== $anonymousToken, 'Login não rotacionou o token CSRF.');
    $oldSession = $database->pdo()->prepare('SELECT 1 FROM sessions WHERE id = :id');
    $oldSession->execute(['id' => $anonymousId]);
    $assert($oldSession->fetchColumn() === false, 'A sessão anterior continuou válida.');

    $cipher = new \Panel\Security\EnvCipher($keyPath);
    $secret = 'phase11-secret-value';
    $assert($cipher->decrypt($cipher->encrypt($secret)) === $secret, 'Cifra AES não preservou o conteúdo.');
    $maintenance = new \Panel\Maintenance\MaintenanceService(
        $database,
        new \Panel\Audit\AuditLogger($database),
        new \Panel\Docker\DockerService(),
        $cipher,
        $backupDirectory
    );
    $assert(is_dir($backupDirectory), 'Diretório de backup ausente.');

    $compose = new \Panel\Docker\ComposeService($composeDirectory);
    $files = $compose->create('phase11-app', 'node-api', null, ['APP_SECRET' => $secret]);
    $assert(!is_file($composeDirectory . '/phase11-app/.env'), 'Arquivo .env em texto claro foi criado.');
    $composeContents = file_get_contents($files['compose_file']);
    $assert(
        is_string($composeContents)
            && str_contains($composeContents, '${PANEL_DEPLOY_ENV_0:?Required environment variable missing}')
            && !str_contains($composeContents, $secret),
        'Compose persistiu o valor de um segredo.'
    );
    if (PHP_OS_FAMILY !== 'Windows') {
        foreach ([
            $databasePath => 0600,
            $keyPath => 0600,
            $composeDirectory => 0750,
            $backupDirectory => 0700,
            $files['compose_file'] => 0640,
        ] as $path => $expectedMode) {
            $assert(
                (fileperms($path) & 0777) === $expectedMode,
                'Permissão insegura: ' . basename($path)
            );
        }
    }

    try {
        $compose->create('phase11-app', 'node-api', null, []);
        throw new RuntimeException('Aplicação existente foi sobrescrita.');
    } catch (InvalidArgumentException) {
    }

    if (PHP_OS_FAMILY !== 'Windows' && function_exists('symlink')) {
        $target = $directory . '/target';
        file_put_contents($target, 'protected');
        if (symlink($target, $keyLink)) {
            try {
                new \Panel\Security\EnvCipher($keyLink);
                throw new RuntimeException('Chave AES via symlink foi aceita.');
            } catch (RuntimeException $exception) {
                if ($exception->getMessage() === 'Chave AES via symlink foi aceita.') {
                    throw $exception;
                }
            }
        }
        if (symlink($databasePath, $databaseLink)) {
            try {
                new \Panel\Database\Database($databaseLink);
                throw new RuntimeException('Banco via symlink foi aceito.');
            } catch (RuntimeException $exception) {
                if ($exception->getMessage() === 'Banco via symlink foi aceito.') {
                    throw $exception;
                }
            }
        }
    }

    $caddyfile = file_get_contents(dirname(__DIR__) . '/config/Caddyfile');
    $assert(
        is_string($caddyfile)
            && str_contains($caddyfile, 'max_size 64KiB')
            && str_contains($caddyfile, 'X-Content-Type-Options nosniff')
            && str_contains($caddyfile, "frame-ancestors 'none'")
            && str_contains($caddyfile, 'request>uri replace "[REDACTED]"')
            && str_contains($caddyfile, 'php_ini display_errors Off')
            && str_contains($caddyfile, 'php_ini file_uploads Off'),
        'Configuração de limites ou cabeçalhos incompleta.'
    );

    $index = file_get_contents(dirname(__DIR__) . '/public/index.php');
    $assert(
        substr_count((string) $index, "&& \$method === 'POST'") === 9
            && substr_count((string) $index, '$requireCsrf();') === 9
            && !str_contains((string) $index, 'onclick='),
        'CSRF ou política CSP incompatível com a interface.'
    );

    $metrics = file_get_contents(dirname(__DIR__) . '/src/Telemetry/MetricsService.php');
    $dockerService = file_get_contents(dirname(__DIR__) . '/src/Docker/DockerService.php');
    $databaseService = file_get_contents(dirname(__DIR__) . '/src/Docker/DatabaseService.php');
    $assert(!str_contains((string) $metrics, 'exec('), 'Consulta de sistema ainda usa shell.');
    $assert(!str_contains((string) $dockerService, 'return $decoded[0]'), 'Inspeção Docker expõe a resposta completa.');
    $assert(
        !str_contains((string) $databaseService, "'POSTGRES_PASSWORD=' . \$password")
            && !str_contains((string) $databaseService, "'MYSQL_ROOT_PASSWORD=' . \$password")
            && !str_contains((string) $databaseService, "'REDIS_PASSWORD=' . \$password"),
        'Credencial ainda é concatenada em argumentos Docker.'
    );
    $assert(
        str_contains((string) $dockerService, 'PANEL_DEPLOY_ENV_')
            && str_contains((string) $dockerService, 'array_values($environment)'),
        'Ambiente do container não é isolado do ambiente do processo Docker.'
    );

    echo "Fase 11: verificação concluída\n";
} finally {
    unset($oldSession, $authenticatedSession, $session, $sessions, $auth, $maintenance, $database);
    foreach ([
        $keyLink,
        $databaseLink,
        $databasePath . '-wal',
        $databasePath . '-shm',
        $databasePath,
        $keyPath,
        $directory . '/target',
        $composeDirectory . '/phase11-app/compose.yaml',
        $composeDirectory . '/phase11-app/proxy.caddy.generated',
    ] as $path) {
        if (is_file($path) || is_link($path)) {
            unlink($path);
        }
    }
    foreach ([$composeDirectory . '/phase11-app', $composeDirectory, $backupDirectory, $directory] as $path) {
        if (is_dir($path) && !is_link($path)) {
            rmdir($path);
        }
    }
}

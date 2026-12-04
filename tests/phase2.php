<?php

declare(strict_types=1);

/**
 * Testes da Fase 2: sessão, RBAC, CSRF e auditoria.
 *
 * O painel é exercitado diretamente, com um banco SQLite em memória e um
 * "navegador" que mantém cookies entre requisições — o mesmo ciclo de vida do
 * navegador real.
 *
 * Uso:
 *   php tests/phase2.php
 */

namespace Panel;

use Panel\Database\Database;
use Panel\Http\Request;
use Panel\Http\Response;
use Panel\Security\GateService;
use Panel\Security\SessionManager;
use Panel\System\Application;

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

/**
 * Navegador de teste: mantém cookies e envia as requisições ao painel.
 */
final class TestClient
{
    /** @var array<string, string> */
    private array $cookies = [];

    public function __construct(private readonly Application $application)
    {
    }

    public function get(string $path, array $headers = [], array $server = []): Response
    {
        return $this->send(Request::fromArray(
            'GET',
            $path,
            [],
            $headers + ['cookie' => $this->cookieHeader()],
            '',
            $server
        ));
    }

    /**
     * @param array<string, string> $fields
     */
    public function post(string $path, array $fields = [], array $headers = [], array $server = []): Response
    {
        $body = http_build_query($fields);

        return $this->send(Request::fromArray(
            'POST',
            $path,
            [],
            $headers + [
                'cookie' => $this->cookieHeader(),
                'content-type' => 'application/x-www-form-urlencoded',
            ],
            $body,
            $server
        ));
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    public function setCookie(string $name, string $value): void
    {
        $this->cookies[$name] = $value;
    }

    private function send(Request $request): Response
    {
        $response = $this->application->handle($request);

        foreach ($response->headerLines() as [$name, $value]) {
            if (strcasecmp($name, 'Set-Cookie') !== 0) {
                continue;
            }

            $pair = explode(';', $value)[0];

            if (!str_contains($pair, '=')) {
                continue;
            }

            [$cookieName, $cookieValue] = explode('=', $pair, 2);
            $cookieName = trim($cookieName);

            if (trim($cookieValue) === '' || str_contains($value, 'Max-Age=0')) {
                unset($this->cookies[$cookieName]);

                continue;
            }

            $this->cookies[$cookieName] = urldecode(trim($cookieValue));
        }

        $this->application->terminate();

        return $response;
    }

    private function cookieHeader(): string
    {
        $pairs = [];

        foreach ($this->cookies as $name => $value) {
            $pairs[] = $name . '=' . $value;
        }

        return implode('; ', $pairs);
    }
}

echo "Fase 2 — sessão, RBAC, CSRF e auditoria\n\n";

$database = Database::inMemory();
$application = Application::createWithDatabase($panelDir, $database);

echo "Banco e migrações\n";

// O WAL só existe em banco de arquivo; o banco em memória usa journal "memory".
$fileDatabase = new Database(sys_get_temp_dir() . '/tinypanel-wal-' . bin2hex(random_bytes(6)) . '.sqlite');
$fileDatabase->migrate();
$assert('modo WAL habilitado em banco de arquivo', $fileDatabase->fetchValue('PRAGMA journal_mode') === 'wal', (string) $fileDatabase->fetchValue('PRAGMA journal_mode'));
$assert('busy_timeout configurado', (int) $fileDatabase->fetchValue('PRAGMA busy_timeout') === 5000);
$assert('chaves estrangeiras ativas', (int) $fileDatabase->fetchValue('PRAGMA foreign_keys') === 1);

$database = Database::inMemory();
$application = Application::createWithDatabase($panelDir, $database);

$assert('esquema na versão 1', $database->schemaVersion() === 1, 'versão ' . $database->schemaVersion());

$tables = array_map(
    static fn (array $row): string => (string) $row['name'],
    $database->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'")
);

foreach (['users', 'sessions', 'audit_logs', 'apps', 'databases', 'firewall_rules', 'metric_samples', 'panel_domains', 'settings'] as $table) {
    $assert('tabela ' . $table . ' criada', in_array($table, $tables, true));
}

echo "\nSetup e login\n";

$client = new TestClient($application);

$assert('nenhum usuário no início', $application->auth()->countUsers() === 0);

$setup = $client->get('/setup', [], ['REMOTE_ADDR' => '127.0.0.1']);
$assert('GET /setup acessível em loopback', $setup->status() === 200, 'status ' . $setup->status());

$remoteSetup = $client->get('/setup', ['x-forwarded-for' => '198.51.100.7']);
$assert('GET /setup bloqueado fora do loopback', $remoteSetup->status() === 404, 'status ' . $remoteSetup->status());

$guestToken = (string) $client->cookie('tinypanel_csrf');
$assert('token CSRF de visitante emitido', $guestToken !== '');

$setup = $client->post('/setup', [
    '_token' => $guestToken,
    'name' => 'Administrador',
    'email' => 'admin@exemplo.test',
    'password' => 'senha-super-segura-1',
], [], ['REMOTE_ADDR' => '127.0.0.1']);

$assert('POST /setup cria o administrador', $setup->status() === 302, 'status ' . $setup->status());
$assert('usuário admin criado', $application->auth()->countUsers() === 1);
$assert('papel do usuário é admin', ($application->auth()->findByEmail('admin@exemplo.test')['role'] ?? null) === 'admin');

$secondSetup = $client->post('/setup', [
    '_token' => $guestToken,
    'name' => 'Intruso',
    'email' => 'intruso@exemplo.test',
    'password' => 'senha-super-segura-2',
], [], ['REMOTE_ADDR' => '127.0.0.1']);

$assert('segundo setup é recusado', $secondSetup->status() === 404, 'status ' . $secondSetup->status());
$assert('nenhum usuário extra criado', $application->auth()->countUsers() === 1);

$loginPage = $client->get('/login');
$guestToken = (string) $client->cookie('tinypanel_csrf');

$failed = $client->post('/login', [
    '_token' => $guestToken,
    'email' => 'admin@exemplo.test',
    'password' => 'senha-errada',
]);

$assert('login com senha errada devolve 401', $failed->status() === 401, 'status ' . $failed->status());
$assert('nenhuma sessão criada no login falho', (int) $database->fetchValue('SELECT COUNT(*) FROM sessions') === 0);

// O login que falha rotaciona o token de visitante; o formulário novo é o válido.
$guestToken = (string) $client->cookie('tinypanel_csrf');
$assert('token de visitante rotacionado após falha', $guestToken !== '');

$login = $client->post('/login', [
    '_token' => $guestToken,
    'email' => 'admin@exemplo.test',
    'password' => 'senha-super-segura-1',
], ['x-forwarded-for' => '203.0.113.10']);

$assert('login válido devolve 302', $login->status() === 302, 'status ' . $login->status());

$sessionToken = (string) $client->cookie(SessionManager::COOKIE_NAME);
$assert('cookie de sessão emitido', $sessionToken !== '');
$assert('cookie tem HttpOnly', str_contains(strtolower((string) $login->header('set-cookie')), 'httponly'));
$assert('cookie tem SameSite=Lax', str_contains((string) $login->header('set-cookie'), 'SameSite=Lax'));
$assert('cookie sem Secure em HTTP', !str_contains((string) $login->header('set-cookie'), 'Secure'));

$secureLogin = new TestClient($application);
$secureLogin->get('/login');
$secureResponse = $secureLogin->post('/login', [
    '_token' => (string) $secureLogin->cookie('tinypanel_csrf'),
    'email' => 'admin@exemplo.test',
    'password' => 'senha-super-segura-1',
], ['x-forwarded-proto' => 'https']);

$assert('cookie ganha Secure sob HTTPS', str_contains((string) $secureResponse->header('set-cookie'), 'Secure'));

echo "\nSessão\n";

$dashboard = $client->get('/', ['x-forwarded-for' => '203.0.113.10']);
$assert('painel acessível com sessão', $dashboard->status() === 200, 'status ' . $dashboard->status());
$assert('sessão sobrevive a múltiplas requisições', $client->get('/api/status')->status() === 200);

$row = $database->fetchOne('SELECT * FROM sessions WHERE token_hash = :hash', [
    'hash' => hash('sha256', $sessionToken),
]);

$assert('token da sessão é guardado apenas como hash', $row !== null);

if ($row !== null) {
    $assert('token em claro não existe no banco', (int) $database->fetchValue(
        'SELECT COUNT(*) FROM sessions WHERE token_hash = :raw',
        ['raw' => $sessionToken]
    ) === 0);

    $database->execute('UPDATE sessions SET last_seen_at = :seen WHERE id = :id', [
        'seen' => gmdate('Y-m-d H:i:s', time() - 7201),
        'id' => (int) $row['id'],
    ]);

    $assert('sessão expirada por inatividade é recusada', $client->get('/api/status')->status() === 401);
    $assert('sessão expirada é removida do banco', (int) $database->fetchValue(
        'SELECT COUNT(*) FROM sessions WHERE id = :id',
        ['id' => (int) $row['id']]
    ) === 0);
}

echo "\nCSRF\n";

$client->get('/login');
$guestToken = (string) $client->cookie('tinypanel_csrf');

$noToken = $client->post('/login', ['email' => 'admin@exemplo.test', 'password' => 'senha-super-segura-1']);
$assert('POST sem token CSRF é recusado', $noToken->status() === 419, 'status ' . $noToken->status());

$wrongToken = $client->post('/login', [
    '_token' => str_repeat('a', 64),
    'email' => 'admin@exemplo.test',
    'password' => 'senha-super-segura-1',
]);
$assert('POST com token CSRF errado é recusado', $wrongToken->status() === 419, 'status ' . $wrongToken->status());

$client->post('/login', [
    '_token' => $guestToken,
    'email' => 'admin@exemplo.test',
    'password' => 'senha-super-segura-1',
]);

$dashboard = $client->get('/');
preg_match('/name="_token" value="([a-f0-9]+)"/', $dashboard->body(), $matches);
$sessionCsrf = $matches[1] ?? '';
$assert('token CSRF da sessão presente no formulário', $sessionCsrf !== '');

$badLogout = $client->post('/logout', ['_token' => str_repeat('b', 64)]);
$assert('logout com token CSRF inválido é recusado', $badLogout->status() === 419, 'status ' . $badLogout->status());

echo "\nRBAC\n";

$application->auth()->createUser('operador@exemplo.test', 'Operador', 'senha-super-segura-3', GateService::ROLE_OPERATOR);

$operatorClient = new TestClient($application);
$operatorClient->get('/login');
$operatorLogin = $operatorClient->post('/login', [
    '_token' => (string) $operatorClient->cookie('tinypanel_csrf'),
    'email' => 'operador@exemplo.test',
    'password' => 'senha-super-segura-3',
], ['x-forwarded-for' => '198.51.100.20']);

$assert('login do operator funciona', $operatorLogin->status() === 302, 'status ' . $operatorLogin->status());

$operatorStatus = $operatorClient->get('/api/status');
$assert('operator acessa rota com telemetry.view', $operatorStatus->status() === 200, 'status ' . $operatorStatus->status());

$gate = $application->gate();
$assert('operator não tem exposure.manage', !$gate->allows(GateService::ROLE_OPERATOR, GateService::PERMISSION_EXPOSURE_MANAGE));
$assert('operator tem maintenance.run', $gate->allows(GateService::ROLE_OPERATOR, GateService::PERMISSION_MAINTENANCE_RUN));
$assert('admin tem todas as permissões', $gate->allows(GateService::ROLE_ADMIN, GateService::PERMISSION_EXPOSURE_MANAGE));

$operatorForbidden = $operatorClient->get('/admin/users', ['x-forwarded-for' => '198.51.100.20']);
$assert('operator recebe 403 em rota de admin', $operatorForbidden->status() === 403, 'status ' . $operatorForbidden->status());

$adminUsers = $client->get('/admin/users');
$assert('admin acessa rota de admin', $adminUsers->status() === 200, 'status ' . $adminUsers->status());
$assert(
    'rota de admin não expõe hash de senha',
    !str_contains($adminUsers->body(), '$2y$') && !str_contains($adminUsers->body(), 'password_hash')
);

$anonymous = new TestClient($application);
$assert('rota protegida sem sessão devolve 401 em /api', $anonymous->get('/api/status')->status() === 401);
$assert('rota protegida sem sessão redireciona no painel', $anonymous->get('/')->status() === 302);
$assert('painel redireciona para o login', (string) $anonymous->get('/')->header('location') === '/login?next=%2F');

echo "\nReautenticação\n";

$reauthClient = new TestClient($application);
$reauthClient->get('/login');
$reauthClient->post('/login', [
    '_token' => (string) $reauthClient->cookie('tinypanel_csrf'),
    'email' => 'admin@exemplo.test',
    'password' => 'senha-super-segura-1',
]);

$reauthPage = $reauthClient->get('/');
preg_match('/name="_token" value="([a-f0-9]+)"/', $reauthPage->body(), $matches);
$sessionCsrf = $matches[1] ?? '';

$wrongReauth = $reauthClient->post('/reauth', ['_token' => $sessionCsrf, 'password' => 'senha-errada']);
$assert('reautenticação com senha errada é recusada', $wrongReauth->status() === 401, 'status ' . $wrongReauth->status());

$rightReauth = $reauthClient->post('/reauth', ['_token' => $sessionCsrf, 'password' => 'senha-super-segura-1']);
$assert('reautenticação com senha correta é aceita', $rightReauth->status() === 200, 'status ' . $rightReauth->status());

$status = json_decode((string) $reauthClient->get('/api/status')->body(), true);
$assert('sessão marcada como reautenticada', ($status['reauthenticated'] ?? false) === true);

echo "\nAuditoria\n";

$entries = $database->fetchAll('SELECT * FROM audit_logs ORDER BY id');
$actions = array_map(static fn (array $entry): string => (string) $entry['action'], $entries);

$assert('login registrado na auditoria', in_array('auth.login', $actions, true));
$assert('login falho registrado na auditoria', in_array('auth.login.failed', $actions, true));
$assert('setup do admin registrado', in_array('setup.admin.created', $actions, true));
$assert('acesso negado registrado', in_array('access.denied', $actions, true));
$assert('CSRF rejeitado registrado', in_array('csrf.rejected', $actions, true));

$loginEntry = null;

foreach ($entries as $entry) {
    if ((string) $entry['action'] === 'auth.login') {
        $loginEntry = $entry;

        break;
    }
}

$assert('auditoria registra usuário', ($loginEntry['user_id'] ?? null) !== null);
$assert('auditoria registra alvo', ($loginEntry['target'] ?? null) !== null);
$assert('auditoria registra IP', ($loginEntry['ip_address'] ?? null) !== null);
$assert(
    'auditoria não guarda senha em claro',
    !str_contains(strtolower(json_encode($entries) ?: ''), 'senha-super-segura')
);

echo "\nLogout\n";

$client->get('/');
$dashboard = $client->get('/');
preg_match('/name="_token" value="([a-f0-9]+)"/', $dashboard->body(), $matches);
$sessionCsrf = $matches[1] ?? '';

$logout = $client->post('/logout', ['_token' => $sessionCsrf]);
$assert('logout devolve 302', $logout->status() === 302, 'status ' . $logout->status());
$assert('cookie de sessão é removido', $client->cookie(SessionManager::COOKIE_NAME) === null);
$assert('rota protegida volta a exigir sessão', $client->get('/api/status')->status() === 401);

echo "\nReinício do worker\n";

// Um worker reiniciado é um novo processo sobre o mesmo banco: a sessão não
// pode depender da memória do processo anterior.
$restartPath = sys_get_temp_dir() . '/tinypanel-restart-' . bin2hex(random_bytes(6)) . '.sqlite';

$restartApp = Application::createWithDatabase($panelDir, new Database($restartPath));
$restartApp->auth()->setupInitialAdmin('admin@exemplo.test', 'Administrador', 'senha-super-segura-1');

$restartClient = new TestClient($restartApp);
$restartClient->get('/login');
$restartClient->post('/login', [
    '_token' => (string) $restartClient->cookie('tinypanel_csrf'),
    'email' => 'admin@exemplo.test',
    'password' => 'senha-super-segura-1',
]);

$restartToken = (string) $restartClient->cookie(SessionManager::COOKIE_NAME);
$assert('sessão criada antes do reinício', $restartToken !== '');

$restartedApp = Application::createWithDatabase($panelDir, new Database($restartPath));
$restartedClient = new TestClient($restartedApp);
$restartedClient->setCookie(SessionManager::COOKIE_NAME, $restartToken);

$afterRestart = $restartedClient->get('/api/status');
$assert('sessão sobrevive ao reinício do worker', $afterRestart->status() === 200, 'status ' . $afterRestart->status());

$payload = json_decode($afterRestart->body(), true);
$assert('sessão restaurada identifica o usuário', ($payload['user'] ?? null) === 'admin@exemplo.test');

printf("\n%d verificações, %d falhas\n", $checks, count($failures));

if ($failures !== []) {
    printf("Falhas: %s\n", implode(', ', $failures));

    exit(1);
}

echo "Fase 2 aprovada.\n";

exit(0);

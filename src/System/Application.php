<?php

declare(strict_types=1);

namespace Panel\System;

use Panel\Audit\AuditLogger;
use Panel\Auth\AuthService;
use Panel\Auth\User;
use Panel\Database\Database;
use Panel\Http\Request;
use Panel\Http\Response;
use Panel\Http\Router;
use Panel\Http\View;
use Panel\Http\Pages;
use Panel\Security\Csrf;
use Panel\Security\GateService;
use Panel\Security\Reauth;
use Panel\Security\SessionManager;

/**
 * Núcleo da aplicação.
 *
 * Uma instância é criada por processo. No modo Worker do FrankenPHP ela
 * permanece viva entre requisições, portanto todo estado dependente da
 * requisição precisa ser descartado em terminate().
 */
final class Application
{
    /** Definido uma única vez, na inicialização do worker. */
    private static bool $workerMode = false;

    private Router $router;

    private Config $config;

    private string $version;

    private float $startedAt;

    private Database $database;

    private SessionManager $sessions;

    private GateService $gate;

    private Reauth $reauth;

    private AuthService $auth;

    private AuditLogger $audit;

    /* Estado da requisição — descartado em terminate(). */
    private ?User $user = null;

    /** @var array<string, mixed>|null */
    private ?array $session = null;

    private function __construct(
        Config $config,
        Router $router,
        string $version,
        Database $database,
        SessionManager $sessions,
        GateService $gate,
        Reauth $reauth,
        AuthService $auth,
        AuditLogger $audit,
    ) {
        $this->config = $config;
        $this->router = $router;
        $this->version = $version;
        $this->database = $database;
        $this->sessions = $sessions;
        $this->gate = $gate;
        $this->reauth = $reauth;
        $this->auth = $auth;
        $this->audit = $audit;
        $this->startedAt = microtime(true);
    }

    public static function create(string $panelDir): self
    {
        $config = Config::fromEnvironment($panelDir);

        $database = new Database($config->databasePath());
        $database->migrate();

        $sessions = new SessionManager($database);
        $gate = new GateService();
        $audit = new AuditLogger($database);
        $reauth = new Reauth($sessions);
        $auth = new AuthService($database, $sessions, $audit, $gate);

        $application = new self(
            $config,
            new Router(),
            self::readVersion($panelDir),
            $database,
            $sessions,
            $gate,
            $reauth,
            $auth,
            $audit,
        );

        $application->registerRoutes();

        return $application;
    }

    /**
     * Cria a aplicação sobre um banco já existente (usado pelos testes).
     */
    public static function createWithDatabase(string $panelDir, Database $database): self
    {
        $config = Config::fromEnvironment($panelDir);

        $database->migrate();

        $sessions = new SessionManager($database);
        $gate = new GateService();
        $audit = new AuditLogger($database);
        $reauth = new Reauth($sessions);
        $auth = new AuthService($database, $sessions, $audit, $gate);

        $application = new self(
            $config,
            new Router(),
            self::readVersion($panelDir),
            $database,
            $sessions,
            $gate,
            $reauth,
            $auth,
            $audit,
        );

        $application->registerRoutes();

        return $application;
    }

    /**
     * Marca o processo como Worker do FrankenPHP.
     *
     * Deve ser chamado uma única vez, antes do loop de requisições.
     */
    public static function useWorkerMode(): void
    {
        self::$workerMode = true;
    }

    public static function isWorkerMode(): bool
    {
        return self::$workerMode;
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function version(): string
    {
        return $this->version;
    }

    public function database(): Database
    {
        return $this->database;
    }

    public function auth(): AuthService
    {
        return $this->auth;
    }

    public function gate(): GateService
    {
        return $this->gate;
    }

    public function auditLogger(): AuditLogger
    {
        return $this->audit;
    }

    public function currentUser(): ?User
    {
        return $this->user;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function currentSession(): ?array
    {
        return $this->session;
    }

    public function handle(Request $request): Response
    {
        $this->user = null;
        $this->session = null;

        $token = $request->cookie(SessionManager::COOKIE_NAME);

        if ($token !== null && $token !== '') {
            $resolved = $this->auth->authenticate($token);

            if ($resolved !== null) {
                $this->user = $resolved['user'];
                $this->session = $resolved['session'];
                $this->sessions->touch($this->session);
            }
        }

        return $this->router->dispatch(
            $request,
            fn (array $route, Request $request): ?Response => $this->guard($route, $request)
        );
    }

    /**
     * Descarta o estado que pertence à requisição.
     *
     * Chamado ao final de cada requisição no modo Worker. FrankenPHP já
     * reinicializa superglobals (exceto $_ENV), corpo da requisição, cabeçalhos
     * de resposta e sessão; o que resta é descartado aqui.
     */
    public function terminate(): void
    {
        $this->user = null;
        $this->session = null;
    }

    /**
     * @param array{pattern: string, handler: callable, permission: ?string, requiresAuth: bool} $route
     */
    private function guard(array $route, Request $request): ?Response
    {
        if (!in_array($request->method, ['GET', 'HEAD'], true) && !$this->verifyCsrf($request)) {
            $this->audit->record(
                $this->user?->id,
                'csrf.rejected',
                $request->path,
                $request->clientIp(),
                ['method' => $request->method]
            );

            return Response::json(
                ['status' => 'error', 'message' => 'Token CSRF ausente ou inválido.'],
                419
            );
        }

        $permission = $route['permission'];
        $requiresAuth = $route['requiresAuth'];

        if ($permission === null && !$requiresAuth) {
            return null;
        }

        if ($this->user === null) {
            return $this->requestAuthentication($request);
        }

        if ($permission !== null && !$this->gate->allows($this->user->role, $permission)) {
            $this->audit->record(
                $this->user->id,
                'access.denied',
                $request->path,
                $request->clientIp(),
                ['permission' => $permission]
            );

            return Response::html(View::forbidden(), 403);
        }

        return null;
    }

    private function requestAuthentication(Request $request): Response
    {
        if (str_starts_with($request->path, '/api/')) {
            return Response::json(
                ['status' => 'error', 'message' => 'Autenticação necessária.'],
                401
            );
        }

        return Response::redirect('/login?next=' . rawurlencode($request->path));
    }

    private function verifyCsrf(Request $request): bool
    {
        $submitted = $request->post('_token') ?? $request->header('x-csrf-token');

        if ($this->session !== null) {
            return Csrf::verify((string) ($this->session['csrf_token'] ?? ''), $submitted);
        }

        return Csrf::verifyDoubleSubmit($request->cookie(Csrf::GUEST_COOKIE), $submitted);
    }

    private function registerRoutes(): void
    {
        $this->router->get('/health', function (): Response {
            return Response::json(['status' => 'ok']);
        });

        $this->router->get('/login', fn (Request $request): Response => $this->renderLogin($request));
        $this->router->post('/login', fn (Request $request): Response => $this->processLogin($request));

        $this->router->get('/setup', fn (Request $request): Response => $this->renderSetup($request));
        $this->router->post('/setup', fn (Request $request): Response => $this->processSetup($request));

        $this->router->get('/', fn (Request $request): Response => $this->renderDashboard(), requiresAuth: true);
        $this->router->post('/logout', fn (Request $request): Response => $this->processLogout($request), requiresAuth: true);
        $this->router->post('/reauth', fn (Request $request): Response => $this->processReauth($request), requiresAuth: true);

        $this->router->get('/apps', fn (): Response => $this->renderApps(), GateService::PERMISSION_APP_SAVE);
        $this->router->get('/domains', fn (): Response => $this->renderDomains(), GateService::PERMISSION_EXPOSURE_MANAGE);
        $this->router->get('/usuarios', fn (): Response => $this->renderUsers(), GateService::PERMISSION_USERS_MANAGE);
        $this->router->get('/sessoes', fn (): Response => $this->renderSessions(), GateService::PERMISSION_USERS_MANAGE);
        $this->router->get('/auditoria', fn (): Response => $this->renderAudit(), GateService::PERMISSION_DIAGNOSTICS_EXPORT);
        $this->router->get('/exposicao', fn (): Response => $this->renderExposure(), GateService::PERMISSION_EXPOSURE_MANAGE);

        $this->router->get(
            '/partials/status',
            fn (): Response => Response::html(Pages::statusCards($this->statusCards())),
            GateService::PERMISSION_TELEMETRY_VIEW
        );

        $this->router->get(
            '/api/status',
            fn (): Response => Response::json($this->statusPayload()),
            GateService::PERMISSION_TELEMETRY_VIEW
        );

        $this->router->get(
            '/api/users',
            fn (): Response => Response::json(['users' => $this->listUsersPayload()]),
            GateService::PERMISSION_USERS_MANAGE
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listUsersPayload(): array
    {
        $users = [];

        foreach ($this->auth->listUsers() as $user) {
            // O hash da senha nunca sai do banco.
            $users[] = [
                'id' => (int) $user['id'],
                'email' => (string) $user['email'],
                'name' => (string) $user['name'],
                'role' => (string) $user['role'],
                'created_at' => (string) $user['created_at'],
                'last_login_at' => isset($user['last_login_at']) ? (string) $user['last_login_at'] : null,
            ];
        }

        return $users;
    }

    private function renderLogin(Request $request): Response
    {
        if ($this->user !== null) {
            return Response::redirect('/');
        }

        $token = Csrf::generate();
        $next = (string) $request->queryParam('next', '');

        return Response::html(View::login(null, $token, $next))
            ->withAddedHeader('Set-Cookie', $this->guestCookieHeader($token));
    }

    private function processLogin(Request $request): Response
    {
        if ($this->user !== null) {
            return Response::redirect('/');
        }

        $email = (string) $request->post('email', '');
        $password = (string) $request->post('password', '');
        $next = (string) $request->post('next', '');

        $result = $this->auth->attemptLogin(
            $email,
            $password,
            $request->clientIp(),
            (string) $request->header('user-agent')
        );

        if ($result === null) {
            $token = Csrf::generate();

            return Response::html(View::login('E-mail ou senha inválidos.', $token, $next), 401)
                ->withAddedHeader('Set-Cookie', $this->guestCookieHeader($token));
        }

        $target = $next !== '' && str_starts_with($next, '/') ? $next : '/';

        return Response::redirect($target)
            ->withAddedHeader(
                'Set-Cookie',
                SessionManager::cookieHeader($result['token'], $request->isSecure())
            );
    }

    private function renderSetup(Request $request): Response
    {
        if ($this->auth->hasUsers() || !$request->isLoopback()) {
            return Response::html(View::sessionExpired(), 404);
        }

        $token = Csrf::generate();

        return Response::html(View::setup(null, $token))
            ->withAddedHeader('Set-Cookie', $this->guestCookieHeader($token));
    }

    private function processSetup(Request $request): Response
    {
        if ($this->auth->hasUsers() || !$request->isLoopback()) {
            return Response::html(View::sessionExpired(), 404);
        }

        $email = (string) $request->post('email', '');
        $name = (string) $request->post('name', '');
        $password = (string) $request->post('password', '');

        try {
            $this->auth->setupInitialAdmin($email, $name, $password);
        } catch (\Throwable $exception) {
            $token = Csrf::generate();

            return Response::html(View::setup($exception->getMessage(), $token), 422)
                ->withAddedHeader('Set-Cookie', $this->guestCookieHeader($token));
        }

        $this->audit->record(null, 'setup.admin.created', 'user:' . mb_strtolower(trim($email)), $request->clientIp());

        return Response::redirect('/login');
    }

    private function renderDashboard(): Response
    {
        $user = $this->user;

        if ($user === null) {
            return Response::redirect('/login');
        }

        $activity = [];

        foreach ($this->audit->recent(6) as $entry) {
            $activity[] = [
                'label' => (string) $entry['action'],
                'value' => (string) ($entry['target'] ?? ''),
                'time' => (string) $entry['created_at'],
            ];
        }

        return $this->render(
            'overview',
            'Visão geral',
            Pages::dashboard($user, $this->statusCards(), $this->statusDetails(), $activity)
        );
    }

    private function renderApps(): Response
    {
        $apps = $this->database->fetchAll('SELECT * FROM apps ORDER BY id');
        $rows = [];

        foreach ($apps as $app) {
            $rows[] = [
                View::escape((string) $app['name']),
                '<span class="tp-code">' . View::escape((string) ($app['domain'] ?? '—')) . '</span>',
                '<span class="tp-pill tp-pill-muted">' . View::escape((string) $app['status']) . '</span>',
                '<span class="tp-code text-[11px]">' . View::escape((string) $app['created_at']) . '</span>',
            ];
        }

        $content = Pages::pageHeader('Aplicações', 'Aplicações Docker Compose gerenciadas pelo painel.')
            . '<div class="tp-card mt-6"><div class="tp-card-body">'
            . Pages::toolbar('Buscar por nome, descrição ou ID…', ['Todos', 'Online', 'Offline'], 'Nova aplicação')
            . '</div></div>'
            . '<div class="tp-card mt-4"><div class="tp-card-body">'
            . ($rows === []
                ? Pages::emptyState(
                    'box',
                    'Nenhuma aplicação ainda',
                    'Publique sua primeira aplicação com um preset pronto: PHP com FrankenPHP, Node, Python ou um worker de fila.',
                    ['Preset PHP', 'Node API', 'Python ASGI', 'Worker de fila'],
                    'Use “Nova aplicação” para começar.'
                )
                : Pages::table(['Nome', 'Domínio', 'Status', 'Criado em'], $rows))
            . '</div></div>';

        return $this->render('apps', 'Aplicações', $content);
    }

    private function renderDomains(): Response
    {
        $domains = $this->database->fetchAll('SELECT * FROM panel_domains ORDER BY id');
        $panelDomains = [];
        $customDomains = [];

        foreach ($domains as $domain) {
            if ((string) $domain['purpose'] === 'panel') {
                $panelDomains[] = $domain;

                continue;
            }

            $customDomains[] = $domain;
        }

        $panelBlock = $panelDomains === []
            ? Pages::alert('O painel está no perfil por IP, sem TLS. Adicione um domínio para publicar em HTTPS.')
            : Pages::detailPanel([
                ['label' => 'Domínio', 'value' => (string) $panelDomains[0]['domain'], 'copyable' => true],
                ['label' => 'Status', 'value' => (string) $panelDomains[0]['status']],
                ['label' => 'Certificado', 'value' => (string) ($panelDomains[0]['cert_expires_at'] ?? '—')],
            ]);

        $customRows = [];

        foreach ($customDomains as $domain) {
            $customRows[] = [
                '<span class="tp-code">' . View::escape((string) $domain['domain']) . '</span>',
                '<span class="tp-pill tp-pill-muted">' . View::escape((string) $domain['status']) . '</span>',
                '<span class="tp-code text-[11px]">' . View::escape((string) $domain['created_at']) . '</span>',
            ];
        }

        $content = Pages::pageHeader('Domínios', 'Endereços publicados pelo painel e pelas aplicações.')
            . '<section class="tp-card mt-6">'
            . '<header class="tp-card-header"><div><h2 class="tp-card-title">Domínio do painel</h2>'
            . '<p class="tp-card-subtitle">Endereço pelo qual este painel é acessado.</p></div>'
            . '<button type="button" class="btn btn-sm bg-base-content text-base-100">Adicionar domínio</button></header>'
            . '<div class="tp-card-body">' . $panelBlock . '</div></section>'

            . '<section class="tp-card mt-4">'
            . '<header class="tp-card-header"><div><h2 class="tp-card-title">Subdomínios</h2>'
            . '<p class="tp-card-subtitle">Subdomínios reservados para as aplicações hospedadas.</p></div></header>'
            . '<div class="tp-card-body">'
            . Pages::emptyState(
                'globe',
                'Nenhum subdomínio reservado',
                'Reservamos um subdomínio para cada aplicação publicada, de forma isolada das demais.'
            )
            . '</div></section>'

            . '<section class="tp-card mt-4">'
            . '<header class="tp-card-header"><div><h2 class="tp-card-title">Domínios personalizados</h2>'
            . '<p class="tp-card-subtitle">Use seu próprio domínio apontando para a VPS.</p></div>'
            . '<button type="button" class="btn btn-sm bg-base-content text-base-100">Adicionar domínio</button></header>'
            . '<div class="tp-card-body">'
            . Pages::toolbar('Buscar domínio…')
            . '<div class="mt-4">'
            . ($customRows === []
                ? Pages::emptyState(
                    'globe',
                    'Nenhum domínio personalizado',
                    'Adicione um domínio próprio para servir seus sites em uma URL exclusiva.',
                    []
                )
                : Pages::table(['Domínio', 'Status', 'Criado em'], $customRows))
            . '</div></div></section>';

        return $this->render('domains', 'Domínios', $content);
    }

    private function renderUsers(): Response
    {
        $rows = [];

        foreach ($this->auth->listUsers() as $user) {
            $rows[] = [
                '<span class="tp-code">' . (int) $user['id'] . '</span>',
                View::escape((string) $user['name']),
                '<span class="tp-code">' . View::escape((string) $user['email']) . '</span>',
                '<span class="tp-pill ' . ((string) $user['role'] === 'admin' ? 'tp-pill-info' : 'tp-pill-muted') . '">'
                    . View::escape((string) $user['role']) . '</span>',
                '<span class="tp-code text-[11px]">' . View::escape((string) ($user['last_login_at'] ?? 'nunca')) . '</span>',
            ];
        }

        $content = Pages::pageHeader('Usuários', 'Contas com acesso ao painel.')
            . '<div class="tp-card mt-6"><div class="tp-card-body">'
            . Pages::toolbar('Buscar por nome ou e-mail…', ['Todos', 'admin', 'operator'], 'Novo usuário')
            . '</div></div>'
            . '<div class="tp-card mt-4"><div class="tp-card-body">'
            . Pages::table(['ID', 'Nome', 'E-mail', 'Papel', 'Último acesso'], $rows)
            . '</div></div>';

        return $this->render('users', 'Usuários', $content);
    }

    private function renderSessions(): Response
    {
        $rows = [];

        foreach ($this->sessions->listForUser((int) ($this->user?->id ?? 0)) as $session) {
            $rows[] = [
                '<span class="tp-code">' . View::escape((string) ($session['user_agent'] ?? '—')) . '</span>',
                '<span class="tp-code">' . View::escape((string) ($session['ip_address'] ?? '—')) . '</span>',
                '<span class="tp-code text-[11px]">' . View::escape((string) $session['created_at']) . '</span>',
                '<span class="tp-code text-[11px]">' . View::escape((string) $session['last_seen_at']) . '</span>',
                '<span class="tp-pill tp-pill-muted">expira ' . View::escape((string) $session['expires_at']) . '</span>',
            ];
        }

        $content = Pages::pageHeader('Sessões', 'Dispositivos conectados à sua conta.')
            . '<div class="tp-card mt-6"><div class="tp-card-body">'
            . ($rows === []
                ? Pages::emptyState('monitor', 'Nenhuma sessão ativa', 'Entre com outro dispositivo para ver a lista aqui.')
                : Pages::table(['Dispositivo', 'IP', 'Criada', 'Última atividade', 'Expiração'], $rows))
            . '</div></div>';

        return $this->render('sessions', 'Sessões', $content);
    }

    private function renderAudit(): Response
    {
        $rows = [];

        foreach ($this->audit->recent(100) as $entry) {
            $rows[] = [
                '<span class="tp-code text-[11px]">' . View::escape((string) $entry['created_at']) . '</span>',
                '<span class="tp-code">' . View::escape((string) $entry['action']) . '</span>',
                '<span class="tp-code">' . View::escape((string) ($entry['target'] ?? '—')) . '</span>',
                View::escape((string) ($entry['user_email'] ?? 'anônimo')),
                '<span class="tp-code text-[11px]">' . View::escape((string) ($entry['ip_address'] ?? '—')) . '</span>',
            ];
        }

        $content = Pages::pageHeader('Auditoria', 'Registro de todas as ações relevantes.')
            . '<div class="tp-card mt-6"><div class="tp-card-body">'
            . Pages::toolbar('Buscar por ação, alvo ou usuário…')
            . '<div class="mt-4">'
            . ($rows === []
                ? Pages::emptyState('list', 'Nenhum evento registrado', 'As ações do painel aparecem aqui com usuário, alvo e IP.')
                : Pages::table(['Quando', 'Ação', 'Alvo', 'Usuário', 'IP'], $rows))
            . '</div></div></div>';

        return $this->render('audit', 'Auditoria', $content);
    }

    private function renderExposure(): Response
    {
        $details = [
            ['label' => 'Perfil', 'value' => 'IP (sem TLS)'],
            ['label' => 'Porta', 'value' => (string) $this->config->port],
            ['label' => 'Diretório do painel', 'value' => $this->config->panelDir, 'copyable' => true],
            ['label' => 'Configuração', 'value' => $this->config->configDir, 'copyable' => true],
        ];

        $content = Pages::pageHeader('Exposição', 'Como o painel é publicado na rede.')
            . '<div class="mt-6">' . Pages::alert(
                'O acesso por IP trafega em texto claro. Restrinja a origem ao seu IP ou cadastre um domínio para ativar o TLS.',
                'danger'
            ) . '</div>'
            . '<section class="tp-card mt-4"><header class="tp-card-header"><div>'
            . '<h2 class="tp-card-title">Perfil atual</h2>'
            . '<p class="tp-card-subtitle">Configuração em vigor no Caddy gerenciado.</p></div></header>'
            . '<div class="tp-card-body">' . Pages::detailPanel($details) . '</div></section>'
            . '<section class="tp-card mt-4"><header class="tp-card-header"><div>'
            . '<h2 class="tp-card-title">Domínio do painel</h2>'
            . '<p class="tp-card-subtitle">Publicação em HTTPS com verificação de DNS.</p></div>'
            . '<button type="button" class="btn btn-sm bg-base-content text-base-100">Adicionar domínio</button></header>'
            . '<div class="tp-card-body">'
            . Pages::emptyState(
                'globe',
                'Nenhum domínio configurado',
                'Aponte um registro A do domínio para o IP da VPS e cadastre-o aqui para receber um certificado TLS válido.'
            )
            . '</div></section>';

        return $this->render('exposure', 'Exposição', $content);
    }

    /**
     * @return list<array{label: string, value: string, hint?: string, progress?: int}>
     */
    private function statusCards(): array
    {
        $activeSessions = (int) $this->database->fetchValue(
            'SELECT COUNT(*) FROM sessions WHERE expires_at > :now',
            ['now' => gmdate('Y-m-d H:i:s')]
        );

        $events = (int) $this->database->fetchValue('SELECT COUNT(*) FROM audit_logs');

        return [
            ['label' => 'Sessões ativas', 'value' => (string) $activeSessions, 'hint' => 'agora'],
            ['label' => 'Contas', 'value' => (string) $this->auth->countUsers(), 'hint' => 'com acesso ao painel'],
            ['label' => 'Eventos de auditoria', 'value' => (string) $events, 'hint' => 'registrados'],
        ];
    }

    /**
     * @return list<array{label: string, value: string, copyable?: bool}>
     */
    private function statusDetails(): array
    {
        return [
            ['label' => 'Versão', 'value' => $this->version],
            ['label' => 'Runtime', 'value' => self::isWorkerMode() ? 'FrankenPHP Worker' : 'FrankenPHP clássico'],
            ['label' => 'PHP', 'value' => PHP_VERSION],
            ['label' => 'Banco', 'value' => 'SQLite (WAL)'],
            ['label' => 'Host', 'value' => (string) gethostname(), 'copyable' => true],
            ['label' => 'Sessão', 'value' => (string) ($this->user?->email ?? '—')],
        ];
    }

    /**
     * @param array{user?: User|null, groups?: list<array<string, mixed>>, breadcrumb?: list<array{label: string, href?: string}>, activeId?: ?string, csrf?: string, version?: string, runtime?: string, host?: string, hostSpec?: string} $context
     */
    private function render(string $navId, string $title, string $content): Response
    {
        $navigation = new Navigation($this->gate, $this->user?->role);
        $item = $navigation->find($navId);

        $breadcrumb = [['label' => 'Painel']];

        if ($item !== null) {
            $breadcrumb[] = ['label' => (string) $item['label']];
        }

        return Response::html(View::layout($title, $content, [
            'user' => $this->user,
            'groups' => $navigation->groups(),
            'breadcrumb' => $breadcrumb,
            'activeId' => $navId,
            'csrf' => (string) ($this->session['csrf_token'] ?? ''),
            'version' => $this->version,
            'runtime' => self::isWorkerMode() ? 'worker' : 'clássico',
            'host' => (string) gethostname(),
            'hostSpec' => ' • porta ' . $this->config->port,
        ]));
    }

    private function processLogout(Request $request): Response
    {
        $token = (string) $request->cookie(SessionManager::COOKIE_NAME, '');

        $this->auth->logout($token, $request->clientIp(), $this->user?->id);

        return Response::redirect('/login')
            ->withAddedHeader(
                'Set-Cookie',
                SessionManager::clearCookieHeader($request->isSecure())
            );
    }

    private function processReauth(Request $request): Response
    {
        $password = (string) $request->post('password', '');

        if ($this->user === null || $this->session === null) {
            return Response::json(['status' => 'error', 'message' => 'Sessão expirada.'], 401);
        }

        $user = $this->auth->findById($this->user->id);

        if ($user === null) {
            return Response::json(['status' => 'error', 'message' => 'Sessão expirada.'], 401);
        }

        $valid = $this->auth->reauthenticate(
            $user,
            $this->session,
            $password,
            $request->clientIp()
        );

        if (!$valid) {
            return Response::json(['status' => 'error', 'message' => 'Senha inválida.'], 401);
        }

        return Response::json(['status' => 'ok']);
    }

    /**
     * @return array<string, mixed>
     */
    private function statusPayload(): array
    {
        return [
            'status' => 'ok',
            'panel' => 'tinypanel',
            'version' => $this->version,
            'php' => PHP_VERSION,
            'runtime' => self::isWorkerMode() ? 'frankenphp-worker' : 'frankenphp-classic',
            'uptime_seconds' => (int) (microtime(true) - $this->startedAt),
            'user' => $this->user?->email,
            'role' => $this->user?->role,
            'reauthenticated' => $this->session !== null && $this->reauth->isValid($this->session),
        ];
    }

    private function guestCookieHeader(string $token): string
    {
        return implode('; ', [
            Csrf::GUEST_COOKIE . '=' . $token,
            'Path=/',
            'HttpOnly',
            'SameSite=Lax',
            'Max-Age=3600',
        ]);
    }

    private static function readVersion(string $panelDir): string
    {
        $file = rtrim($panelDir, '/') . '/VERSION';

        if (!is_file($file)) {
            return 'dev';
        }

        $version = trim((string) file_get_contents($file));

        return $version === '' ? 'dev' : $version;
    }
}

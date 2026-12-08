<?php

declare(strict_types=1);

namespace Panel\System;

use Panel\Audit\AuditLogger;
use Panel\Auth\AuthService;
use Panel\Auth\User;
use Panel\Database\Database;
use Panel\Deploy\DeployException;
use Panel\Deploy\DeployService;
use Panel\Deploy\Preset;
use Panel\Deploy\Wrapper;
use Panel\Deploy\WrapperRunner;
use Panel\Http\Request;
use Panel\Http\Response;
use Panel\Http\Router;
use Panel\Http\View;
use Panel\Http\Pages;
use Panel\Proxy\CertificateReader;
use Panel\Proxy\DnsResolver;
use Panel\Proxy\DomainName;
use Panel\Proxy\ManagedCaddyfile;
use Panel\Proxy\ProxyException;
use Panel\Proxy\ProxyRunner;
use Panel\Proxy\ProxyService;
use Panel\Proxy\ProxySite;
use Panel\Proxy\ProxyWrapper;
use Panel\Proxy\PublicIpResolver;
use Panel\Proxy\RenewalState;
use Panel\Proxy\RenewalStore;
use Panel\Security\Csrf;
use Panel\Security\GateService;
use Panel\Security\Reauth;
use Panel\Security\SessionManager;
use Panel\Support\Sanitizer;
use Panel\Telemetry\MetricStore;
use Panel\Security\EnvCipher;
use Panel\Security\EnvStore;
use Panel\Telemetry\MetricsStream;
use Panel\Telemetry\ProcMetricsSource;
use Panel\Telemetry\ServiceStatus;
use Panel\Telemetry\SystemMetrics;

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

    private SystemMetrics $metrics;

    private MetricStore $metricStore;

    private ServiceStatus $services;

    private MetricsStream $stream;

    /** Wrapper usado no deploy; substituído nos testes. */
    private ?WrapperRunner $deployWrapper = null;

    /** Operações de proxy no host; substituídas nos testes. */
    private ?ProxyRunner $proxyRunner = null;

    /** Serviço de proxy pronto; substituído nos testes. */
    private ?ProxyService $proxyService = null;

    /* Estado da requisição — descartado em terminate(). */
    private ?User $user = null;

    /** @var array<string, mixed>|null */
    private ?array $session = null;

    /** Vaga de assinante SSE reservada nesta requisição, se houver. */
    private ?int $streamUserId = null;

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
        SystemMetrics $metrics,
        MetricStore $metricStore,
        ServiceStatus $services,
        MetricsStream $stream,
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
        $this->metrics = $metrics;
        $this->metricStore = $metricStore;
        $this->services = $services;
        $this->stream = $stream;
        $this->startedAt = microtime(true);
    }

    public static function create(
        string $panelDir,
        ?WrapperRunner $wrapper = null,
        ?ProxyRunner $proxyRunner = null,
        ?ProxyService $proxyService = null,
    ): self {
        $config = Config::fromEnvironment($panelDir);

        self::registerInternalPaths($config);

        $database = new Database($config->databasePath());
        $database->migrate();

        $sessions = new SessionManager($database);
        $gate = new GateService();
        $audit = new AuditLogger($database);
        $reauth = new Reauth($sessions);
        $auth = new AuthService($database, $sessions, $audit, $gate);
        $metricStore = new MetricStore($database);
        $metrics = new SystemMetrics(
            new ProcMetricsSource(),
            $metricStore,
            is_dir($config->dataDir) ? $config->dataDir : $config->panelDir
        );
        $services = new ServiceStatus($config->configDir, [], self::$workerMode);
        // O contador de assinantes vive no disco: o estado estático do PHP é
        // por thread no modo Worker e não serviria para limitar o stream.
        $stream = new MetricsStream(
            MetricsStream::MAX_DURATION_SECONDS,
            MetricsStream::INTERVAL_SECONDS,
            MetricsStream::HEARTBEAT_SECONDS,
            $config->dataDir . '/streams',
        );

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
            $metrics,
            $metricStore,
            $services,
            $stream,
        );

        $application->deployWrapper = $wrapper;
        $application->proxyRunner = $proxyRunner;
        $application->proxyService = $proxyService;

        $application->registerRoutes();

        return $application;
    }

    /**
     * Cria a aplicação sobre um banco já existente (usado pelos testes).
     */
    public static function createWithDatabase(
        string $panelDir,
        Database $database,
        ?WrapperRunner $wrapper = null,
        ?ProxyRunner $proxyRunner = null,
        ?ProxyService $proxyService = null,
    ): self {
        $config = Config::fromEnvironment($panelDir);

        self::registerInternalPaths($config);

        $database->migrate();

        $sessions = new SessionManager($database);
        $gate = new GateService();
        $audit = new AuditLogger($database);
        $reauth = new Reauth($sessions);
        $auth = new AuthService($database, $sessions, $audit, $gate);
        $metricStore = new MetricStore($database);
        $metrics = new SystemMetrics(
            new ProcMetricsSource(),
            $metricStore,
            is_dir($config->dataDir) ? $config->dataDir : $config->panelDir
        );
        $services = new ServiceStatus($config->configDir, [], self::$workerMode);
        // O contador de assinantes vive no disco: o estado estático do PHP é
        // por thread no modo Worker e não serviria para limitar o stream.
        $stream = new MetricsStream(
            MetricsStream::MAX_DURATION_SECONDS,
            MetricsStream::INTERVAL_SECONDS,
            MetricsStream::HEARTBEAT_SECONDS,
            $config->dataDir . '/streams',
        );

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
            $metrics,
            $metricStore,
            $services,
            $stream,
        );

        $application->deployWrapper = $wrapper;
        $application->proxyRunner = $proxyRunner;
        $application->proxyService = $proxyService;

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

    /**
     * Registra os caminhos internos da instalação.
     *
     * O sanitizador usa esta lista para não exibir caminho de instalação em
     * nenhuma tela — mesmo quando a instalação está fora das raízes de
     * sistema que ele conhece por conta própria.
     */
    private static function registerInternalPaths(Config $config): void
    {
        Sanitizer::registerPath($config->panelDir);
        Sanitizer::registerPath($config->configDir);
        Sanitizer::registerPath($config->dataDir);
        Sanitizer::registerPath($config->publicDir);
        Sanitizer::registerPath($config->appsDir());
        Sanitizer::registerPath($config->envKeyPath());
        Sanitizer::registerPath($config->envStorePath());
        Sanitizer::registerPath($config->databasePath());
        Sanitizer::registerPath($config->proxyCaddyfilePath());
        Sanitizer::registerPath($config->proxyStorageRoot());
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

    public function metrics(): SystemMetrics
    {
        return $this->metrics;
    }

    public function metricStore(): MetricStore
    {
        return $this->metricStore;
    }

    public function serviceStatus(): ServiceStatus
    {
        return $this->services;
    }

    public function metricsStream(): MetricsStream
    {
        return $this->stream;
    }

    /**
     * Armazenamento cifrado das variáveis de ambiente.
     *
     * A chave é criada sob demanda, fora do webroot e com permissão 0600.
     */
    public function envStore(): EnvStore
    {
        return new EnvStore(
            EnvCipher::ensureKeyFile($this->config->envKeyPath(), $this->config->publicDir),
            $this->config->envStorePath(),
        );
    }

    /**
     * Serviço de deploy.
     *
     * O serviço é criado por requisição: ele carrega o store cifrado, o
     * wrapper privilegiado e o diretório de aplicações.
     */
    public function deployService(): DeployService
    {
        return new DeployService(
            $this->database,
            $this->envStore(),
            $this->deployWrapper ?? new Wrapper(),
            $this->config->appsDir(),
        );
    }

    /**
     * Serviço de proxy.
     *
     * O proxy gerenciado tem o próprio Caddyfile, fora do webroot, e o
     * próprio armazenamento de certificados. Nenhum arquivo de host é lido
     * ou reescrito: as duas operações que dependem de privilégio — ler o
     * estado das portas e recarregar o proxy — passam pelo wrapper.
     */
    public function proxyService(): ProxyService
    {
        if ($this->proxyService !== null) {
            return $this->proxyService;
        }

        $caddyfile = new ManagedCaddyfile(
            $this->config->proxyCaddyfilePath(),
            $this->config->proxyStorageRoot(),
            $this->config->proxyAdminAddress(),
            $this->config->acmeEmail(),
        );

        return new ProxyService(
            $this->database,
            $caddyfile,
            $this->proxyRunner ?? new ProxyWrapper(),
            new CertificateReader($caddyfile),
            new DnsResolver(),
            new PublicIpResolver(),
            $this->config->port,
            new RenewalStore($this->config->proxyStorageRoot()),
        );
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

        // Se a resposta progressiva não chegou a ser enviada, a vaga do
        // assinante ficaria reservada para sempre.
        if ($this->streamUserId !== null) {
            $this->stream->release($this->streamUserId);
            $this->streamUserId = null;
        }
    }

    /**
     * @param array{pattern: string, handler: callable, permission: ?string, requiresAuth: bool, requiresReauth: bool} $route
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

        // A reautenticação é exigida nas operações que emitem certificado ou
        // mudam o perfil de exposição do painel: a senha é reconfirmada e a
        // marca vale por 15 minutos.
        if ($route['requiresReauth'] && ($this->session === null || !$this->reauth->isValid($this->session))) {
            $this->audit->record(
                $this->user->id,
                'reauth.required',
                $request->path,
                $request->clientIp()
            );

            return Response::json([
                'status' => 'error',
                'reauth_required' => true,
                'message' => 'Confirme a senha para publicar o domínio.',
            ], 403);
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
        $this->router->get('/apps/nova', fn (): Response => $this->renderDeployWizard(), GateService::PERMISSION_APP_SAVE);
        $this->router->get('/domains', fn (): Response => $this->renderDomains(), GateService::PERMISSION_EXPOSURE_MANAGE);
        $this->router->get('/usuarios', fn (): Response => $this->renderUsers(), GateService::PERMISSION_USERS_MANAGE);
        $this->router->get('/sessoes', fn (): Response => $this->renderSessions(), GateService::PERMISSION_USERS_MANAGE);
        $this->router->get('/auditoria', fn (): Response => $this->renderAudit(), GateService::PERMISSION_DIAGNOSTICS_EXPORT);
        $this->router->get('/exposicao', fn (): Response => $this->renderExposure(), GateService::PERMISSION_EXPOSURE_MANAGE);

        // Drill-down do recurso host.
        $this->router->get('/host', fn (): Response => $this->renderHostOverview(), GateService::PERMISSION_TELEMETRY_VIEW);
        $this->router->get('/host/metricas', fn (): Response => $this->renderHostMetrics(), GateService::PERMISSION_TELEMETRY_VIEW);
        $this->router->get('/host/servicos', fn (): Response => $this->renderHostServices(), GateService::PERMISSION_TELEMETRY_VIEW);
        $this->router->get('/host/variaveis', fn (): Response => $this->renderHostVariables(), GateService::PERMISSION_SETTINGS_MANAGE);

        // Variáveis de ambiente cifradas: leitura mascarada por padrão e
        // revelação apenas sob pedido explícito.
        $this->router->post('/api/variables/reveal', fn (Request $request): Response => $this->revealVariable($request), GateService::PERMISSION_SETTINGS_MANAGE);
        $this->router->post('/api/variables/reveal-all', fn (Request $request): Response => $this->revealAllVariables($request), GateService::PERMISSION_SETTINGS_MANAGE);
        $this->router->post('/api/variables/save', fn (Request $request): Response => $this->saveVariable($request), GateService::PERMISSION_SETTINGS_MANAGE);
        $this->router->post('/api/variables/delete', fn (Request $request): Response => $this->deleteVariable($request), GateService::PERMISSION_SETTINGS_MANAGE);
        $this->router->post('/api/variables/clear', fn (Request $request): Response => $this->clearVariables($request), GateService::PERMISSION_SETTINGS_MANAGE);
        $this->router->post('/api/variables/paste', fn (Request $request): Response => $this->pasteVariables($request), GateService::PERMISSION_SETTINGS_MANAGE);

        // Wizard de deploy: o plano é recalculado no servidor a cada passo, e
        // a publicação injeta as variáveis no ambiente do processo do Compose
        // sem gravá-las em disco.
        $this->router->post('/api/deploy/plan', fn (Request $request): Response => $this->planDeploy($request), GateService::PERMISSION_APP_SAVE);
        $this->router->post('/api/deploy/apply', fn (Request $request): Response => $this->applyDeploy($request), GateService::PERMISSION_APP_SAVE);

        // Proxy gerenciado: publicação de domínios. O plano é recalculado no
        // servidor a cada passo, e a publicação só acontece quando as
        // portas 80 e 443 não estão com outro serviço.
        //
        // Publicar e remover exigem reautenticação por senha: é o que protege
        // a emissão do certificado (RF-16 e RNF-08).
        $this->router->post('/api/proxy/plan', fn (Request $request): Response => $this->planProxy($request), GateService::PERMISSION_EXPOSURE_MANAGE);
        $this->router->post('/api/proxy/publish', fn (Request $request): Response => $this->publishProxy($request), GateService::PERMISSION_EXPOSURE_MANAGE, true, true);
        $this->router->post('/api/proxy/remove', fn (Request $request): Response => $this->removeProxy($request), GateService::PERMISSION_EXPOSURE_MANAGE, true, true);
        $this->router->post('/api/proxy/renew', fn (Request $request): Response => $this->renewProxy($request), GateService::PERMISSION_EXPOSURE_MANAGE, true, true);
        $this->router->get('/api/proxy/status', fn (): Response => Response::json($this->proxyStatusPayload()), GateService::PERMISSION_EXPOSURE_MANAGE);
        $this->router->get('/api/proxy/renewal', fn (Request $request): Response => $this->renewalStatus($request), GateService::PERMISSION_EXPOSURE_MANAGE);

        $this->router->get(
            '/api/metrics',
            fn (): Response => Response::json($this->telemetryPayload()),
            GateService::PERMISSION_TELEMETRY_VIEW
        );

        $this->router->get(
            '/api/metrics/stream',
            fn (): Response => $this->streamMetrics(),
            GateService::PERMISSION_TELEMETRY_VIEW
        );

        $this->router->get(
            '/api/diagnostics',
            fn (): Response => Response::json($this->diagnosticsPayload()),
            GateService::PERMISSION_DIAGNOSTICS_EXPORT
        );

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

            return Response::html(View::setup(Sanitizer::display($exception->getMessage()), $token), 422)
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
            . Pages::toolbar(
                'Buscar por nome, descrição ou ID…',
                ['Todos', 'Online', 'Offline'],
                'Nova aplicação',
                '/apps/nova'
            )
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
        $proxy = $this->proxyService();

        // Uma renovação pode ter terminado desde a última visita: é aqui que
        // a conclusão é conferida e registrada na auditoria.
        $this->auditRenewals($proxy->reconcileRenewals());

        $status = $proxy->status();
        $publicIp = $proxy->publicIp();

        // O domínio do painel é o site publicado com destino "painel": é ele
        // que dá o perfil por domínio. Sem ele, o painel vive no perfil por
        // IP, em texto claro.
        $panelSite = null;

        foreach ($status['sites'] ?? [] as $site) {
            if ((string) ($site['target'] ?? '') === ProxySite::TARGET_PANEL) {
                $panelSite = $site;

                break;
            }
        }

        $panelDomain = $panelSite === null ? null : (string) $panelSite['domain'];
        $panelCertificate = $panelSite === null ? null : ($panelSite['certificate'] ?? null);

        if ($panelDomain !== null) {
            $accessUrl = (string) ($panelSite['url'] ?? ('https://' . $panelDomain));
        } elseif ($publicIp->known()) {
            $accessUrl = 'http://' . $publicIp->ip . ':' . $this->config->port;
        } else {
            $accessUrl = 'http://<ip-da-vps>:' . $this->config->port;
        }

        $panelCard = Pages::panelDomainCard([
            'profile' => $panelDomain === null ? 'ip' : 'dominio',
            'access_url' => $accessUrl,
            'public_ip' => $publicIp->ip,
            'public_ip_source' => $publicIp->source,
            'port' => $this->config->port,
            'domain' => $panelDomain,
            'certificate' => is_array($panelCertificate) ? $panelCertificate : null,
        ]);

        $content = Pages::pageHeader('Domínios', 'Endereços publicados pelo painel e pelas aplicações.')
            . $panelCard
            . Pages::proxyPanel($status, $status['sites'] ?? [], $proxy->applications())
            . Pages::proxyReauthBlock();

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
        $proxy = $this->proxyService();
        $status = $proxy->status();
        $publicIp = $proxy->publicIp();

        $panelDomain = null;

        foreach ($status['sites'] ?? [] as $site) {
            if ((string) ($site['target'] ?? '') === ProxySite::TARGET_PANEL) {
                $panelDomain = (string) $site['domain'];

                break;
            }
        }

        if ($panelDomain !== null) {
            $accessUrl = 'https://' . $panelDomain;
            $profile = 'Domínio (TLS)';
        } elseif ($publicIp->known()) {
            $accessUrl = 'http://' . $publicIp->ip . ':' . $this->config->port;
            $profile = 'IP (sem TLS)';
        } else {
            $accessUrl = 'http://<ip-da-vps>:' . $this->config->port;
            $profile = 'IP (sem TLS)';
        }

        $details = [
            ['label' => 'Perfil', 'value' => $profile],
            ['label' => 'URL de acesso', 'value' => $accessUrl, 'copyable' => true],
            ['label' => 'Porta', 'value' => (string) $this->config->port],
            // O caminho da instalação não é exposto: ele diz onde o painel
            // está no host, e esta tela trata da exposição de rede.
            ['label' => 'Diretório do painel', 'value' => Sanitizer::PATH_PLACEHOLDER],
            ['label' => 'Configuração', 'value' => Sanitizer::PATH_PLACEHOLDER],
        ];

        $warning = '';

        if ($panelDomain === null) {
            $warning = '<div class="mt-6">' . Pages::alert(
                'O acesso por IP trafega em texto claro. Restrinja a origem ao seu IP ou cadastre um domínio para ativar o TLS.',
                'danger'
            ) . '</div>';
        }

        $domainBlock = $panelDomain === null
            ? Pages::emptyState(
                'globe',
                'Nenhum domínio configurado',
                'Aponte um registro A do domínio para o IP da VPS e cadastre-o para receber um certificado TLS válido.'
            )
            : Pages::detailPanel([
                ['label' => 'Domínio', 'value' => $panelDomain, 'copyable' => true],
                ['label' => 'URL de acesso', 'value' => $accessUrl, 'copyable' => true],
                ['label' => 'Estado', 'value' => 'publicado'],
            ]);

        $content = Pages::pageHeader('Exposição', 'Como o painel é publicado na rede.')
            . $warning
            . '<section class="tp-card mt-4"><header class="tp-card-header"><div>'
            . '<h2 class="tp-card-title">Perfil atual</h2>'
            . '<p class="tp-card-subtitle">Configuração em vigor no Caddy gerenciado.</p></div></header>'
            . '<div class="tp-card-body">' . Pages::detailPanel($details) . '</div></section>'
            . '<section class="tp-card mt-4"><header class="tp-card-header"><div>'
            . '<h2 class="tp-card-title">Domínio do painel</h2>'
            . '<p class="tp-card-subtitle">Publicação em HTTPS com verificação de DNS.</p></div>'
            . '<a class="btn btn-sm bg-base-content text-base-100" href="/domains">Gerenciar domínio</a></header>'
            . '<div class="tp-card-body">' . $domainBlock . '</div></section>';

        return $this->render('exposure', 'Exposição', $content);
    }

    private function renderHostOverview(): Response
    {
        $snapshot = $this->metrics->snapshot();
        $this->metrics->record($snapshot);

        $services = $this->services->all();
        $activity = [];

        foreach ($this->audit->recent(6) as $entry) {
            $activity[] = [
                'label' => (string) $entry['action'],
                'value' => (string) ($entry['target'] ?? ''),
                'time' => (string) $entry['created_at'],
            ];
        }

        $content = $this->hostHeader($snapshot, $services)
            . '<div class="mt-6">' . Pages::alertList($snapshot['alerts'] ?? []) . '</div>'
            . '<div class="mt-6 grid gap-4 lg:grid-cols-3">'
            . Pages::statusCards($this->hostCards($snapshot))
            . '</div>'
            . '<div class="mt-4 grid gap-4 lg:grid-cols-5">'
            . '<section class="tp-card lg:col-span-3"><header class="tp-card-header"><div>'
            . '<h2 class="tp-card-title">Atividade recente</h2>'
            . '<p class="tp-card-subtitle">Últimos eventos registrados na auditoria.</p>'
            . '</div></header><div class="tp-card-body">'
            . Pages::activityList($activity)
            . '</div></section>'
            . '<section class="tp-card lg:col-span-2"><header class="tp-card-header"><div>'
            . '<h2 class="tp-card-title">Detalhes</h2>'
            . '<p class="tp-card-subtitle">Estado do host neste momento.</p>'
            . '</div></header><div class="tp-card-body">'
            . Pages::detailPanel($this->hostDetails($snapshot))
            . '</div></section>'
            . '</div>'
            . '<div class="mt-4">'
            . Pages::tabBar($this->hostTabs(), 'host-overview')
            . '</div>';

        return $this->render('host', 'Servidor', $content, Navigation::RESOURCE_HOST, 'host-overview');
    }

    private function renderHostMetrics(): Response
    {
        $snapshot = $this->metrics->snapshot();
        $this->metrics->record($snapshot);

        $samples = $this->metricStore->recent(1440);

        $content = $this->hostHeader($snapshot, $this->services->all())
            . '<div class="mt-6">' . Pages::alertList($snapshot['alerts'] ?? []) . '</div>'
            . '<div class="mt-6 grid gap-4 lg:grid-cols-3">'
            . Pages::statusCards($this->hostCards($snapshot))
            . '</div>'
            . '<div class="mt-4 grid gap-4 lg:grid-cols-3">'
            . '<section class="tp-card"><header class="tp-card-header"><div>'
            . '<h2 class="tp-card-title">CPU</h2>'
            . '<p class="tp-card-subtitle">Percentual de uso nas últimas 24 horas.</p>'
            . '</div></header><div class="tp-card-body">'
            . Pages::historyChart('cpu_percent', $samples, 'CPU')
            . '</div></section>'
            . '<section class="tp-card"><header class="tp-card-header"><div>'
            . '<h2 class="tp-card-title">Memória</h2>'
            . '<p class="tp-card-subtitle">Percentual de uso nas últimas 24 horas.</p>'
            . '</div></header><div class="tp-card-body">'
            . Pages::historyChart('ram_percent', $samples, 'Memória')
            . '</div></section>'
            . '<section class="tp-card"><header class="tp-card-header"><div>'
            . '<h2 class="tp-card-title">Disco</h2>'
            . '<p class="tp-card-subtitle">Percentual de uso nas últimas 24 horas.</p>'
            . '</div></header><div class="tp-card-body">'
            . Pages::historyChart('disk_percent', $samples, 'Disco')
            . '</div></section>'
            . '</div>'
            . '<div class="mt-4">'
            . Pages::tabBar($this->hostTabs(), 'host-metrics')
            . '</div>';

        return $this->render('host', 'Métricas do servidor', $content, Navigation::RESOURCE_HOST, 'host-metrics');
    }

    private function renderHostServices(): Response
    {
        $services = $this->services->all();
        $snapshot = $this->metrics->snapshot();

        $content = $this->hostHeader($snapshot, $services)
            . '<section class="tp-card mt-6"><header class="tp-card-header"><div>'
            . '<h2 class="tp-card-title">Serviços monitorados</h2>'
            . '<p class="tp-card-subtitle">Verificação por arquivo e binário, sem executar comandos no host.</p>'
            . '</div></header><div class="tp-card-body">'
            . Pages::serviceList($services)
            . '</div></section>'
            . '<div class="mt-4">'
            . Pages::tabBar($this->hostTabs(), 'host-services')
            . '</div>';

        return $this->render('host', 'Serviços do servidor', $content, Navigation::RESOURCE_HOST, 'host-services');
    }

    /**
     * Tela de variáveis de ambiente.
     *
     * A lista chega ao HTML sempre mascarada: o texto claro é pedido no
     * navegador, um valor por vez, e só a quem tem a permissão de
     * configuração.
     */
    private function renderHostVariables(): Response
    {
        $header = $this->hostHeader($this->metrics->snapshot(), $this->services->all());

        try {
            $store = $this->envStore();
        } catch (\Throwable $exception) {
            $content = $header
                . '<div class="mt-6">'
                . Pages::alert(
                    'As variáveis cifradas não estão disponíveis: ' . Sanitizer::display($exception->getMessage()),
                    'danger'
                )
                . '</div>'
                . '<div class="mt-4">'
                . Pages::tabBar($this->hostTabs(), 'host-variables')
                . '</div>';

            return $this->render('host', 'Variáveis de ambiente', $content, Navigation::RESOURCE_HOST, 'host-variables');
        }

        $variables = [];

        foreach ($store->masked() as $name => $value) {
            $variables[] = ['name' => $name, 'value' => $value];
        }

        $content = $header
            . '<div class="mt-6">'
            . Pages::variablesPanel($variables, $store->count(), $store->limit(), $this->hostBuildVariables())
            . '</div>'
            . '<div class="mt-4">'
            . Pages::tabBar($this->hostTabs(), 'host-variables')
            . '</div>';

        return $this->render('host', 'Variáveis de ambiente', $content, Navigation::RESOURCE_HOST, 'host-variables');
    }

    /**
     * Variáveis de build: a configuração que vem com o painel.
     *
     * Não são segredos e não são editáveis na tela — por isso ficam num
     * disclosure, à parte das variáveis cifradas.
     *
     * @return list<array{label: string, value: string}>
     */
    private function hostBuildVariables(): array
    {
        return [
            ['label' => 'Versão do painel', 'value' => $this->version],
            ['label' => 'Runtime', 'value' => self::isWorkerMode() ? 'FrankenPHP Worker' : 'FrankenPHP clássico'],
            ['label' => 'PHP', 'value' => PHP_VERSION],
            ['label' => 'Porta', 'value' => (string) $this->config->port],
            ['label' => 'Cifra', 'value' => EnvCipher::ALGORITHM],
            ['label' => 'Limite', 'value' => EnvStore::MAX_VARIABLES . ' variáveis'],
        ];
    }

    /**
     * Revela o valor de uma variável.
     */
    private function revealVariable(Request $request): Response
    {
        $name = (string) $request->post('name', '');

        if (!EnvStore::isValidName($name)) {
            return Response::json(['status' => 'error', 'message' => 'Nome de variável inválido.'], 422);
        }

        $store = $this->envStore();

        if (!$store->has($name)) {
            return Response::json(['status' => 'error', 'message' => 'Variável não encontrada.'], 404);
        }

        $this->audit->record(
            $this->user?->id,
            'variables.revealed',
            $name,
            $request->clientIp()
        );

        return Response::json([
            'status' => 'ok',
            'name' => $name,
            'value' => $store->get($name),
        ]);
    }

    /**
     * Revela todas as variáveis de uma vez.
     */
    private function revealAllVariables(Request $request): Response
    {
        $store = $this->envStore();

        $this->audit->record(
            $this->user?->id,
            'variables.revealed',
            '*',
            $request->clientIp()
        );

        $values = $store->all();

        return Response::json([
            'status' => 'ok',
            'variables' => $values,
            'env' => EnvStore::formatEnv($values),
        ]);
    }

    /**
     * Grava uma variável.
     */
    private function saveVariable(Request $request): Response
    {
        $name = (string) $request->post('name', '');
        $value = (string) $request->post('value', '');

        if (!EnvStore::isValidName($name)) {
            return Response::json(['status' => 'error', 'message' => 'Nome de variável inválido.'], 422);
        }

        try {
            $store = $this->envStore();
            $store->set($name, $value);
        } catch (\Throwable $exception) {
            return Response::json(['status' => 'error', 'message' => Sanitizer::display($exception->getMessage())], 422);
        }

        $this->audit->record(
            $this->user?->id,
            'variables.saved',
            $name,
            $request->clientIp()
        );

        return Response::json([
            'status' => 'ok',
            'count' => $store->count(),
            'limit' => $store->limit(),
        ]);
    }

    /**
     * Remove uma variável.
     */
    private function deleteVariable(Request $request): Response
    {
        $name = (string) $request->post('name', '');

        if (!EnvStore::isValidName($name)) {
            return Response::json(['status' => 'error', 'message' => 'Nome de variável inválido.'], 422);
        }

        $store = $this->envStore();
        $store->remove($name);

        $this->audit->record(
            $this->user?->id,
            'variables.deleted',
            $name,
            $request->clientIp()
        );

        return Response::json([
            'status' => 'ok',
            'count' => $store->count(),
            'limit' => $store->limit(),
        ]);
    }

    /**
     * Remove todas as variáveis.
     */
    private function clearVariables(Request $request): Response
    {
        $store = $this->envStore();
        $removed = $store->count();
        $store->clear();

        $this->audit->record(
            $this->user?->id,
            'variables.cleared',
            (string) $removed,
            $request->clientIp()
        );

        return Response::json([
            'status' => 'ok',
            'count' => 0,
            'limit' => $store->limit(),
        ]);
    }

    /**
     * Grava um bloco `.env` colado.
     */
    private function pasteVariables(Request $request): Response
    {
        $content = (string) $request->post('content', '');
        $parsed = EnvStore::parseEnv($content);

        if ($parsed === []) {
            return Response::json(
                ['status' => 'error', 'message' => 'Nenhuma variável válida no bloco colado.'],
                422
            );
        }

        $store = $this->envStore();
        $saved = [];
        $skipped = [];

        foreach ($parsed as $name => $value) {
            try {
                $store->set($name, $value);
                $saved[] = $name;
            } catch (\Throwable) {
                $skipped[] = $name;
            }
        }

        $this->audit->record(
            $this->user?->id,
            'variables.pasted',
            (string) count($saved),
            $request->clientIp(),
            ['saved' => $saved, 'skipped' => $skipped]
        );

        return Response::json([
            'status' => 'ok',
            'count' => $store->count(),
            'limit' => $store->limit(),
            'saved' => $saved,
            'skipped' => $skipped,
        ]);
    }

    /**
     * Tela do wizard de deploy.
     *
     * A tela nunca recebe valor de variável: as opções trazem a máscara, e o
     * nome é o que o servidor recebe de volta no formulário.
     */
    private function renderDeployWizard(): Response
    {
        $presets = [];

        foreach (Preset::all() as $preset) {
            $presets[] = [
                'id' => $preset['id'],
                'label' => $preset['label'],
                'image' => $preset['image'],
                'command' => implode(' ', $preset['command']),
                'port' => $preset['port'],
                'description' => $preset['description'],
            ];
        }

        $variables = [];
        $dockerAvailable = false;

        try {
            $store = $this->envStore();

            foreach ($store->masked() as $name => $value) {
                $variables[] = ['name' => $name, 'value' => $value];
            }

            $dockerAvailable = (new Wrapper())->dockerAvailable();
        } catch (\Throwable) {
            $variables = [];
        }

        $content = Pages::pageHeader(
            'Nova aplicação',
            'Publique um container com Docker Compose, sem gravar nenhuma variável em disco.'
        )
            . Pages::deployWizard($presets, $variables, $dockerAvailable);

        return $this->render('apps', 'Nova aplicação', $content);
    }

    /**
     * Monta o plano de deploy a partir do formulário.
     *
     * O plano é sempre recalculado no servidor: o navegador não envia YAML,
     * nem valores, nem comandos.
     */
    private function planDeploy(Request $request): Response
    {
        $service = $this->deployService();

        try {
            $plan = $service->plan($this->deployInput($request));
        } catch (DeployException $exception) {
            return Response::json(['status' => 'error', 'message' => Sanitizer::display($exception->getMessage())], 422);
        }

        return Response::json([
            'status' => 'ok',
            'plan' => $plan->toArray(),
            'warnings' => $service->warnings($plan),
        ]);
    }

    /**
     * Publica a aplicação.
     */
    private function applyDeploy(Request $request): Response
    {
        $service = $this->deployService();

        try {
            $plan = $service->plan($this->deployInput($request));
            $result = $service->apply($plan);
        } catch (DeployException $exception) {
            return Response::json(['status' => 'error', 'message' => Sanitizer::display($exception->getMessage())], 422);
        } catch (\Throwable) {
            return Response::json(
                ['status' => 'error', 'message' => 'Falha inesperada na publicação da aplicação.'],
                500
            );
        }

        $this->audit->record(
            $this->user?->id,
            'deploy.applied',
            $plan->slug,
            $request->clientIp(),
            [
                'preset' => $plan->preset['id'],
                'public_port' => $plan->publicPort,
                // Só os nomes: nenhum valor entra no registro de auditoria.
                'variables' => $plan->variables,
            ]
        );

        return Response::json(['status' => 'ok', 'app' => $result]);
    }

    /**
     * Os dados do formulário de deploy.
     *
     * As variáveis chegam como uma lista separada por vírgula: o nome de uma
     * variável de ambiente nunca contém vírgula.
     *
     * @return array<string, mixed>
     */
    private function deployInput(Request $request): array
    {
        $variables = [];

        foreach (explode(',', (string) $request->post('variables', '')) as $name) {
            $name = trim($name);

            if ($name !== '') {
                $variables[] = $name;
            }
        }

        return [
            'name' => (string) $request->post('name', ''),
            'slug' => (string) $request->post('slug', ''),
            'preset' => (string) $request->post('preset', ''),
            'domain' => (string) $request->post('domain', ''),
            'public_port' => (string) $request->post('public_port', ''),
            'memory' => (string) $request->post('memory', ''),
            'variables' => $variables,
        ];
    }

    /**
     * Monta o plano de publicação de um domínio.
     *
     * O navegador manda os campos do formulário e recebe o plano de volta: ele
     * nunca monta a configuração do proxy.
     */
    private function planProxy(Request $request): Response
    {
        $service = $this->proxyService();

        try {
            $plan = $service->plan($this->proxyInput($request));
        } catch (ProxyException $exception) {
            return Response::json(['status' => 'error', 'message' => Sanitizer::display($exception->getMessage())], 422);
        }

        return Response::json([
            'status' => 'ok',
            'plan' => $plan->toArray(),
            'warnings' => $service->warnings($plan),
            'dns' => $service->dnsReport($plan->domain->value),
        ]);
    }

    /**
     * Publica o domínio no proxy gerenciado.
     */
    private function publishProxy(Request $request): Response
    {
        $service = $this->proxyService();

        try {
            $plan = $service->plan($this->proxyInput($request));
            $result = $service->publish($plan);
        } catch (ProxyException $exception) {
            $this->audit->record(
                $this->user?->id,
                'proxy.publish.failed',
                (string) $request->post('domain', ''),
                $request->clientIp()
            );

            return Response::json(['status' => 'error', 'message' => Sanitizer::display($exception->getMessage())], 422);
        } catch (\Throwable) {
            return Response::json(
                ['status' => 'error', 'message' => 'Falha inesperada na publicação do domínio.'],
                500
            );
        }

        $this->audit->record(
            $this->user?->id,
            'proxy.site.published',
            $plan->domain->value,
            $request->clientIp(),
            ['target' => $plan->target, 'ssl_mode' => $plan->sslMode, 'upstream' => $plan->upstream()]
        );

        return Response::json([
            'status' => 'ok',
            'site' => $result['site'],
            'certificate' => $result['certificate'],
        ]);
    }

    /**
     * Remove o domínio publicado.
     */
    private function removeProxy(Request $request): Response
    {
        $domain = strtolower(trim((string) $request->post('domain', '')));

        if (!DomainName::isValid($domain)) {
            return Response::json(['status' => 'error', 'message' => 'Domínio inválido.'], 422);
        }

        try {
            $this->proxyService()->remove($domain);
        } catch (ProxyException $exception) {
            return Response::json(['status' => 'error', 'message' => Sanitizer::display($exception->getMessage())], 422);
        }

        $this->audit->record($this->user?->id, 'proxy.site.removed', $domain, $request->clientIp());

        return Response::json(['status' => 'ok', 'domain' => $domain]);
    }

    /**
     * Agenda a renovação do certificado de um domínio publicado.
     *
     * A renovação exige a mesma reautenticação da publicação (RF-16): ela
     * emite um certificado novo para o domínio do painel.
     *
     * A resposta é 202: o pedido termina na hora, e a renovação acontece em
     * segundo plano, no host. O navegador acompanha o resultado por
     * polling em `/api/proxy/renewal`.
     */
    private function renewProxy(Request $request): Response
    {
        $domain = strtolower(trim((string) $request->post('domain', '')));

        if (!DomainName::isValid($domain)) {
            return Response::json(['status' => 'error', 'message' => 'Domínio inválido.'], 422);
        }

        $service = $this->proxyService();

        // Uma renovação que ficou em andamento sem nunca terminar não pode
        // travar as próximas: ela é conferida antes do novo pedido.
        $this->auditRenewals($service->reconcileRenewals());

        try {
            $renewal = $service->renew($domain, $this->user?->id, $request->clientIp());
        } catch (ProxyException $exception) {
            $this->audit->record(
                $this->user?->id,
                'proxy.certificate.renew.failed',
                $domain,
                $request->clientIp(),
                ['action' => 'renew']
            );

            return Response::json(['status' => 'error', 'message' => Sanitizer::display($exception->getMessage())], 422);
        } catch (\Throwable) {
            return Response::json(
                ['status' => 'error', 'message' => 'Falha inesperada na renovação do certificado.'],
                500
            );
        }

        $this->audit->record(
            $this->user?->id,
            'proxy.certificate.renew.requested',
            $domain,
            $request->clientIp()
        );

        return Response::json([
            'status' => 'accepted',
            'renewal' => $renewal,
        ], 202);
    }

    /**
     * O estado de uma renovação de certificado.
     *
     * É o que o navegador consulta enquanto a renovação acontece em segundo
     * plano. A resposta é leve de propósito: ela não relê o estado das portas
     * nem fala com o host.
     */
    private function renewalStatus(Request $request): Response
    {
        $domain = strtolower(trim((string) $request->queryParam('domain', '')));

        if (!DomainName::isValid($domain)) {
            return Response::json(['status' => 'error', 'message' => 'Domínio inválido.'], 422);
        }

        $service = $this->proxyService();

        $this->auditRenewals($service->reconcileRenewals());

        $renewal = $service->renewalFor($domain);

        return Response::json([
            'status' => 'ok',
            'renewal' => $renewal === null ? null : [
                'domain' => (string) $renewal['domain'],
                'status' => (string) $renewal['status'],
                'started_at' => (string) $renewal['started_at'],
                'finished_at' => $renewal['finished_at'] !== null ? (string) $renewal['finished_at'] : null,
                'expires_at' => $renewal['expires_at'] !== null ? (string) $renewal['expires_at'] : null,
                'message' => $renewal['message'] !== null ? Sanitizer::display((string) $renewal['message']) : null,
            ],
        ]);
    }

    /**
     * Registra na auditoria as renovações que terminaram.
     *
     * A renovação acontece no host: o resultado chega depois, e é aqui que a
     * conclusão vira registro. Cada renovação é auditada uma única vez,
     * porque a renovação sai de "running" para um estado final no mesmo
     * momento em que é conferida.
     *
     * @param list<array{domain: string, status: string, user_id: int|null, ip_address: string|null, expires_at: string|null, message: string|null}> $events
     */
    private function auditRenewals(array $events): void
    {
        foreach ($events as $event) {
            $succeeded = $event['status'] === RenewalState::STATUS_DONE;

            $this->audit->record(
                $event['user_id'],
                $succeeded ? 'proxy.certificate.renewed' : 'proxy.certificate.failed',
                $event['domain'],
                $event['ip_address'],
                $succeeded
                    ? ['expires_at' => $event['expires_at']]
                    : ['message' => $event['message']]
            );
        }
    }

    /**
     * O retrato do proxy para a API.
     *
     * @return array<string, mixed>
     */
    private function proxyStatusPayload(): array
    {
        $service = $this->proxyService();

        $this->auditRenewals($service->reconcileRenewals());

        return $service->status();
    }

    /**
     * Os dados do formulário de publicação.
     *
     * @return array<string, mixed>
     */
    private function proxyInput(Request $request): array
    {
        return [
            'domain' => (string) $request->post('domain', ''),
            'target' => (string) $request->post('target', ProxySite::TARGET_APP),
            'app' => (string) $request->post('app', ''),
            'upstream_host' => (string) $request->post('upstream_host', ''),
            'upstream_port' => (string) $request->post('upstream_port', ''),
            'ssl_mode' => (string) $request->post('ssl_mode', ProxySite::SSL_AUTO),
        ];
    }

    /**
     * Cabeçalho do recurso host.
     *
     * @param array<string, mixed> $snapshot
     * @param list<array{name: string, label: string, status: string, detail: string}> $services
     */
    private function hostHeader(array $snapshot, array $services): string    {
        $hostname = (string) gethostname();
        $online = true;

        foreach ($services as $service) {
            if ($service['status'] === ServiceStatus::STATUS_OFF) {
                $online = false;

                break;
            }
        }

        return Pages::resourceHeader([
            'name' => $hostname,
            'kind' => 'Servidor',
            'avatar' => self::initialsOf($hostname),
            'status' => $online ? 'Online' : 'Atenção',
            'statusTone' => $online ? 'success' : 'warning',
            'uptime' => 'ativo há ' . self::humanizeUptime($snapshot['uptime_seconds'] ?? null),
            'meta' => [
                ['label' => 'Runtime', 'value' => self::isWorkerMode() ? 'FrankenPHP Worker' : 'FrankenPHP clássico'],
                ['label' => 'PHP', 'value' => PHP_VERSION],
                ['label' => 'Amostras', 'value' => (string) $this->metricStore->sampleCount()],
                ['label' => 'Coleta', 'value' => (string) ($snapshot['collected_at'] ?? '—')],
            ],
            'actions' => [
                ['label' => 'Atualizar', 'icon' => 'refresh', 'href' => '/host'],
                ['label' => 'Exportar diagnóstico', 'icon' => 'external', 'href' => '/api/diagnostics'],
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $snapshot
     *
     * @return list<array{label: string, value: string, hint?: string, progress?: int}>
     */
    private function hostCards(array $snapshot): array
    {
        return [
            [
                'label' => 'CPU',
                'value' => self::percent((float) ($snapshot['cpu_percent'] ?? 0)),
                'hint' => 'uso atual',
                'progress' => (int) round((float) ($snapshot['cpu_percent'] ?? 0)),
                'metric' => 'cpu',
            ],
            [
                'label' => 'Memória',
                'value' => number_format((float) ($snapshot['ram_used_mb'] ?? 0), 0, ',', '.') . ' MB',
                'hint' => self::percent((float) ($snapshot['ram_percent'] ?? 0)) . ' de '
                    . number_format((float) ($snapshot['ram_total_mb'] ?? 0), 0, ',', '.') . ' MB',
                'progress' => (int) round((float) ($snapshot['ram_percent'] ?? 0)),
                'metric' => 'ram',
            ],
            [
                'label' => 'Disco',
                'value' => number_format((float) ($snapshot['disk_used_gb'] ?? 0), 1, ',', '.') . ' GB',
                'hint' => self::percent((float) ($snapshot['disk_percent'] ?? 0)) . ' de '
                    . number_format((float) ($snapshot['disk_total_gb'] ?? 0), 1, ',', '.') . ' GB',
                'progress' => (int) round((float) ($snapshot['disk_percent'] ?? 0)),
                'metric' => 'disk',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     *
     * @return list<array{label: string, value: string, copyable?: bool}>
     */
    private function hostDetails(array $snapshot): array
    {
        return [
            ['label' => 'Swap', 'value' => number_format((float) ($snapshot['swap_used_mb'] ?? 0), 0, ',', '.')
                . ' MB (' . self::percent((float) ($snapshot['swap_percent'] ?? 0)) . ')'],
            ['label' => 'Load average', 'value' => number_format((float) ($snapshot['load1'] ?? 0), 2, ',', '.')
                . ' · ' . number_format((float) ($snapshot['load5'] ?? 0), 2, ',', '.')
                . ' · ' . number_format((float) ($snapshot['load15'] ?? 0), 2, ',', '.')],
            ['label' => 'Coleta', 'value' => (string) ($snapshot['collected_at'] ?? '—')],
            ['label' => 'Host', 'value' => (string) gethostname(), 'copyable' => true],
        ];
    }

    /**
     * @return list<array{id: string, label: string, href: string, enabled: bool}>
     */
    private function hostTabs(): array
    {
        return (new Navigation($this->gate, $this->user?->role))->resourceTabs(Navigation::RESOURCE_HOST);
    }

    /**
     * Contexto de drill-down mostrado na sidebar.
     *
     * @return array<string, mixed>
     */
    private function hostResourceContext(string $activeTab): array
    {
        $hostname = (string) gethostname();
        $services = $this->services->all();
        $online = true;

        foreach ($services as $service) {
            if ($service['status'] === ServiceStatus::STATUS_OFF) {
                $online = false;

                break;
            }
        }

        return [
            'name' => $hostname,
            'kind' => 'Servidor',
            'avatar' => self::initialsOf($hostname),
            'status' => $online ? 'Online' : 'Atenção',
            'backHref' => '/',
            'backLabel' => 'Principal',
            'tabs' => $this->hostTabs(),
            'activeTab' => $activeTab,
            'switchable' => [
                ['label' => $hostname . ' — este servidor', 'href' => '/host', 'current' => true],
            ],
            'switchHint' => 'Aplicações e bancos entram no drill-down quando forem gerenciados.',
        ];
    }

    /**
     * Retrato de telemetria com os contadores do painel.
     *
     * @return array<string, mixed>
     */
    private function telemetryPayload(): array
    {
        $snapshot = $this->metrics->snapshot();
        $this->metrics->record($snapshot);

        return [
            'metrics' => $snapshot,
            'counters' => $this->counters(),
            // Valores já formatados: o navegador apenas escreve o texto.
            'cards' => array_merge($this->statusCards(), $this->hostCards($snapshot)),
        ];
    }

    /**
     * Diagnóstico exportável do host e do painel.
     *
     * @return array<string, mixed>
     */
    private function diagnosticsPayload(): array
    {
        $snapshot = $this->metrics->snapshot();

        return [
            'panel' => [
                'version' => $this->version,
                'runtime' => self::isWorkerMode() ? 'frankenphp-worker' : 'frankenphp-classic',
                'php' => PHP_VERSION,
                'uptime_seconds' => (int) (microtime(true) - $this->startedAt),
            ],
            'host' => [
                'name' => (string) gethostname(),
                'system' => php_uname('s'),
                'release' => php_uname('r'),
                'uptime_seconds' => $snapshot['uptime_seconds'],
            ],
            'metrics' => $snapshot,
            'services' => $this->services->all(),
            'counters' => $this->counters(),
            'generated_at' => gmdate('c'),
        ];
    }

    /**
     * @return array{sessions: int, users: int, events: int}
     */
    private function counters(): array
    {
        return [
            'sessions' => (int) $this->database->fetchValue(
                'SELECT COUNT(*) FROM sessions WHERE expires_at > :now',
                ['now' => gmdate('Y-m-d H:i:s')]
            ),
            'users' => $this->auth->countUsers(),
            'events' => (int) $this->database->fetchValue('SELECT COUNT(*) FROM audit_logs'),
        ];
    }

    /**
     * Stream SSE de métricas.
     */
    private function streamMetrics(): Response
    {
        $userId = (int) ($this->user?->id ?? 0);

        if (!$this->stream->acquire($userId)) {
            return Response::json(
                ['status' => 'error', 'message' => 'Limite de streams simultâneos atingido.'],
                429
            );
        }

        $stream = $this->stream;
        $this->streamUserId = $userId;

        return Response::sse(function () use ($stream, $userId): void {
            try {
                foreach ($stream->frames(fn (): array => $this->telemetryPayload()) as $frame) {
                    echo $frame;

                    if (ob_get_level() > 0) {
                        ob_flush();
                    }

                    flush();
                }
            } finally {
                $stream->release($userId);
                $this->streamUserId = null;
            }
        });
    }

    private static function initialsOf(string $value): string
    {
        $parts = preg_split('/[\s._-]+/', trim($value)) ?: [];
        $letters = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            if ($part === '') {
                continue;
            }

            $letters .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $letters === '' ? 'SV' : $letters;
    }

    private static function percent(float $value): string
    {
        return number_format($value, 1, ',', '.') . '%';
    }

    private static function humanizeUptime(mixed $seconds): string
    {
        if (!is_int($seconds) && !is_float($seconds)) {
            return 'tempo desconhecido';
        }

        $seconds = (int) $seconds;

        if ($seconds <= 0) {
            return 'tempo desconhecido';
        }

        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($days > 0) {
            return $days . ' dia' . ($days > 1 ? 's' : '') . ' e ' . $hours . ' h';
        }

        if ($hours > 0) {
            return $hours . ' h e ' . $minutes . ' min';
        }

        return $minutes . ' min';
    }

    /**
     * @return list<array{label: string, value: string, hint?: string, progress?: int}>
     */
    private function statusCards(): array
    {
        $counters = $this->counters();

        return [
            ['label' => 'Sessões ativas', 'value' => (string) $counters['sessions'], 'hint' => 'agora', 'metric' => 'sessions'],
            ['label' => 'Contas', 'value' => (string) $counters['users'], 'hint' => 'com acesso ao painel', 'metric' => 'users'],
            ['label' => 'Eventos de auditoria', 'value' => (string) $counters['events'], 'hint' => 'registrados', 'metric' => 'events'],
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
     * @param array{user?: User|null, groups?: list<array<string, mixed>>, breadcrumb?: list<array{label: string, href?: string}>, activeId?: ?string, csrf?: string, version?: string, runtime?: string, host?: string, hostSpec?: string, resource?: array<string, mixed>|null} $context
     */
    private function render(
        string $navId,
        string $title,
        string $content,
        ?string $resource = null,
        ?string $resourceTab = null,
    ): Response {
        $navigation = new Navigation($this->gate, $this->user?->role);
        $item = $navigation->find($navId);

        $breadcrumb = [['label' => 'Painel']];

        if ($item !== null) {
            $breadcrumb[] = ['label' => (string) $item['label']];
        }

        $resourceContext = null;

        if ($resource !== null && $resourceTab !== null) {
            $resourceContext = $this->hostResourceContext($resourceTab);
            $tab = $navigation->findTab($resource, $resourceTab);

            if ($tab !== null) {
                $breadcrumb[] = ['label' => (string) $tab['label']];
            }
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
            'resource' => $resourceContext,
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

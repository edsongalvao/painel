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

        $this->router->get(
            '/api/status',
            fn (): Response => Response::json($this->statusPayload()),
            GateService::PERMISSION_TELEMETRY_VIEW
        );

        $this->router->get(
            '/admin/users',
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

        $info = $this->statusPayload();
        $info['_csrf'] = (string) ($this->session['csrf_token'] ?? '');

        return Response::html(View::dashboard($user, $info));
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

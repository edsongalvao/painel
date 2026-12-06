<?php

declare(strict_types=1);

/**
 * Testes da Fase 3: interface Runway, tokens, assets e navegação.
 *
 * A fase 3 é visual, então os testes verificam o contrato verificável do shell:
 * anatomia do layout, navegação por papel, componentes reutilizáveis, assets
 * compilados servidos localmente e ausência de CDN.
 *
 * Uso:
 *   php tests/phase3.php
 */

namespace Panel;

use Panel\Database\Database;
use Panel\Http\Pages;
use Panel\Http\Request;
use Panel\Http\Response;
use Panel\Http\View;
use Panel\Security\GateService;
use Panel\Security\SessionManager;
use Panel\System\Application;
use Panel\System\Navigation;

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
 * Navegador de teste: mantém cookies entre requisições.
 */
final class UiTestClient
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
        return $this->send(Request::fromArray(
            'POST',
            $path,
            [],
            $headers + [
                'cookie' => $this->cookieHeader(),
                'content-type' => 'application/x-www-form-urlencoded',
            ],
            http_build_query($fields),
            $server
        ));
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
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

echo "Fase 3 — interface Runway, tokens e assets\n\n";

$assetsDir = $panelDir . '/public/assets';

echo "Assets compilados\n";

$assetFiles = [
    'app.css' => 'Tailwind + DaisyUI compilados',
    'app.js' => 'comportamento de tema e cópia',
    'alpine.min.js' => 'Alpine.js local',
    'htmx.min.js' => 'HTMX local',
    'favicon.svg' => 'ícone do painel',
    'fonts/inter-latin.woff2' => 'Inter local',
    'fonts/jetbrains-mono-latin.woff2' => 'JetBrains Mono local',
];

foreach ($assetFiles as $file => $label) {
    $path = $assetsDir . '/' . $file;
    $exists = is_file($path) && filesize($path) > 0;

    $assert('asset presente: ' . $label . ' (' . $file . ')', $exists);
}

$css = (string) file_get_contents($assetsDir . '/app.css');
$assert('CSS compilado com o tema tinypanel', str_contains($css, 'tinypanel'));
$assert('CSS compilado com DaisyUI', str_contains($css, 'btn') || str_contains($css, '--btn'));
$assert('CSS não depende de fonte remota', !str_contains($css, 'fonts.googleapis.com'));
$assert('CSS não carrega arquivo remoto por url()', !preg_match('#url\(\s*[\'"]?https?://#i', $css));
$assert('CSS define o indicador de carregamento do HTMX', str_contains($css, 'htmx-indicator'));

$appJs = (string) file_get_contents($assetsDir . '/app.js');
$assert('app.js alterna entre os dois temas', str_contains($appJs, 'tinypanel-light') && str_contains($appJs, 'tinypanel'));
$assert('app.js implementa copiar para a área de transferência', str_contains($appJs, 'copyToClipboard'));

$assert('fonte do build versionada: build/input.css', is_file($panelDir . '/build/input.css'));
$assert('fonte do build versionada: build/app.js', is_file($panelDir . '/build/app.js'));
$assert('script de build presente: bin/build-assets.sh', is_file($panelDir . '/bin/build-assets.sh'));

$buildScript = (string) file_get_contents($panelDir . '/bin/build-assets.sh');
$assert('build verifica ausência de CDN', str_contains($buildScript, 'cdn'));

echo "\nShell e navegação\n";

$database = Database::inMemory();
$application = Application::createWithDatabase($panelDir, $database);

$application->auth()->createUser(
    'admin@exemplo.test',
    'Administrador',
    'senha-super-segura-1',
    GateService::ROLE_ADMIN
);
$application->auth()->createUser(
    'operador@exemplo.test',
    'Maria Operadora',
    'senha-super-segura-2',
    GateService::ROLE_OPERATOR
);

$admin = new UiTestClient($application);
$admin->get('/login');
$login = $admin->post('/login', [
    '_token' => (string) $admin->cookie('tinypanel_csrf'),
    'email' => 'admin@exemplo.test',
    'password' => 'senha-super-segura-1',
]);

$assert('login do administrador funciona', $login->status() === 302, 'status ' . $login->status());

$dashboard = $admin->get('/');
$html = $dashboard->body();

$assert('painel responde 200 com sessão', $dashboard->status() === 200, 'status ' . $dashboard->status());
$assert('documento HTML completo', str_contains($html, '<!DOCTYPE html>') && str_contains($html, '</html>'));
$assert('idioma pt-BR', str_contains($html, 'lang="pt-BR"'));
$assert('tema escuro por padrão', str_contains($html, 'data-theme="tinypanel"') && str_contains($html, 'class="dark"'));
$assert('sidebar presente', str_contains($html, 'tp-sidebar'));
$assert('marca TINYPANEL presente', str_contains($html, 'TINYPANEL'));
$assert('pill de status do host presente', str_contains($html, 'tp-status-pill'));
$assert('card de usuário no rodapé da sidebar', str_contains($html, 'tp-avatar'));
$assert('topbar presente', str_contains($html, 'tp-topbar'));
$assert('breadcrumb presente', str_contains($html, 'tp-breadcrumb'));
$assert('botão de alternância de tema presente', str_contains($html, 'data-theme-toggle'));
$assert('Alpine.js presente no shell', str_contains($html, 'x-data'));
$assert('HTMX presente no shell', str_contains($html, 'htmx.min.js'));
$assert('scripts servidos localmente', str_contains($html, '/assets/app.js') && str_contains($html, '/assets/alpine.min.js'));
$assert('CSS servido localmente', str_contains($html, '/assets/app.css'));
$assert('favicon local', str_contains($html, '/assets/favicon.svg'));
$assert('fontes locais pré-carregadas', str_contains($html, '/assets/fonts/inter-latin.woff2'));
$assert('token CSRF no formulário de saída', str_contains($html, 'name="_token"'));
$assert('formulário de saída aponta para /logout', str_contains($html, 'action="/logout"'));
$assert('navegação parcial com HTMX', str_contains($html, 'hx-get="/partials/status"'));
$assert('estado de loading ligado ao parcial', str_contains($html, 'hx-indicator="#tp-status-loading"') && str_contains($html, 'tp-status-loading'));
$assert('cards de status renderizados', str_contains($html, 'Sessões ativas') && str_contains($html, 'Eventos de auditoria'));
$assert('painel de detalhe renderizado', str_contains($html, 'tp-detail'));
$assert('item ativo marcado na navegação', str_contains($html, 'is-active') && str_contains($html, 'aria-current="page"'));
$assert('item futuro marcado como indisponível', str_contains($html, 'tp-nav-badge'));
$assert('grupo de navegação presente', str_contains($html, 'Infraestrutura'));
$assert('grupos de navegação são colapsáveis', str_contains($html, 'tp-nav-group-title') && str_contains($html, 'x-on:click="open = ! open"'));
$assert('chevron de colapso presente', str_contains($html, 'tp-nav-chevron'));
$assert('conteúdo Alpine é ocultado até a inicialização', str_contains($html, 'x-cloak'));
$assert('CSS define a regra do x-cloak', str_contains($css, '[x-cloak]'));
$assert('botão de suporte presente e desabilitado', str_contains($html, 'disabled aria-disabled="true" title="Canal de suporte'));
$assert('nenhum link quebrado para /docs', !str_contains($html, 'href="/docs"'));

$cdnHosts = ['cdn.jsdelivr.net', 'unpkg.com', 'cdnjs.cloudflare.com', 'fonts.googleapis.com', 'cdn.tailwindcss.com', 'ajax.googleapis.com'];
$foundCdn = '';

foreach ($cdnHosts as $host) {
    if (str_contains($html, $host)) {
        $foundCdn = $host;

        break;
    }
}

$assert('nenhum CDN no HTML servido', $foundCdn === '', $foundCdn);

echo "\nNavegação por papel\n";

$operator = new UiTestClient($application);
$operator->get('/login');
$operator->post('/login', [
    '_token' => (string) $operator->cookie('tinypanel_csrf'),
    'email' => 'operador@exemplo.test',
    'password' => 'senha-super-segura-2',
]);

$operatorHtml = $operator->get('/')->body();

$assert('admin vê o item Usuários', str_contains($html, 'href="/usuarios"'));
$assert('operator não vê o item Usuários', !str_contains($operatorHtml, 'href="/usuarios"'));
$assert('operator vê o item Visão geral', str_contains($operatorHtml, 'href="/"'));
$assert('rota de usuários é negada ao operator', $operator->get('/usuarios')->status() === 403);
$assert('rota de auditoria é negada ao operator', $operator->get('/auditoria')->status() === 403);

echo "\nPáginas da Fase 3\n";

$pages = [
    '/apps' => 'Aplicações',
    '/domains' => 'Domínios',
    '/usuarios' => 'Usuários',
    '/sessoes' => 'Sessões',
    '/auditoria' => 'Auditoria',
    '/exposicao' => 'Exposição',
];

foreach ($pages as $path => $label) {
    $response = $admin->get($path);
    $assert('página ' . $label . ' responde 200', $response->status() === 200, 'status ' . $response->status());
    $assert('página ' . $label . ' usa o shell do painel', str_contains($response->body(), 'tp-sidebar'));
}

$apps = $admin->get('/apps')->body();
$assert('aplicações com estado vazio', str_contains($apps, 'Nenhuma aplicação ainda'));

$domains = $admin->get('/domains')->body();
$assert('domínios com bloco do domínio do painel', str_contains($domains, 'Domínio do painel'));
// A lista de domínios publicados é a do proxy gerenciado: os cartões antigos
// de subdomínio e de domínios personalizados foram absorvidos por ela.
$assert('domínios com o painel do proxy gerenciado', str_contains($domains, 'Proxy gerenciado'));
$assert('domínios com estado vazio da lista de publicados', str_contains($domains, 'Nenhum domínio publicado'));
$assert('domínios com o perfil do painel', str_contains($domains, 'data-panel-domain'));

$users = $admin->get('/usuarios')->body();
$assert('usuários com tabela', str_contains($users, '<table class="tp-table">'));
$assert('usuários listam o administrador', str_contains($users, 'admin@exemplo.test'));
$assert('usuários não expõem hash de senha', !str_contains($users, '$2y$') && !str_contains($users, 'password_hash'));

$sessions = $admin->get('/sessoes')->body();
$assert('sessões com tabela', str_contains($sessions, 'tp-table'));

$audit = $admin->get('/auditoria')->body();
$assert('auditoria com toolbar de busca', str_contains($audit, 'tp-toolbar'));
$assert('auditoria registra eventos', str_contains($audit, 'auth.login'));

$exposure = $admin->get('/exposicao')->body();
$assert('exposição com faixa informativa', str_contains($exposure, 'tp-alert'));
$assert('exposição com perfil por IP', str_contains($exposure, 'IP (sem TLS)'));

$partial = $admin->get('/partials/status');
$assert('partial de status responde 200', $partial->status() === 200, 'status ' . $partial->status());
$assert('partial de status é um fragmento', !str_contains($partial->body(), '<html'));
$assert('partial de status traz os cards', str_contains($partial->body(), 'Sessões ativas'));

echo "\nComponentes reutilizáveis\n";

$toolbar = Pages::toolbar('Buscar…', ['Todos', 'Online'], 'Nova aplicação');
$assert('toolbar tem busca', str_contains($toolbar, 'type="search"'));
$assert('toolbar tem filtros em chips', str_contains($toolbar, 'tp-chip') && str_contains($toolbar, 'Online'));
$assert('toolbar tem ação primária', str_contains($toolbar, 'Nova aplicação'));
$assert('toolbar tem botão de atualização', str_contains($toolbar, 'Atualizar'));

$assert('tabela vazia devolve string vazia', Pages::table(['A'], []) === '');

$table = Pages::table(['Nome', 'Status'], [['<span>Alpha</span>', 'online']]);
$assert('tabela renderiza cabeçalho', str_contains($table, '<th>Nome</th>') && str_contains($table, '<th>Status</th>'));
$assert('tabela renderiza linhas', str_contains($table, '<td><span>Alpha</span></td>'));

$empty = Pages::emptyState('box', 'Nada por aqui', 'Crie o primeiro item.', ['Preset PHP'], 'Comece agora');
$assert('estado vazio tem ícone', str_contains($empty, 'tp-empty-icon'));
$assert('estado vazio tem título e descrição', str_contains($empty, 'Nada por aqui') && str_contains($empty, 'Crie o primeiro item.'));
$assert('estado vazio tem tags e chamada', str_contains($empty, 'Preset PHP') && str_contains($empty, 'Comece agora'));

$details = Pages::detailPanel([
    ['label' => 'Host', 'value' => 'vps-01', 'copyable' => true],
    ['label' => 'Banco', 'value' => 'SQLite (WAL)'],
]);
$assert('painel de detalhe mostra rótulo e valor', str_contains($details, 'Host') && str_contains($details, 'vps-01'));
$assert('painel de detalhe tem valor copiável', str_contains($details, 'data-copy="vps-01"'));
$assert('valor sem cópia não tem botão', substr_count($details, 'data-copy=') === 1);

$assert('faixa informativa tem papel de alerta', str_contains(Pages::alert('Informação'), 'role="alert"'));
$assert('faixa de perigo usa o estilo de perigo', str_contains(Pages::alert('Perigo', 'danger'), 'tp-alert-danger'));
$assert('zona de perigo presente', str_contains(Pages::dangerZone('Excluir', 'Remove tudo.', 'Excluir'), 'tp-danger-zone'));
$assert('escape neutraliza HTML', View::escape('<script>alert(1)</script>') === '&lt;script&gt;alert(1)&lt;/script&gt;');

echo "\nEscapamento de conteúdo\n";

$database->execute(
    'INSERT INTO users (email, name, password_hash, role, created_at, updated_at)
     VALUES (:email, :name, :password_hash, :role, :created_at, :updated_at)',
    [
        'email' => 'hostil@exemplo.test',
        'name' => '<script>alert(1)</script>',
        'password_hash' => password_hash('senha-super-segura-3', PASSWORD_DEFAULT),
        'role' => 'operator',
        'created_at' => gmdate('Y-m-d H:i:s'),
        'updated_at' => gmdate('Y-m-d H:i:s'),
    ]
);

$hostile = $admin->get('/usuarios')->body();
$assert('nome com HTML é escapado na página', !str_contains($hostile, '<script>alert(1)</script>'));
$assert('nome com HTML aparece escapado', str_contains($hostile, '&lt;script&gt;'));

echo "\nDocumentação da navegação\n";

$navigation = new Navigation($application->gate(), GateService::ROLE_ADMIN);
$ids = $navigation->ids();

$assert('navegação declara itens conhecidos', in_array('overview', $ids, true) && in_array('users', $ids, true));
$assert('navegação encontra item por id', ($navigation->find('users')['href'] ?? null) === '/usuarios');
$assert('navegação devolve null para id inexistente', $navigation->find('inexistente') === null);

$adminGroups = $navigation->groups();
$assert('navegação do admin tem três grupos', count($adminGroups) === 3, 'grupos: ' . count($adminGroups));

$operatorGroups = (new Navigation($application->gate(), GateService::ROLE_OPERATOR))->groups();
$operatorIds = [];

foreach ($operatorGroups as $group) {
    foreach ($group['items'] as $item) {
        $operatorIds[] = $item['id'];
    }
}

$assert('navegação do operator oculta itens sem permissão', !in_array('users', $operatorIds, true));
$assert('navegação do operator mantém itens liberados', in_array('overview', $operatorIds, true));

echo "\n";

printf("%d verificações, %d falhas\n", $checks, count($failures));

if ($failures !== []) {
    echo 'Falhas: ' . implode(', ', $failures) . "\n";
    exit(1);
}

echo "Fase 3 aprovada.\n";
exit(0);

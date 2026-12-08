<?php

declare(strict_types=1);

/**
 * Testes de hardening: mensagens de erro, logs e caminhos internos (W4) e
 * permissões do banco, da chave e dos backups (W5).
 *
 * O que estes testes travam são duas promessas do painel:
 *
 * 1. **Nada de interno na tela.** Nenhuma mensagem de erro, linha de log ou
 *    saída de comando carrega caminho do host, segredo ou sequência de
 *    escape. O detalhe da falha fica no log do servidor, que é o canal de
 *    quem administra a máquina.
 * 2. **Nada de aberto em disco.** O banco, os arquivos `-wal`/`-shm`, a chave
 *    de criptografia, o store cifrado e os backups ficam restritos ao
 *    usuário do painel.
 *
 * As permissões POSIX só são conferidas em um host Linux: no Windows o
 * modo não existe, e o teste avisa em vez de reprovar.
 *
 * Uso:
 *   php tests/hardening.php
 */

namespace Panel;

use Panel\Database\Database;
use Panel\Deploy\DeployPlan;
use Panel\Deploy\DeployService;
use Panel\Deploy\Preset;
use Panel\Deploy\WrapperRunner;
use Panel\Http\Request;
use Panel\Http\Response;
use Panel\Proxy\CertificateReader;
use Panel\Proxy\DnsSource;
use Panel\Proxy\HostState;
use Panel\Proxy\ManagedCaddyfile;
use Panel\Proxy\ProxyRunner;
use Panel\Proxy\ProxyService;
use Panel\Proxy\PublicIp;
use Panel\Proxy\PublicIpSource;
use Panel\Proxy\RenewalStore;
use Panel\Security\EnvCipher;
use Panel\Security\EnvStore;
use Panel\Security\GateService;
use Panel\Support\Failure;
use Panel\Support\Sanitizer;
use Panel\System\Application;

$panelDir = dirname(__DIR__);

require_once $panelDir . '/src/autoload.php';

/**
 * Wrapper de mentira: o teste não fala com o host.
 */
final class HardeningFakeWrapper implements WrapperRunner
{
    public int $status = 0;

    public string $stdout = '';

    public string $stderr = '';

    public function run(array $arguments, string $stdin = '', int $timeout = 120): array
    {
        return [
            'status' => $this->status,
            'stdout' => $this->stdout,
            'stderr' => $this->stderr,
        ];
    }

    public function portInUse(int $port): ?bool
    {
        return false;
    }

    public function dockerAvailable(): bool
    {
        return true;
    }
}

/**
 * Proxy de mentira: o teste não fala com o host.
 */
final class HardeningFakeRunner implements ProxyRunner
{
    public int $renewStatus = 0;

    public string $renewStdout = '';

    public string $renewStderr = '';

    public function state(): HostState
    {
        return HostState::fromWrapperOutput("managed=active\nport80=livre\nport443=livre\nhostproxy=");
    }

    public function reload(): array
    {
        return ['status' => 0, 'stdout' => '', 'stderr' => ''];
    }

    public function renew(string $domain): array
    {
        return [
            'status' => $this->renewStatus,
            'stdout' => $this->renewStdout,
            'stderr' => $this->renewStderr,
        ];
    }
}

/**
 * DNS de mentira: nenhuma consulta sai para a rede.
 */
final class HardeningFakeDns implements DnsSource
{
    public function resolve(string $domain): array
    {
        return ['a' => ['203.0.113.10'], 'aaaa' => []];
    }

    public function resolves(array $addresses): bool
    {
        return $addresses['a'] !== [] || $addresses['aaaa'] !== [];
    }

    public function pointsTo(array $addresses, string $ip): bool
    {
        return in_array($ip, $addresses['a'], true);
    }

    public function flatten(array $addresses): array
    {
        return array_values(array_unique(array_merge($addresses['a'], $addresses['aaaa'])));
    }
}

/**
 * IP público de mentira: o teste não sai para a rede.
 */
final class HardeningFakeIp implements PublicIpSource
{
    public function __construct(private readonly ?string $ip = '203.0.113.10')
    {
    }

    public function resolve(?string $observedIp = null): PublicIp
    {
        return new PublicIp($this->ip, 'externo');
    }
}

/**
 * Cliente de teste: mantém cookies entre requisições.
 */
final class HardeningTestClient
{
    /** @var array<string, string> */
    private array $cookies = [];

    public function __construct(private readonly Application $application)
    {
    }

    public function get(string $path): Response
    {
        return $this->send(Request::fromArray(
            'GET',
            $path,
            [],
            ['cookie' => $this->cookieHeader()],
            ''
        ));
    }

    /**
     * @param array<string, string> $fields
     */
    public function post(string $path, array $fields = []): Response
    {
        return $this->send(Request::fromArray(
            'POST',
            $path,
            [],
            [
                'cookie' => $this->cookieHeader(),
                'content-type' => 'application/x-www-form-urlencoded',
            ],
            http_build_query($fields)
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
 * Executa uma operação que precisa falhar.
 */
$fails = static function (callable $operation): bool {
    try {
        $operation();
    } catch (\Throwable) {
        return true;
    }

    return false;
};

echo "Higienização de texto\n";

$display = Sanitizer::display('Não foi possível criar o diretório: /etc/tinypanel');

$assert('o caminho interno não aparece na tela', !str_contains($display, '/etc/tinypanel'), $display);
$assert('a mensagem continua legível', str_contains($display, 'Não foi possível criar o diretório'), $display);
$assert('o lugar do caminho é marcado', str_contains($display, Sanitizer::PATH_PLACEHOLDER), $display);

$windows = Sanitizer::display('não foi possível ler D:\\www\\tiny\\data\\panel.sqlite');

$assert('o caminho de Windows não aparece na tela', !str_contains($windows, 'D:\\www'), $windows);

$url = Sanitizer::display('acesso em https://exemplo.com/api/variables/save e http://127.0.0.1:8080/health');

$assert('a URL é preservada', str_contains($url, 'https://exemplo.com/api/variables/save'), $url);
$assert('a rota do painel é preservada', str_contains($url, '/api/variables/save'), $url);

$route = Sanitizer::display('a rota /host/variaveis não existe');

$assert('a rota interna do painel é preservada', str_contains($route, '/host/variaveis'), $route);

$domain = Sanitizer::display('certificado emitido para app.exemplo.com');

$assert('o domínio é preservado', str_contains($domain, 'app.exemplo.com'), $domain);

$escape = Sanitizer::display("\x1B[31mvermelho\x1B[0m");

$assert('a sequência de escape é removida', !str_contains($escape, "\x1B"), bin2hex($escape));

$control = Sanitizer::display("linha\x00\x07nula");

$assert('o byte de controle é removido', !str_contains($control, "\x00") && !str_contains($control, "\x07"), bin2hex($control));

$long = Sanitizer::display(str_repeat('a', 900));

$assert('o texto longo é cortado', mb_strlen($long) <= Sanitizer::MAX_LENGTH + 1, (string) mb_strlen($long));

$secret = 'tok_segredo_123';
$masked = Sanitizer::maskSecrets('valor: ' . $secret . ' e em base64: ' . base64_encode($secret), [$secret]);

$assert('o segredo é mascarado', !str_contains($masked, $secret), $masked);
$assert('o segredo em base64 é mascarado', !str_contains($masked, base64_encode($secret)), $masked);
$assert('a máscara é a do painel', str_contains($masked, Sanitizer::SECRET_PLACEHOLDER), $masked);

$scrubbed = Sanitizer::scrub('falhou em /var/lib/docker/volumes/app/_data com ' . $secret, [$secret]);

$assert('a saída de comando não leva caminho', !str_contains($scrubbed, '/var/lib/docker'), $scrubbed);
$assert('a saída de comando não leva segredo', !str_contains($scrubbed, $secret), $scrubbed);

$longOutput = Sanitizer::scrub(str_repeat('b', 2000));

$assert('a saída de comando não é cortada', mb_strlen($longOutput) === 2000, (string) mb_strlen($longOutput));

$log = Sanitizer::log('falha em /etc/tinypanel/env.key' . "\x1B[0m");

$assert('o log mantém o caminho para o administrador', str_contains($log, '/etc/tinypanel/env.key'), $log);
$assert('o log remove a sequência de escape', !str_contains($log, "\x1B"), bin2hex($log));

$assert('containsPath reconhece um caminho', Sanitizer::containsPath('falha em /etc/tinypanel'));
$assert('containsPath nega um texto limpo', !Sanitizer::containsPath('falha em /api/variables'));

echo "\nCaminhos da instalação\n";

Sanitizer::resetPaths();
Sanitizer::registerPath('/www/tinypanel');

$registered = Sanitizer::display('instalado em /www/tinypanel/public/assets');

$assert(
    'o caminho registrado fora das raízes de sistema é redigido',
    !str_contains($registered, '/www/tinypanel'),
    $registered
);
$assert(
    'o caminho registrado vira o marcador',
    str_contains($registered, Sanitizer::PATH_PLACEHOLDER),
    $registered
);

Sanitizer::resetPaths();

echo "\nCaminho único de erro\n";

$fixture = sys_get_temp_dir() . '/tinypanel-hardening-' . bin2hex(random_bytes(6));

@mkdir($fixture . '/config', 0750, true);
@mkdir($fixture . '/data', 0750, true);
@mkdir($fixture . '/public', 0750, true);

$logFile = $fixture . '/erro.log';

ini_set('error_log', $logFile);

$reported = Failure::report(
    new \RuntimeException('falha em /etc/tinypanel/env.key'),
    'teste de hardening'
);

ini_set('error_log', '');

$logged = (string) @file_get_contents($logFile);

$assert('o relatório devolve a mensagem higienizada', !str_contains($reported, '/etc/tinypanel'), $reported);
$assert('o log do servidor registra o caminho', str_contains($logged, '/etc/tinypanel/env.key'), $logged);
$assert('o log do servidor registra a classe da exceção', str_contains($logged, 'RuntimeException'), $logged);
$assert('o log do servidor registra o contexto', str_contains($logged, 'teste de hardening'), $logged);
$assert(
    'a mensagem exibida não é a mensagem crua',
    Failure::message('falha em /etc/tinypanel/env.key') !== 'falha em /etc/tinypanel/env.key'
);

$frontController = (string) file_get_contents($panelDir . '/public/index.php');
$cli = (string) file_get_contents($panelDir . '/bin/panel-cli.php');
$applicationSource = (string) file_get_contents($panelDir . '/src/System/Application.php');

$assert('o front controller usa o caminho único de erro', str_contains($frontController, 'Failure::report'));
$assert('o front controller não escreve a exceção por conta própria', !str_contains($frontController, 'getMessage()'));
$assert('o CLI usa o caminho único de erro', str_contains($cli, 'Failure::report'));
$assert('o CLI não imprime a exceção crua', !str_contains($cli, 'getMessage()'));

$messageCalls = substr_count($applicationSource, '$exception->getMessage()');
$sanitizedCalls = substr_count($applicationSource, 'Sanitizer::display($exception->getMessage())');

$assert(
    'toda mensagem de exceção da aplicação passa pelo sanitizador',
    $messageCalls > 0 && $messageCalls === $sanitizedCalls,
    $messageCalls . ' mensagem(ns), ' . $sanitizedCalls . ' higienizada(s)'
);

echo "\nMensagens que carregavam caminho\n";

$webroot = $fixture . '/public';
$keyPath = $fixture . '/config/env.key';

@mkdir($webroot, 0750, true);
@mkdir(dirname($keyPath), 0750, true);

$keyMessage = '';

$fails(static function () use ($keyPath, $webroot, &$keyMessage): void {
    try {
        EnvCipher::ensureKeyFile($webroot . '/env.key', $webroot);
    } catch (\Throwable $exception) {
        $keyMessage = $exception->getMessage();

        throw $exception;
    }
});

$assert('a chave fora do webroot é recusada', $keyMessage !== '');
$assert(
    'a mensagem da chave não expõe o caminho na tela',
    !str_contains(Sanitizer::display($keyMessage), $webroot),
    $keyMessage
);

$corrupted = $fixture . '/config/corrupted.json';

file_put_contents($corrupted, '{"version":1,"variables":"nao-e-um-mapa"}');

$storeMessage = '';

$fails(static function () use ($corrupted, &$storeMessage): void {
    $store = new EnvStore(new EnvCipher(EnvCipher::generateKey()), $corrupted);

    try {
        $store->count();
    } catch (\Throwable $exception) {
        $storeMessage = $exception->getMessage();

        throw $exception;
    }
});

$assert('o store corrompido é recusado', $storeMessage !== '');
$assert(
    'a mensagem do store não expõe o caminho na tela',
    !str_contains(Sanitizer::display($storeMessage), $corrupted),
    $storeMessage
);

echo "\nFalha de publicação\n";

$store = new EnvStore(new EnvCipher(EnvCipher::generateKey()), $fixture . '/data/env/variables.json');
$store->set('API_TOKEN', $secret);

$wrapper = new HardeningFakeWrapper();
$deployDatabase = Database::inMemory();
$deployDatabase->migrate();

$deployService = new DeployService(
    $deployDatabase,
    $store,
    $wrapper,
    $fixture . '/data/apps'
);

$failing = DeployPlan::fromInput([
    'name' => 'App Quebrada',
    'preset' => Preset::NODE_API,
    'variables' => ['API_TOKEN'],
]);

$wrapper->status = 1;
$wrapper->stderr = 'erro: /opt/tinypanel/data/apps/app-quebrada/compose.yaml: a variavel API_TOKEN='
    . $secret
    . ' nao pode ser lida';

$deployMessage = '';

$fails(static function () use ($deployService, $failing, &$deployMessage): void {
    try {
        $deployService->apply($failing);
    } catch (\Throwable $exception) {
        $deployMessage = $exception->getMessage();

        throw $exception;
    }
});

$assert('a publicação que falha é recusada', $deployMessage !== '');
$assert('a mensagem da publicação não carrega o segredo', !str_contains($deployMessage, $secret), $deployMessage);
$assert('a mensagem da publicação não carrega caminho', !str_contains($deployMessage, '/opt/tinypanel'), $deployMessage);
$assert('a mensagem da publicação usa a máscara', str_contains($deployMessage, DeployService::REDACTED), $deployMessage);

echo "\nMensagem de renovação\n";

$renewalDatabase = Database::inMemory();
$renewalDatabase->migrate();

$caddyfile = new ManagedCaddyfile($fixture . '/proxy/Caddyfile', $fixture . '/proxy/storage');

$runner = new HardeningFakeRunner();

$proxyService = new ProxyService(
    $renewalDatabase,
    $caddyfile,
    $runner,
    new CertificateReader($caddyfile),
    new HardeningFakeDns(),
    new HardeningFakeIp(),
    8080,
    new RenewalStore($fixture . '/proxy/storage')
);

$now = gmdate('Y-m-d H:i:s');

$renewalDatabase->execute(
    'INSERT INTO proxy_sites (domain, target, app_slug, upstream, ssl_mode, status, created_at, updated_at)
     VALUES (:domain, :target, :app_slug, :upstream, :ssl_mode, :status, :created_at, :updated_at)',
    [
        'domain' => 'app.exemplo.com',
        'target' => 'app',
        'app_slug' => 'app',
        'upstream' => '127.0.0.1:3000',
        'ssl_mode' => 'auto',
        'status' => 'issued',
        'created_at' => $now,
        'updated_at' => $now,
    ]
);

$runner->renewStatus = 1;
$runner->renewStderr = 'reload: /etc/tinypanel/proxy/Caddyfile: o certificado de app.exemplo.com não foi renovado';

$renewMessage = '';

$fails(static function () use ($proxyService, &$renewMessage): void {
    try {
        $proxyService->renew('app.exemplo.com');
    } catch (\Throwable $exception) {
        $renewMessage = $exception->getMessage();

        throw $exception;
    }
});

$storedRenewal = $renewalDatabase->fetchOne(
    'SELECT * FROM proxy_renewals WHERE domain = ? ORDER BY id DESC',
    ['app.exemplo.com']
);

$assert('a renovação recusada é avisada', $renewMessage !== '');
$assert(
    'a mensagem da renovação não carrega caminho',
    !str_contains($renewMessage, '/etc/tinypanel'),
    $renewMessage
);
$assert(
    'o motivo guardado no banco não carrega caminho',
    !str_contains((string) ($storedRenewal['message'] ?? ''), '/etc/tinypanel'),
    (string) ($storedRenewal['message'] ?? '')
);
$assert(
    'o motivo guardado no banco não carrega caminho do proxy',
    !str_contains((string) ($storedRenewal['message'] ?? ''), '/opt/tinypanel'),
    (string) ($storedRenewal['message'] ?? '')
);

echo "\nTela de exposição\n";

$previousEnv = [
    'PANEL_CONFIG_DIR' => getenv('PANEL_CONFIG_DIR'),
    'PANEL_DATA_DIR' => getenv('PANEL_DATA_DIR'),
    'PANEL_PUBLIC_DIR' => getenv('PANEL_PUBLIC_DIR'),
];

putenv('PANEL_CONFIG_DIR=' . $fixture . '/config');
putenv('PANEL_DATA_DIR=' . $fixture . '/data');
putenv('PANEL_PUBLIC_DIR=' . $fixture . '/public');

$exposureDatabase = Database::inMemory();
$exposureCaddyfile = new ManagedCaddyfile($fixture . '/proxy/Caddyfile', $fixture . '/proxy/storage');

$exposureService = new ProxyService(
    $exposureDatabase,
    $exposureCaddyfile,
    new HardeningFakeRunner(),
    new CertificateReader($exposureCaddyfile),
    new HardeningFakeDns(),
    new HardeningFakeIp(),
    8080,
    new RenewalStore($fixture . '/proxy/storage')
);

$exposureApplication = Application::createWithDatabase($panelDir, $exposureDatabase, null, null, $exposureService);
$exposureApplication->auth()->createUser(
    'admin@hardening.test',
    'Administrador',
    'senha-super-segura-1',
    GateService::ROLE_ADMIN
);

$client = new HardeningTestClient($exposureApplication);
$client->get('/login');
$client->post('/login', [
    '_token' => (string) $client->cookie('tinypanel_csrf'),
    'email' => 'admin@hardening.test',
    'password' => 'senha-super-segura-1',
]);

$exposure = $client->get('/exposicao');
$exposureBody = $exposure->body();

$assert('a tela de exposição responde 200', $exposure->status() === 200, 'status ' . $exposure->status());
$assert(
    'a tela de exposição não mostra o diretório de configuração',
    !str_contains($exposureBody, $fixture . '/config'),
    'caminho de configuração na tela'
);
$assert(
    'a tela de exposição não mostra o diretório de dados',
    !str_contains($exposureBody, $fixture . '/data'),
    'caminho de dados na tela'
);
$assert(
    'a tela de exposição marca o lugar do caminho',
    str_contains($exposureBody, Sanitizer::PATH_PLACEHOLDER)
);

echo "\nPermissões do banco\n";

$assert('o alvo de permissão do arquivo de banco é 0600', Database::FILE_MODE === 0600);
$assert('o alvo de permissão do diretório do banco é 0750', Database::DIRECTORY_MODE === 0750);
$assert('o alvo de permissão da chave é 0600', EnvCipher::KEY_FILE_MODE === 0600);
$assert('o alvo de permissão do store cifrado é 0600', EnvStore::FILE_MODE === 0600);

$posix = EnvCipher::supportsPosixModes();

$databasePath = $fixture . '/data/panel.sqlite';
$database = new Database($databasePath);
$database->migrate();

$assert('o arquivo de banco existe depois da migração', is_file($databasePath));

if ($posix) {
    $mode = fileperms($databasePath) & 0777;

    $assert('o arquivo de banco tem permissão 0600', $mode === 0600, sprintf('%04o', $mode));

    $directoryMode = fileperms(dirname($databasePath)) & 0777;

    $assert('o diretório do banco tem permissão 0750', $directoryMode === 0750, sprintf('%04o', $directoryMode));

    foreach (['-wal', '-shm'] as $suffix) {
        $sidecar = $databasePath . $suffix;

        if (!is_file($sidecar)) {
            printf("  info  o arquivo %s não existe neste host; a checagem roda na VPS\n", $suffix);

            continue;
        }

        $sidecarMode = fileperms($sidecar) & 0777;

        $assert(
            'o arquivo ' . $suffix . ' do banco tem permissão 0600',
            $sidecarMode === 0600,
            sprintf('%04o', $sidecarMode)
        );
    }
} else {
    printf("  info  modo POSIX não se aplica a esta plataforma; a checagem roda na VPS\n");
}

// Um banco que já existia com uma umask mais aberta é fechado.
$loosePath = $fixture . '/data/solto.sqlite';

file_put_contents($loosePath, '');

if ($posix) {
    chmod($loosePath, 0644);
}

$looseDatabase = new Database($loosePath);
$looseDatabase->migrate();

if ($posix) {
    $looseMode = fileperms($loosePath) & 0777;

    $assert('um banco aberto é fechado em 0600', $looseMode === 0600, sprintf('%04o', $looseMode));
}

echo "\nPermissões no instalador e no wrapper\n";

$installer = (string) file_get_contents($panelDir . '/deploy/install.sh');
$wrapperScript = (string) file_get_contents($panelDir . '/bin/panel-wrapper.sh');

$assert(
    'o instalador restringe o banco e os arquivos auxiliares',
    str_contains($installer, 'chmod 0600 "$PANEL_DIR/data"/panel.sqlite*')
);
$assert(
    'o instalador restringe o diretório do store cifrado',
    str_contains($installer, 'chmod 0700 "$PANEL_DIR/data/env"')
);
$assert(
    'a permissão do instalador não depende da criação do administrador',
    str_contains($installer, "create_initial_admin\n    restrict_data_permissions")
);
$assert(
    'o backup do certificado anterior fica somente para o root',
    str_contains($wrapperScript, 'chmod 0700 "$backup_root"')
);
$assert(
    'o backup do certificado do domínio fica somente para o root',
    str_contains($wrapperScript, 'chmod 0700 "$backup"')
);
$assert(
    'o arquivo de estado da renovação fica legível pelo grupo do painel',
    str_contains($wrapperScript, 'chmod 0640 "$temporary"')
);

echo "\nProcedimento de backup\n";

$release = (string) file_get_contents($panelDir . '/docs/release.md');

$assert('o procedimento de backup cria o diretório com 0700', str_contains($release, '-m 0700'));
$assert('o arquivo de backup fica com 0600', str_contains($release, 'chmod 0600'));

// Limpa o diretório temporário do teste.
unset($database, $looseDatabase, $deployDatabase, $renewalDatabase, $exposureDatabase);

/**
 * Remove uma árvore de diretório do teste.
 */
$removeTree = static function (string $path) use (&$removeTree): void {
    if (!is_dir($path)) {
        @unlink($path);

        return;
    }

    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $removeTree($path . '/' . $entry);
    }

    @rmdir($path);
};

$removeTree($fixture);

foreach ($previousEnv as $key => $value) {
    if ($value === false) {
        putenv($key);

        continue;
    }

    putenv($key . '=' . $value);
}

echo "\n";
printf("%d verificações, %d falhas\n", $checks, count($failures));

if ($failures !== []) {
    printf("Falhas: %s\n", implode(', ', $failures));

    exit(1);
}

echo "Testes de hardening aprovados.\n";

exit(0);

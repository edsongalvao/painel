<?php

declare(strict_types=1);

/**
 * Testes do wizard de deploy.
 *
 * O que estes testes travam são as duas propriedades do deploy:
 *
 * 1. **Nenhum `.env` persistente.** O diretório da aplicação recebe só o
 *    `compose.yaml` (e o `Caddyfile` do preset PHP). Um `.env` antigo é
 *    removido na publicação.
 *
 * 2. **Nenhum valor no YAML.** O `environment:` do compose traz só o nome da
 *    variável. O valor sai do store cifrado, viaja pela entrada padrão do
 *    wrapper em base64 e é injetado no ambiente do processo de deploy — nunca
 *    em arquivo, nunca no YAML, nunca em argumento de processo.
 *
 * Uso:
 *   php tests/deploy.php
 */

namespace Panel;

use Panel\Database\Database;
use Panel\Deploy\ComposeBuilder;
use Panel\Deploy\DeployPlan;
use Panel\Deploy\DeployService;
use Panel\Deploy\Preset;
use Panel\Deploy\VariableChannel;
use Panel\Deploy\WrapperRunner;
use Panel\Http\Request;
use Panel\Http\Response;
use Panel\Security\EnvCipher;
use Panel\Security\EnvStore;
use Panel\Security\GateService;
use Panel\System\Application;

$panelDir = dirname(__DIR__);

require_once $panelDir . '/src/autoload.php';

/**
 * Wrapper de mentira: registra o que o painel enviou.
 */
final class DeployFakeWrapper implements WrapperRunner
{
    /** @var list<array{arguments: list<string>, stdin: string}> */
    public array $calls = [];

    public bool $dockerAvailable = true;

    /** @var array<int, bool> */
    public array $ports = [];

    public int $status = 0;

    public string $stdout = 'Container app  Started';

    public string $stderr = '';

    public function run(array $arguments, string $stdin = '', int $timeout = 120): array
    {
        $this->calls[] = ['arguments' => $arguments, 'stdin' => $stdin];

        return [
            'status' => $this->status,
            'stdout' => $this->stdout,
            'stderr' => $this->stderr,
        ];
    }

    public function portInUse(int $port): ?bool
    {
        return $this->ports[$port] ?? false;
    }

    public function dockerAvailable(): bool
    {
        return $this->dockerAvailable;
    }
}

/**
 * Cliente de teste: mantém cookies entre requisições.
 */
final class DeployTestClient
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

$fails = static function (callable $operation): bool {
    try {
        $operation();
    } catch (\Throwable) {
        return true;
    }

    return false;
};

$fixture = sys_get_temp_dir() . '/tinypanel-deploy-' . bin2hex(random_bytes(6));

@mkdir($fixture . '/config', 0750, true);
@mkdir($fixture . '/public', 0750, true);
@mkdir($fixture . '/data/env', 0750, true);

$cipher = EnvCipher::ensureKeyFile($fixture . '/config/env.key', $fixture . '/public');
$store = new EnvStore($cipher, $fixture . '/data/env/variables.json');

$secret = "senha-#1-\xC3\xA7\xC3\xA3o com 'aspas' e\nquebra de linha\t";

$store->set('DATABASE_URL', 'postgres://user:senha@host:5432/db');
$store->set('API_TOKEN', 'tok_segredo_123');
$store->set('SENHA_COMPLEXA', $secret);

echo "Canal de variáveis\n";

$encoded = VariableChannel::encode(['API_TOKEN' => 'tok_segredo_123']);

$assert('o canal usa nome e valor separados por tabulação', str_contains($encoded, "API_TOKEN\t"));
$assert('o canal não traz o valor em claro', !str_contains($encoded, 'tok_segredo_123'));
$assert('o canal traz o valor em base64', str_contains($encoded, base64_encode('tok_segredo_123')));
$assert('o canal termina cada registro com quebra de linha', str_ends_with($encoded, "\n"));

$twoRecords = VariableChannel::encode(['A' => '1', 'B' => '2']);

$assert('o canal traz um registro por linha', substr_count($twoRecords, "\n") === 2);
$assert('o canal vazio nao devolve nada', VariableChannel::encode([]) === '');

$decoded = VariableChannel::decode($encoded);

$assert('o canal decodifica o valor', ($decoded['API_TOKEN'] ?? '') === 'tok_segredo_123');

$roundTrip = VariableChannel::decode(VariableChannel::encode([
    'COMPLEXA' => $secret,
    'VAZIA' => '',
    'ESPACOS' => "  espaco  ",
]));

$assert('o canal preserva um valor com acento', ($roundTrip['COMPLEXA'] ?? '') === $secret);
$assert('o canal preserva um valor vazio', array_key_exists('VAZIA', $roundTrip) && $roundTrip['VAZIA'] === '');
$assert('o canal preserva espaços nas pontas', ($roundTrip['ESPACOS'] ?? '') === '  espaco  ');
$assert('o canal recusa nome inválido', $fails(static fn () => VariableChannel::encode(['nome inválido' => 'x'])));
$assert('o canal recusa valor com byte nulo', $fails(static fn () => VariableChannel::encode(['X' => "a\0b"])));
$assert('o canal recusa linha malformada', $fails(static fn () => VariableChannel::decode('sem-tab')));

echo "\nPlano de deploy\n";

$plan = DeployPlan::fromInput([
    'name' => 'Loja Virtual',
    'preset' => Preset::NODE_API,
    'domain' => 'loja.exemplo.com',
    'public_port' => '8081',
    'memory' => '512M',
    'variables' => ['API_TOKEN', 'DATABASE_URL', 'API_TOKEN'],
]);

$assert('o identificador vem do nome', $plan->slug === 'loja-virtual', $plan->slug);
$assert('o nome é preservado', $plan->name === 'Loja Virtual');
$assert('o preset é resolvido', $plan->preset['id'] === Preset::NODE_API);
$assert('o domínio é normalizado', $plan->domain === 'loja.exemplo.com');
$assert('a porta pública é numérica', $plan->publicPort === 8081);
$assert('a memória é aceita', $plan->memory === '512M');
$assert('as variáveis são deduplicadas', $plan->variables === ['API_TOKEN', 'DATABASE_URL'], implode(',', $plan->variables));

$assert(
    'nome curto é recusado',
    $fails(static fn () => DeployPlan::fromInput(['name' => 'a', 'preset' => Preset::NODE_API]))
);
$assert(
    'preset desconhecido é recusado',
    $fails(static fn () => DeployPlan::fromInput(['name' => 'App', 'preset' => 'inexistente']))
);
$assert(
    'a porta 80 é reservada',
    $fails(static fn () => DeployPlan::fromInput(['name' => 'App', 'preset' => Preset::NODE_API, 'public_port' => '80']))
);
$assert(
    'a porta 443 é reservada',
    $fails(static fn () => DeployPlan::fromInput(['name' => 'App', 'preset' => Preset::NODE_API, 'public_port' => '443']))
);
$assert(
    'porta fora do intervalo é recusada',
    $fails(static fn () => DeployPlan::fromInput(['name' => 'App', 'preset' => Preset::NODE_API, 'public_port' => '99999']))
);
$assert(
    'memória desconhecida é recusada',
    $fails(static fn () => DeployPlan::fromInput(['name' => 'App', 'preset' => Preset::NODE_API, 'memory' => '3G']))
);
$assert(
    'domínio inválido é recusado',
    $fails(static fn () => DeployPlan::fromInput(['name' => 'App', 'preset' => Preset::NODE_API, 'domain' => 'nao é dominio']))
);
$assert(
    'identificador reservado é recusado',
    $fails(static fn () => DeployPlan::fromInput(['name' => 'App', 'slug' => 'panel', 'preset' => Preset::NODE_API]))
);
$assert(
    'nome de variável inválido é recusado',
    $fails(static fn () => DeployPlan::fromInput([
        'name' => 'App',
        'preset' => Preset::NODE_API,
        'variables' => ['nome inválido'],
    ]))
);

echo "\ncompose.yaml sem valor e sem env_file\n";

$yaml = $plan->composeYaml();

$assert('o YAML cita o nome da variável', str_contains($yaml, '- API_TOKEN'));
$assert('o YAML não traz o valor da variável', !str_contains($yaml, 'tok_segredo_123'));
$assert('o YAML não traz env_file', !str_contains($yaml, 'env_file'));
$assert('o YAML declara a rede externa', str_contains($yaml, 'external: true'));
$assert('o YAML aponta para a rede interna', str_contains($yaml, Preset::NETWORK));
$assert('o YAML publica a porta externa', str_contains($yaml, '"8081:3000"'));
$assert('o YAML tem o nome do projeto', str_contains($yaml, 'name: loja-virtual'));
$assert('o YAML monta o diretório da aplicação no container', str_contains($yaml, '- .:/app'));
$assert('o YAML não contém segredo em base64', !str_contains($yaml, base64_encode('tok_segredo_123')));

$phpPlan = DeployPlan::fromInput([
    'name' => 'Site PHP',
    'preset' => Preset::PHP_FRANKENPHP,
    'variables' => ['API_TOKEN'],
]);

$phpYaml = $phpPlan->composeYaml();

$assert('o preset PHP usa a imagem do FrankenPHP', str_contains($phpYaml, 'dunglas/frankenphp'));
$assert('o preset PHP não publica porta', !str_contains($phpYaml, 'ports:'));
$assert('o preset PHP expõe a porta interna', str_contains($phpYaml, 'expose:'));
$assert('o preset PHP tem Caddyfile', $phpPlan->caddyfile() !== null);
$assert('o Caddyfile aponta para o diretório público', str_contains((string) $phpPlan->caddyfile(), '/app/public'));
$assert('o preset Node não tem Caddyfile', $plan->caddyfile() === null);

$assert('slug inválido é recusado', !ComposeBuilder::isValidSlug('App_Invalido'));
$assert('slug válido é aceito', ComposeBuilder::isValidSlug('app-valido'));
$assert('imagem válida é aceita', ComposeBuilder::isValidImage('dunglas/frankenphp:1.14.1-php8.6-bookworm'));
$assert('imagem com comando é recusada', !ComposeBuilder::isValidImage('nginx; rm -rf /'));
$assert('imagem com espaço é recusada', !ComposeBuilder::isValidImage('minha imagem'));

echo "\nPublicação pelo serviço\n";

$database = Database::inMemory();
$database->migrate();

$wrapper = new DeployFakeWrapper();
$service = new DeployService($database, $store, $wrapper, $fixture . '/data/apps');

$result = $service->apply($plan);
$appDirectory = $fixture . '/data/apps/' . $plan->slug;

$assert('a publicação devolve o identificador', ($result['slug'] ?? '') === 'loja-virtual');
$assert('o compose.yaml foi gravado', is_file($appDirectory . '/compose.yaml'));
$assert('nenhum .env foi criado', !is_file($appDirectory . '/.env'));

$files = array_map('basename', (array) glob($appDirectory . '/*'));

$assert('o diretório tem só o compose.yaml', $files === ['compose.yaml'], implode(',', $files));

$written = (string) file_get_contents($appDirectory . '/compose.yaml');

$assert('o arquivo gravado não traz o valor', !str_contains($written, 'tok_segredo_123'));
$assert('o arquivo gravado cita o nome da variável', str_contains($written, '- API_TOKEN'));

$assert('o wrapper recebeu o subcomando deploy', ($wrapper->calls[0]['arguments'][0] ?? '') === 'deploy');
$assert('o wrapper recebeu o identificador', ($wrapper->calls[0]['arguments'][1] ?? '') === 'loja-virtual');
$assert('o segredo não está nos argumentos do processo', !str_contains(implode(' ', $wrapper->calls[0]['arguments']), 'tok_segredo_123'));

$delivered = VariableChannel::decode($wrapper->calls[0]['stdin']);

$assert('as variáveis chegaram pelo canal', ($delivered['API_TOKEN'] ?? '') === 'tok_segredo_123');
$assert('a segunda variável chegou pelo canal', ($delivered['DATABASE_URL'] ?? '') === 'postgres://user:senha@host:5432/db');
$assert('apenas as variáveis escolhidas foram enviadas', count($delivered) === 2);

$row = $database->fetchOne('SELECT * FROM apps WHERE slug = ?', [$plan->slug]);

$assert('a aplicação foi registrada', $row !== null);
$assert('a aplicação está online', ($row['status'] ?? '') === 'online');
$assert('o tipo gravado é o preset', ($row['type'] ?? '') === Preset::NODE_API);
$assert('a linha da aplicação não guarda segredo', !str_contains(json_encode($row) ?: '', 'tok_segredo_123'));

$linked = $database->fetchAll('SELECT name FROM app_variables WHERE app_id = ?', [(int) ($row['id'] ?? 0)]);

$assert('as variáveis foram ligadas à aplicação', count($linked) === 2);
$assert('a ligação guarda só o nome', !str_contains(json_encode($linked) ?: '', 'tok_segredo_123'));

$assert(
    'publicar de novo com o mesmo identificador é recusado',
    $fails(static fn () => $service->apply($plan))
);

echo "\nArquivo .env antigo\n";

$stale = DeployPlan::fromInput([
    'name' => 'App Antiga',
    'preset' => Preset::NODE_API,
    'variables' => ['API_TOKEN'],
]);

@mkdir($fixture . '/data/apps/app-antiga', 0750, true);
file_put_contents($fixture . '/data/apps/app-antiga/.env', "API_TOKEN=valor-antigo\n");
file_put_contents($fixture . '/data/apps/app-antiga/compose.yaml', 'antigo');

$service->apply($stale);

$assert('o .env antigo foi removido', !is_file($fixture . '/data/apps/app-antiga/.env'));
$assert('o compose.yaml foi substituído', str_contains(
    (string) file_get_contents($fixture . '/data/apps/app-antiga/compose.yaml'),
    'name: app-antiga'
));

echo "\nFalha de publicação\n";

$failing = DeployPlan::fromInput([
    'name' => 'App Quebrada',
    'preset' => Preset::NODE_API,
    'variables' => ['API_TOKEN'],
]);

$wrapper->status = 1;
$wrapper->stderr = 'erro: a variavel API_TOKEN=tok_segredo_123 nao pode ser lida';

$message = '';
$failed = $fails(static function () use ($service, $failing, &$message): void {
    try {
        $service->apply($failing);
    } catch (\Throwable $exception) {
        $message = $exception->getMessage();

        throw $exception;
    }
});

$assert('a falha do wrapper interrompe a publicação', $failed);
$assert('a mensagem de erro não carrega o segredo', !str_contains($message, 'tok_segredo_123'), $message);
$assert('a mensagem de erro mascara o valor', str_contains($message, DeployService::REDACTED), $message);

$failedRow = $database->fetchOne('SELECT * FROM apps WHERE slug = ?', ['app-quebrada']);

$assert('a aplicação que falhou ficou registrada', $failedRow !== null);
$assert('a aplicação que falhou está marcada como falha', ($failedRow['status'] ?? '') === 'failed');

$wrapper->status = 0;
$wrapper->stderr = '';

echo "\nAvisos do plano\n";

$wrapper->dockerAvailable = false;
$wrapper->ports[8081] = true;

$warnings = $service->warnings($plan);
$joined = implode(' | ', $warnings);

$assert('avisa quando o Docker não está disponível', str_contains($joined, 'Docker Engine'), $joined);
$assert('avisa quando a porta está ocupada', str_contains($joined, '8081'), $joined);

echo "\nConflito de porta bloqueia a publicação\n";

$wrapper->dockerAvailable = true;
$wrapper->ports = [8099 => true];

$conflict = DeployPlan::fromInput([
    'name' => 'App Conflitante',
    'preset' => Preset::NODE_API,
    'public_port' => '8099',
]);

$blocked = $fails(static fn () => $service->apply($conflict));

$assert('a publicação é bloqueada com a porta ocupada', $blocked);
$assert('a aplicação bloqueada não foi registrada', $database->fetchOne(
    'SELECT id FROM apps WHERE slug = ?',
    ['app-conflitante']
) === null);
$assert('a aplicação bloqueada não deixou arquivos', !is_dir($fixture . '/data/apps/app-conflitante'));

$wrapper->ports = [];

echo "\nTela e API do wizard\n";

$previousEnv = [
    'PANEL_CONFIG_DIR' => getenv('PANEL_CONFIG_DIR'),
    'PANEL_DATA_DIR' => getenv('PANEL_DATA_DIR'),
    'PANEL_PUBLIC_DIR' => getenv('PANEL_PUBLIC_DIR'),
];

putenv('PANEL_CONFIG_DIR=' . $fixture . '/config');
putenv('PANEL_DATA_DIR=' . $fixture . '/data');
putenv('PANEL_PUBLIC_DIR=' . $fixture . '/public');

$apiDatabase = Database::inMemory();
$apiWrapper = new DeployFakeWrapper();
$application = Application::createWithDatabase($panelDir, $apiDatabase, $apiWrapper);

$application->auth()->createUser('admin@deploy.test', 'Administrador', 'senha-super-segura-1', GateService::ROLE_ADMIN);

$client = new DeployTestClient($application);
$client->get('/login');
$client->post('/login', [
    '_token' => (string) $client->cookie('tinypanel_csrf'),
    'email' => 'admin@deploy.test',
    'password' => 'senha-super-segura-1',
]);

$wizard = $client->get('/apps/nova');

$assert('a tela do wizard responde 200', $wizard->status() === 200, 'status ' . $wizard->status());
$assert('a tela tem as quatro etapas', substr_count($wizard->body(), 'data-wizard-step=') === 4);
$assert('a tela tem a trilha', str_contains($wizard->body(), 'data-wizard-rail'));
$assert('a tela lista os presets', str_contains($wizard->body(), 'dunglas/frankenphp'));
$assert('a tela mostra a variável pelo nome', str_contains($wizard->body(), 'DATABASE_URL'));
$assert('a tela não mostra o valor da variável', !str_contains($wizard->body(), 'tok_segredo_123'));
$assert('a tela mostra a máscara', str_contains($wizard->body(), EnvCipher::MASK));
$assert('a tela avisa que nenhum .env é criado', str_contains($wizard->body(), 'Nenhum arquivo .env é criado'));
$assert('a tela tem o botão de publicar', str_contains($wizard->body(), 'data-wizard-apply'));

$csrf = '';

if (preg_match('/<meta name="csrf-token" content="([^"]*)"/', $wizard->body(), $matches) === 1) {
    $csrf = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

$assert('a página expõe o token CSRF', $csrf !== '');

$planResponse = $client->post('/api/deploy/plan', [
    '_token' => $csrf,
    'name' => 'Loja da API',
    'preset' => Preset::NODE_API,
    'public_port' => '8099',
    'memory' => '512M',
    'variables' => 'API_TOKEN,DATABASE_URL',
]);

$assert('o plano responde 200', $planResponse->status() === 200, 'status ' . $planResponse->status());
$assert('o plano devolve o compose.yaml', str_contains($planResponse->body(), 'compose.yaml') || str_contains($planResponse->body(), 'image: node:20-slim'));
$assert('o plano cita o nome da variável', str_contains($planResponse->body(), 'API_TOKEN'));
$assert('o plano não traz o valor da variável', !str_contains($planResponse->body(), 'tok_segredo_123'));
$assert('o plano não traz env_file', !str_contains($planResponse->body(), 'env_file'));

$invalid = $client->post('/api/deploy/plan', [
    '_token' => $csrf,
    'name' => 'x',
    'preset' => Preset::NODE_API,
]);

$assert('plano inválido responde 422', $invalid->status() === 422, 'status ' . $invalid->status());

$withoutCsrf = $client->post('/api/deploy/plan', [
    'name' => 'Sem token',
    'preset' => Preset::NODE_API,
]);

$assert('plano sem token CSRF responde 419', $withoutCsrf->status() === 419, 'status ' . $withoutCsrf->status());

$applyResponse = $client->post('/api/deploy/apply', [
    '_token' => $csrf,
    'name' => 'Loja da API',
    'preset' => Preset::NODE_API,
    'public_port' => '8099',
    'memory' => '512M',
    'variables' => 'API_TOKEN',
]);

$assert('a publicação responde 200', $applyResponse->status() === 200, 'status ' . $applyResponse->status());
$assert('a resposta não traz o valor da variável', !str_contains($applyResponse->body(), 'tok_segredo_123'));

$applied = $apiDatabase->fetchOne('SELECT * FROM apps WHERE slug = ?', ['loja-da-api']);

$assert('a aplicação foi registrada pela API', $applied !== null);
$assert('a aplicação está online', ($applied['status'] ?? '') === 'online');
$assert('a aplicação não tem .env', !is_file($fixture . '/data/apps/loja-da-api/.env'));

$audit = $apiDatabase->fetchOne(
    'SELECT * FROM audit_logs WHERE action = ? ORDER BY id DESC',
    ['deploy.applied']
);

$assert('o deploy foi auditado', $audit !== null);
$assert('a auditoria não traz o valor da variável', !str_contains(json_encode($audit) ?: '', 'tok_segredo_123'));

echo "\nContrato do wrapper privilegiado\n";

$wrapperSource = (string) file_get_contents($panelDir . '/bin/panel-wrapper.sh');

$assert('o wrapper passa --env-file /dev/null', str_contains($wrapperSource, '--env-file /dev/null'));
$assert('o wrapper lê as variáveis da entrada padrão', str_contains($wrapperSource, 'base64 --decode'));
$assert('o wrapper exporta a variável no ambiente', str_contains($wrapperSource, 'export "${name}=${value}"'));
$assert('o wrapper valida o identificador', str_contains($wrapperSource, 'validate_slug'));
$assert('o wrapper valida o nome da variável', str_contains($wrapperSource, 'validate_variable_name'));
$assert('o wrapper não usa eval', !str_contains($wrapperSource, 'eval '));
$assert('o wrapper não grava as variáveis em arquivo', !str_contains($wrapperSource, '> "$app_dir/.env"'));

$installSource = (string) file_get_contents($panelDir . '/deploy/install.sh');

$assert('o instalador desliga o pty do sudo', str_contains($installSource, '!use_pty'));
$assert('o instalador cria o diretório de aplicações', str_contains($installSource, 'data/apps'));

$builderSource = (string) file_get_contents($panelDir . '/src/Deploy/ComposeBuilder.php');

$assert('o gerador de YAML nunca emite env_file', !str_contains($builderSource, "'env_file'"));
$assert('o gerador de YAML nunca escreve env_file:', !str_contains($builderSource, "\n            \$lines[] = '    env_file:'"));
$assert('o gerador de YAML escreve os nomes no environment', str_contains($builderSource, "'      - ' . \$variable"));

echo "\nEsquema do banco\n";

$assert('a migração 4 foi aplicada', $database->schemaVersion() === 4, 'versão ' . $database->schemaVersion());

$tables = $database->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'app_variables'");

$assert('a tabela app_variables existe', count($tables) === 1);

echo "\n";

printf("  %d verificações, %d falhas\n", $checks, count($failures));

if ($failures !== []) {
    echo "\n  Falhas:\n";

    foreach ($failures as $failure) {
        printf("   - %s\n", $failure);
    }

    exit(1);
}

exit(0);

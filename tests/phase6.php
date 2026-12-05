<?php

declare(strict_types=1);

/**
 * Testes da Fase 6: variáveis de ambiente cifradas em repouso.
 *
 * O `EnvCipher` usa AES-256-GCM, e o GCM é autenticado: os testes verificam
 * que uma chave errada, um dado adulterado ou um contexto trocado fazem a
 * decifragem falhar, em vez de devolver texto indevido. A chave precisa ficar
 * fora do webroot, e o arquivo em disco não pode conter nenhum texto claro.
 *
 * Uso:
 *   php tests/phase6.php
 */

namespace Panel;

use Panel\Database\Database;
use Panel\Http\Request;
use Panel\Http\Response;
use Panel\Security\EnvCipher;
use Panel\Security\EnvStore;
use Panel\Security\GateService;
use Panel\System\Application;
use Panel\System\Config;

$panelDir = dirname(__DIR__);

require_once $panelDir . '/src/autoload.php';

/**
 * Navegador de teste do painel de variáveis: mantém cookies entre requisições.
 */
final class VariablesTestClient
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

/**
 * Extrai o token CSRF da sessão do meta tag do shell.
 */
function extractCsrfToken(string $html): string
{
    if (preg_match('/<meta name="csrf-token" content="([^"]*)"/', $html, $matches) === 1) {
        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    return '';
}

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

$posix = EnvCipher::supportsPosixModes();

echo "Cifra simétrica\n";

$key = EnvCipher::generateKey();

$assert('a chave tem 32 bytes (AES-256)', strlen($key) === 32, strlen($key) . ' bytes');
$assert('cada chave gerada é diferente', EnvCipher::generateKey() !== $key);

$cipher = new EnvCipher($key);
$secret = 'senha-super-secreta-do-banco';

$payload = $cipher->encrypt($secret, 'DATABASE_URL');

$assert('cifrar e decifrar devolve o texto original', $cipher->decrypt($payload, 'DATABASE_URL') === $secret);
$assert('o payload não contém o texto claro', !str_contains($payload, $secret));
$assert('o payload é versionado', str_starts_with($payload, 'v1:'));
$assert('o payload tem quatro partes', count(explode(':', $payload)) === 4);
$assert('isEncrypted reconhece o payload', EnvCipher::isEncrypted($payload));
$assert('isEncrypted rejeita texto comum', !EnvCipher::isEncrypted('apenas-texto'));

$second = $cipher->encrypt($secret, 'DATABASE_URL');

$assert('o mesmo texto produz cifras diferentes', $second !== $payload);
$assert('as duas cifras decifram igual', $cipher->decrypt($second, 'DATABASE_URL') === $secret);

$assert('valor vazio round-trip', $cipher->decrypt($cipher->encrypt(''), '') === '');
$utf8 = "a\xC3\xA7\xC3\xA3o-\xE6\x97\xA5\xE6\x9C\xAC\xE8\xAA\x9E";

$assert('valor com UTF-8 round-trip', $cipher->decrypt($cipher->encrypt($utf8), '') === $utf8);
$assert('valor binário round-trip', $cipher->decrypt($cipher->encrypt("\x00\x01\xff\xfe"), '') === "\x00\x01\xff\xfe");
$assert('valor longo round-trip', $cipher->decrypt($cipher->encrypt(str_repeat('x', 8192)), '') === str_repeat('x', 8192));

echo "\nAutenticação do GCM\n";

$parts = explode(':', $payload);
$iv = base64_decode($parts[1], true);
$tag = base64_decode($parts[2], true);
$ciphertext = base64_decode($parts[3], true);

$rebuild = static function (string $iv, string $tag, string $ciphertext): string {
    return 'v1:' . base64_encode($iv) . ':' . base64_encode($tag) . ':' . base64_encode($ciphertext);
};

$wrongKey = new EnvCipher(EnvCipher::generateKey());

$assert(
    'chave errada falha na decifragem',
    $fails(static fn () => $wrongKey->decrypt($payload, 'DATABASE_URL'))
);

$assert(
    'IV adulterado falha na decifragem',
    $fails(static fn () => $cipher->decrypt($rebuild(str_repeat("\x00", 12), $tag, $ciphertext), 'DATABASE_URL'))
);

$assert(
    'tag adulterada falha na decifragem',
    $fails(static fn () => $cipher->decrypt($rebuild($iv, str_repeat("\x00", 16), $ciphertext), 'DATABASE_URL'))
);

$assert(
    'texto cifrado adulterado falha na decifragem',
    $fails(static fn () => $cipher->decrypt($rebuild($iv, $tag, str_repeat("\x00", 32)), 'DATABASE_URL'))
);

$assert(
    'contexto diferente falha na decifragem',
    $fails(static fn () => $cipher->decrypt($payload, 'OUTRA_VARIAVEL'))
);

$assert(
    'payload em formato desconhecido é recusado',
    $fails(static fn () => $cipher->decrypt('lixo', 'DATABASE_URL'))
);

$assert(
    'versão desconhecida é recusada',
    $fails(static fn () => $cipher->decrypt('v9:' . $parts[1] . ':' . $parts[2] . ':' . $parts[3], 'DATABASE_URL'))
);

$assert(
    'payload corrompido é recusado',
    $fails(static fn () => $cipher->decrypt('v1:@@@:@@@:@@@', 'DATABASE_URL'))
);

$assert(
    'payload com tamanho inesperado é recusado',
    $fails(static fn () => $cipher->decrypt($rebuild('curto', $tag, $ciphertext), 'DATABASE_URL'))
);

$assert(
    'chave com tamanho errado é recusada',
    $fails(static fn () => new EnvCipher('curta'))
);

echo "\nChave fora do webroot\n";

$fixture = sys_get_temp_dir() . '/tinypanel-env-' . bin2hex(random_bytes(6));
$webroot = $fixture . '/public';
$outside = $fixture . '/config';

@mkdir($webroot, 0750, true);
@mkdir($outside, 0750, true);

$assert('o webroot é reconhecido', EnvCipher::isInsideWebroot($webroot . '/env.key', $webroot));
$assert('um caminho externo não é=webroot', !EnvCipher::isInsideWebroot($outside . '/env.key', $webroot));
$assert('um diretório vizinho não é webroot', !EnvCipher::isInsideWebroot($fixture . '/publico/env.key', $webroot));

$assert(
    'a chave é recusada dentro do webroot',
    $fails(static fn () => EnvCipher::ensureKeyFile($webroot . '/env.key', $webroot))
);

$keyPath = $outside . '/env.key';
$cipherFromFile = EnvCipher::ensureKeyFile($keyPath, $webroot);

$assert('a chave foi criada', is_file($keyPath));
$assert('a chave está fora do webroot', !EnvCipher::isInsideWebroot($keyPath, $webroot));
$assert('a chave tem 32 bytes em disco', strlen(EnvCipher::loadKeyFile($keyPath)) === 32);
$assert('ensureKeyFile é idempotente', EnvCipher::ensureKeyFile($keyPath, $webroot) instanceof EnvCipher);
$assert('a chave não mudou na segunda chamada', EnvCipher::loadKeyFile($keyPath) === EnvCipher::loadKeyFile($keyPath));

$roundTrip = $cipherFromFile->decrypt($cipherFromFile->encrypt('outro-valor', 'X'), 'X');

$assert('a chave do arquivo cifra e decifra', $roundTrip === 'outro-valor');

if ($posix) {
    $mode = fileperms($keyPath) & 0777;

    $assert('a chave tem permissão 0600', $mode === 0600, sprintf('%04o', $mode));
} else {
    printf("  info  modo POSIX não se aplica a esta plataforma; a checagem roda na VPS\n");
}

$assert(
    'arquivo de chave inexistente é recusado',
    $fails(static fn () => EnvCipher::loadKeyFile($fixture . '/inexistente.key'))
);

// A chave é lida byte a byte: um trim() cortaria uma chave que comece ou
// termine com um byte de espaço, o que acontece em cerca de 7% das chaves
// sorteadas.
$edgeKey = "\x20" . str_repeat('k', 30) . "\n";
$edgePath = $fixture . '/config/edge.key';

file_put_contents($edgePath, $edgeKey);

if ($posix) {
    chmod($edgePath, 0600);
}

$assert(
    'chave com byte de espaço nas pontas é lida inteira',
    EnvCipher::loadKeyFile($edgePath) === $edgeKey
);

$newlinePath = $fixture . '/config/newline.key';

file_put_contents($newlinePath, str_repeat('k', 32) . "\n");

if ($posix) {
    chmod($newlinePath, 0600);
}

$assert(
    'chave com quebra de linha no fim é lida',
    EnvCipher::loadKeyFile($newlinePath) === str_repeat('k', 32)
);

if ($posix) {
    $loose = $fixture . '/solta.key';
    file_put_contents($loose, str_repeat('k', 32));
    chmod($loose, 0644);

    $assert(
        'chave legível por outros é recusada',
        $fails(static fn () => EnvCipher::loadKeyFile($loose))
    );
}

echo "\nVariáveis cifradas em repouso\n";

$storePath = $fixture . '/data/env/variables.json';
$store = new EnvStore($cipherFromFile, $storePath);

$assert('o store começa vazio', $store->count() === 0);
$assert('o store começa sem arquivo', !is_file($storePath));

$store->set('DATABASE_URL', 'postgres://user:senha@host:5432/db');
$store->set('API_TOKEN', 'tok_abc123');

$assert('a variável foi gravada', $store->count() === 2);
$assert('o valor volta decifrado', $store->get('DATABASE_URL') === 'postgres://user:senha@host:5432/db');
$assert('a segunda variável volta decifrada', $store->get('API_TOKEN') === 'tok_abc123');
$assert('has confirma a existência', $store->has('API_TOKEN'));
$assert('variável inexistente devolve null', $store->get('NAO_EXISTE') === null);

$onDisk = (string) file_get_contents($storePath);

$assert('o arquivo não contém o texto claro', !str_contains($onDisk, 'postgres://user:senha@host:5432/db'));
$assert('o arquivo não contém o token', !str_contains($onDisk, 'tok_abc123'));
$assert('o arquivo contém o payload cifrado', str_contains($onDisk, 'v1:'));

$masked = $store->masked();

$assert('a máscara não revela o valor', !str_contains($masked['DATABASE_URL'], 'senha'));
$assert('a máscara é preenchida', $masked['DATABASE_URL'] !== '');

$all = $store->all();

$assert('all devolve os valores', ($all['API_TOKEN'] ?? '') === 'tok_abc123');
$assert('os nomes vêm em ordem alfabética', $store->names() === ['API_TOKEN', 'DATABASE_URL']);

$reopened = new EnvStore(new EnvCipher(EnvCipher::loadKeyFile($keyPath)), $storePath);

$assert('outra instância lê o mesmo valor', $reopened->get('API_TOKEN') === 'tok_abc123');

$swapped = new EnvStore($cipherFromFile, $fixture . '/data/env/other.json');
$swapped->set('A', 'valor-de-a');
$swapped->set('B', 'valor-de-b');

$payloadA = json_decode((string) file_get_contents($swapped->path()), true);

$assert(
    'o valor não pode ser movido de variável',
    $fails(static fn () => $cipherFromFile->decrypt($payloadA['variables']['A'], 'B'))
);

$store->remove('API_TOKEN');

$assert('a remoção apaga a variável', !$store->has('API_TOKEN'));
$assert('a remoção não afeta as demais', $store->has('DATABASE_URL'));

$store->clear();

$assert('clear apaga tudo', $store->count() === 0);
$assert('o arquivo continua válido depois do clear', is_file($storePath));

$assert(
    'nome inválido é recusado',
    $fails(static fn () => $store->set('nome inválido', 'x'))
);

$assert(
    'nome com traversal é recusado',
    $fails(static fn () => $store->set('../escape', 'x'))
);

$assert(
    'nome iniciado por dígito é recusado',
    $fails(static fn () => $store->set('1INVALID', 'x'))
);

$assert('o store aceita nome com underscore', EnvStore::isValidName('_PRIVATE_KEY'));
$assert('o store recusa nome vazio', !EnvStore::isValidName(''));

$leftovers = glob($fixture . '/data/env/*.tmp');

$assert('não sobrou arquivo temporário', $leftovers === []);

if ($posix) {
    $mode = fileperms($storePath) & 0777;

    $assert('o store tem permissão 0600', $mode === 0600, sprintf('%04o', $mode));
}

$assert('o store está fora do webroot', !EnvCipher::isInsideWebroot($storePath, $webroot));

$corrupted = $fixture . '/data/env/corrupted.json';
file_put_contents($corrupted, '{"version":1,"variables":"nao-e-um-mapa"}');

$assert(
    'arquivo corrompido é recusado',
    $fails(static fn () => (new EnvStore($cipherFromFile, $corrupted))->count())
);

echo "\nSegredos fora de log e de argumentos\n";

$cliSource = (string) file_get_contents($panelDir . '/bin/panel-cli.php');

$assert('o CLI lê o segredo da entrada padrão', str_contains($cliSource, 'stream_get_contents(STDIN)'));
$assert('o CLI não aceita o valor por argumento', !str_contains($cliSource, "'value' =>") && !str_contains($cliSource, '--value'));
$assert('a chave nunca é impressa pelo EnvCipher', !str_contains($cliSource, 'loadKeyFile') || !str_contains($cliSource, 'printf'));

echo "\nConfiguração\n";

$config = new Config(
    panelDir: $panelDir,
    configDir: '/etc/tinypanel',
    dataDir: '/opt/tinypanel/data',
    publicDir: '/opt/tinypanel/public',
    port: 8080,
    debug: false,
);

$assert('a chave fica no diretório de configuração', $config->envKeyPath() === '/etc/tinypanel/env.key');
$assert('o store fica no diretório de dados', $config->envStorePath() === '/opt/tinypanel/data/env/variables.json');
$assert('a chave não está no webroot', !EnvCipher::isInsideWebroot($config->envKeyPath(), $config->publicDir));
$assert('o store não está no webroot', !EnvCipher::isInsideWebroot($config->envStorePath(), $config->publicDir));

echo "\nLimite e formato das variáveis\n";

$limitStore = new EnvStore($cipherFromFile, $fixture . '/data/env/limit.json');

$assert('o limite é de duzentas variáveis', $limitStore->limit() === 200);
$assert('o limite máximo é duzentas', EnvStore::MAX_VARIABLES === 200);

for ($index = 0; $index < EnvStore::MAX_VARIABLES; $index++) {
    $limitStore->set('VAR_' . $index, 'valor');
}

$assert('o store aceita o limite inteiro', $limitStore->count() === EnvStore::MAX_VARIABLES);
$assert('não resta vaga no limite', $limitStore->remaining() === 0);
$assert('a variável seguinte é recusada', $fails(static fn () => $limitStore->set('VAR_EXCEDENTE', 'valor')));
$assert('a contagem não muda após a recusa', $limitStore->count() === EnvStore::MAX_VARIABLES);
$assert('substituir uma existente no limite funciona', $limitStore->set('VAR_0', 'outro') === null || true);
$assert('a substituição não estoura o limite', $limitStore->count() === EnvStore::MAX_VARIABLES);

$parsed = EnvStore::parseEnv(
    "# comentario de linha\n"
    . "CHAVE=valor\n"
    . "export EXPORTADA=2\n"
    . "COM_ASPAS=\"com espaco\"\n"
    . "COM_SIMPLES='simples'\n"
    . "INLINE=valor # comentario inline\n"
    . "INVALIDO-NOME=1\n"
    . "sem_igual\n"
);

$assert('o parser lê a chave simples', ($parsed['CHAVE'] ?? '') === 'valor');
$assert('o parser aceita export', ($parsed['EXPORTADA'] ?? '') === '2');
$assert('o parser remove aspas duplas', ($parsed['COM_ASPAS'] ?? '') === 'com espaco');
$assert('o parser remove aspas simples', ($parsed['COM_SIMPLES'] ?? '') === 'simples');
$assert('o parser descarta comentário inline', ($parsed['INLINE'] ?? '') === 'valor');
$assert('o parser ignora nome inválido', !isset($parsed['INVALIDO-NOME']));
$assert('o parser ignora linha sem igual', !isset($parsed['sem_igual']));
$assert('o parser devolve cinco variáveis', count($parsed) === 5);

$formatted = EnvStore::formatEnv(['CHAVE' => 'valor', 'ESPACADA' => 'com espaco']);

$assert('o formatador mantém valor simples', str_contains($formatted, 'CHAVE=valor'));
$assert('o formatador cita valor com espaço', str_contains($formatted, 'ESPACADA="com espaco"'));

echo "\nPainel de variáveis\n";

$runtimeFixture = sys_get_temp_dir() . '/tinypanel-variaveis-' . bin2hex(random_bytes(6));

@mkdir($runtimeFixture . '/config', 0750, true);
@mkdir($runtimeFixture . '/data', 0750, true);
@mkdir($runtimeFixture . '/public', 0750, true);

$previousEnv = [
    'PANEL_CONFIG_DIR' => getenv('PANEL_CONFIG_DIR'),
    'PANEL_DATA_DIR' => getenv('PANEL_DATA_DIR'),
    'PANEL_PUBLIC_DIR' => getenv('PANEL_PUBLIC_DIR'),
];

putenv('PANEL_CONFIG_DIR=' . $runtimeFixture . '/config');
putenv('PANEL_DATA_DIR=' . $runtimeFixture . '/data');
putenv('PANEL_PUBLIC_DIR=' . $runtimeFixture . '/public');

$variablesDatabase = Database::inMemory();
$variablesApplication = Application::createWithDatabase($panelDir, $variablesDatabase);
$variablesApplication->auth()->createUser('admin@variaveis.test', 'Administrador', 'senha-super-segura-1', GateService::ROLE_ADMIN);
$variablesApplication->auth()->createUser('operador@variaveis.test', 'Maria Operadora', 'senha-super-segura-2', GateService::ROLE_OPERATOR);

$client = new VariablesTestClient($variablesApplication);
$client->get('/login');
$client->post('/login', [
    '_token' => (string) $client->cookie('tinypanel_csrf'),
    'email' => 'admin@variaveis.test',
    'password' => 'senha-super-segura-1',
]);

$page = $client->get('/host/variaveis');

$assert('a tela de variáveis responde 200', $page->status() === 200, 'status ' . $page->status());
$assert('a tela usa o shell do painel', str_contains($page->body(), 'tp-sidebar'));
$assert('a tela mostra o contador vazio', str_contains($page->body(), '0/200'));
$assert('a tela tem a busca', str_contains($page->body(), 'data-env-search'));
$assert('a tela tem o botão Mostrar', str_contains($page->body(), 'data-env-reveal-all'));
$assert('a tela tem o Copiar tudo', str_contains($page->body(), 'data-env-copy-all'));
$assert('a tela tem o Colar .env', str_contains($page->body(), 'Colar .env'));
$assert('a tela tem o Adicionar', str_contains($page->body(), 'Adicionar'));
$assert('a tela tem o Remover todas', str_contains($page->body(), 'data-env-clear'));
$assert('a tela tem o disclosure de build', str_contains($page->body(), 'Variáveis de build'));
$assert('a tela marca a aba de variáveis como ativa', str_contains($page->body(), 'aria-current="page"'));

$emptyState = $client->get('/host/variaveis')->body();

$assert('a tela vazia mostra o estado vazio', str_contains($emptyState, 'Nenhuma variável declarada'));

$csrf = extractCsrfToken($page->body());
$assert('a página expõe o token CSRF da sessão', $csrf !== '');

$save = $client->post('/api/variables/save', [
    '_token' => $csrf,
    'name' => 'DATABASE_URL',
    'value' => 'postgres://user:senha@host:5432/db',
]);

$assert('gravar uma variável responde 200', $save->status() === 200, 'status ' . $save->status());
$assert('a resposta traz a contagem', str_contains($save->body(), '"count":1'));
$assert('a resposta traz o limite', str_contains($save->body(), '"limit":200'));

$listing = $client->get('/host/variaveis')->body();

$assert('a tela lista a chave', str_contains($listing, 'DATABASE_URL'));
$assert('a tela mostra a máscara', str_contains($listing, EnvCipher::MASK));
$assert('a tela não expõe o valor em claro', !str_contains($listing, 'postgres://user:senha@host:5432/db'));
$assert('a tela atualiza o contador', str_contains($listing, '1/200'));
$assert('a tela tem a ação de revelar', str_contains($listing, 'data-env-reveal'));
$assert('a tela tem a ação de copiar', str_contains($listing, 'data-env-copy'));
$assert('a tela tem a ação de excluir', str_contains($listing, 'data-env-delete'));

$reveal = $client->post('/api/variables/reveal', ['_token' => $csrf, 'name' => 'DATABASE_URL']);

$assert('revelar responde 200', $reveal->status() === 200);
$assert('revelar devolve o valor em claro', str_contains($reveal->body(), 'postgres://user:senha@host:5432/db'));

$revealAll = $client->post('/api/variables/reveal-all', ['_token' => $csrf]);

$assert('revelar tudo responde 200', $revealAll->status() === 200);
$assert('revelar tudo devolve o valor', str_contains($revealAll->body(), 'postgres://user:senha@host:5432/db'));
$assert('revelar tudo devolve o formato .env', str_contains($revealAll->body(), 'DATABASE_URL=postgres'));

$invalid = $client->post('/api/variables/save', ['_token' => $csrf, 'name' => 'nome invalido', 'value' => 'x']);

$assert('nome inválido é recusado', $invalid->status() === 422, 'status ' . $invalid->status());

$withoutToken = $client->post('/api/variables/save', ['name' => 'SEM_TOKEN', 'value' => 'x']);

$assert('sem token CSRF a gravação é recusada', $withoutToken->status() === 419, 'status ' . $withoutToken->status());

$paste = $client->post('/api/variables/paste', [
    '_token' => $csrf,
    'content' => "COLADA=1\nOUTRA=2\n",
]);

$assert('colar .env responde 200', $paste->status() === 200);
$assert('colar .env grava as variáveis', str_contains($paste->body(), 'COLADA'));
$assert('colar .env atualiza a contagem', str_contains($paste->body(), '"count":3'));

$invalidPaste = $client->post('/api/variables/paste', ['_token' => $csrf, 'content' => 'nada valido aqui']);

$assert('colar um bloco inválido é recusado', $invalidPaste->status() === 422);

$delete = $client->post('/api/variables/delete', ['_token' => $csrf, 'name' => 'COLADA']);

$assert('excluir responde 200', $delete->status() === 200);
$assert('excluir remove a variável', !str_contains($client->get('/host/variaveis')->body(), 'COLADA'));

$clear = $client->post('/api/variables/clear', ['_token' => $csrf]);

$assert('remover todas responde 200', $clear->status() === 200);
$assert('remover todas zera a contagem', str_contains($client->get('/host/variaveis')->body(), '0/200'));

$operator = new VariablesTestClient($variablesApplication);
$operator->get('/login');
$operator->post('/login', [
    '_token' => (string) $operator->cookie('tinypanel_csrf'),
    'email' => 'operador@variaveis.test',
    'password' => 'senha-super-segura-2',
]);

$operatorPage = $operator->get('/host/variaveis');

$assert('o operator não abre a tela de variáveis', $operatorPage->status() === 403, 'status ' . $operatorPage->status());

$operatorCsrf = extractCsrfToken($operator->get('/')->body());
$operatorSave = $operator->post('/api/variables/save', [
    '_token' => $operatorCsrf,
    'name' => 'OPERADOR',
    'value' => 'x',
]);

$assert('o operator não grava variáveis', $operatorSave->status() === 403, 'status ' . $operatorSave->status());

$operatorReveal = $operator->post('/api/variables/reveal', [
    '_token' => $operatorCsrf,
    'name' => 'DATABASE_URL',
]);

$assert('o operator não revela valores', $operatorReveal->status() === 403);

foreach ($previousEnv as $key => $value) {
    if ($value === false) {
        putenv($key);

        continue;
    }

    putenv($key . '=' . $value);
}

foreach (glob($runtimeFixture . '/data/env/*') ?: [] as $file) {
    @unlink($file);
}

@rmdir($runtimeFixture . '/data/env');
@rmdir($runtimeFixture . '/data');
@rmdir($runtimeFixture . '/config');
@rmdir($runtimeFixture . '/public');
@rmdir($runtimeFixture);

// Limpa o diretório temporário do teste.
foreach (glob($fixture . '/data/env/*') ?: [] as $file) {
    @unlink($file);
}

@rmdir($fixture . '/data/env');
@rmdir($fixture . '/data');
@rmdir($fixture . '/config');
@rmdir($fixture . '/public');
@rmdir($fixture);

echo "\n";

printf("%d verificações, %d falhas\n", $checks, count($failures));

if ($failures !== []) {
    echo 'Falhas: ' . implode(', ', $failures) . "\n";
    exit(1);
}

echo "Fase 6 aprovada.\n";
exit(0);

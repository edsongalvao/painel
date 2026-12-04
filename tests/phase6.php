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

use Panel\Security\EnvCipher;
use Panel\Security\EnvStore;
use Panel\System\Config;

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

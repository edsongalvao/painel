<?php

declare(strict_types=1);

/**
 * CLI do TinyPanel.
 *
 * Executa fora do ciclo de vida web, com a mesma versão de PHP do runtime.
 *
 * Uso:
 *   php bin/panel-cli.php <comando> [opções]
 *
 * Comandos:
 *   migrate                 aplica as migrações do banco
 *   user:create             cria um usuário
 *   user:list               lista os usuários
 *   user:password           troca a senha de um usuário
 *   session:revoke          revoga as sessões de um usuário ou todas
 *   audit:list              mostra as últimas entradas de auditoria
 *   proxy:init              escreve a configuração inicial do proxy gerenciado
 */

namespace Panel;

use Panel\Proxy\ManagedCaddyfile;
use Panel\Security\EnvCipher;
use Panel\Security\EnvStore;
use Panel\Security\GateService;
use Panel\Support\Failure;
use Panel\System\Application;

$panelDir = dirname(__DIR__);

/** @var Application $application */
$application = require $panelDir . '/src/bootstrap.php';

$command = $argv[1] ?? '';
$options = parseOptions(array_slice($argv, 2));

$fail = static function (string $message): never {
    // A mensagem exibida é higienizada: a saída do CLI sai do painel e
    // pode acabar colada em um chamado ou em um log de pipeline.
    fwrite(STDERR, 'Erro: ' . Failure::message($message) . PHP_EOL);

    exit(1);
};

// Nenhuma falha sai do CLI com stack trace: o detalhe vai para o log do
// servidor e o terminal recebe a mensagem higienizada.
set_exception_handler(static function (\Throwable $exception): void {
    fwrite(STDERR, 'Erro: ' . Failure::report($exception, 'CLI') . PHP_EOL);

    exit(1);
});

$generatePassword = static function (): string {
    // random_bytes: o modo Worker não reinicializa os geradores legados.
    $alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $password = '';

    for ($i = 0; $i < 24; $i++) {
        $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }

    return $password;
};

switch ($command) {
    case 'migrate':
        $application->database()->migrate();
        printf("Banco migrado (versão do esquema: %d).\n", $application->database()->schemaVersion());
        break;

    case 'user:create':
        $email = (string) ($options['email'] ?? '');
        $name = (string) ($options['name'] ?? '');
        $role = (string) ($options['role'] ?? GateService::ROLE_ADMIN);
        $password = (string) ($options['password'] ?? '');

        if ($email === '' || $name === '') {
            $fail('user:create exige --email e --name.');
        }

        $generated = $password === '';

        if ($generated) {
            $password = $generatePassword();
        }

        try {
            $user = $application->auth()->createUser($email, $name, $password, $role);
        } catch (\Throwable $exception) {
            $fail(Failure::report($exception, 'CLI: user:create'));
        }

        printf("Usuário criado: %s (%s) — papel %s\n", $user['email'], $user['name'], $user['role']);

        if ($generated) {
            printf("Senha gerada: %s\n", $password);
            printf("Anote a senha: ela não é exibida novamente.\n");
        }

        break;

    case 'user:list':
        foreach ($application->auth()->listUsers() as $user) {
            printf(
                "#%-4d %-28s %-10s criado em %s\n",
                (int) $user['id'],
                (string) $user['email'],
                (string) $user['role'],
                (string) $user['created_at']
            );
        }

        break;

    case 'user:password':
        $email = (string) ($options['email'] ?? '');
        $password = (string) ($options['password'] ?? '');
        $generated = $password === '';

        if ($email === '') {
            $fail('user:password exige --email.');
        }

        $user = $application->auth()->findByEmail($email);

        if ($user === null) {
            $fail('usuário não encontrado: ' . $email);
        }

        if ($generated) {
            $password = $generatePassword();
        }

        try {
            $application->auth()->updatePassword((int) $user['id'], $password, 'cli');
        } catch (\Throwable $exception) {
            $fail(Failure::report($exception, 'CLI: user:password'));
        }

        printf("Senha alterada para %s. As sessões existentes foram encerradas.\n", $email);

        if ($generated) {
            printf("Senha gerada: %s\n", $password);
        }

        break;

    case 'session:revoke':
        $email = (string) ($options['email'] ?? '');

        if ($email === '') {
            $revoked = $application->database()->execute('DELETE FROM sessions')->rowCount();
            printf("%d sessões encerradas.\n", $revoked);

            break;
        }

        $user = $application->auth()->findByEmail($email);

        if ($user === null) {
            $fail('usuário não encontrado: ' . $email);
        }

        $revoked = $application->database()->execute(
            'DELETE FROM sessions WHERE user_id = :user_id',
            ['user_id' => (int) $user['id']]
        )->rowCount();

        printf("%d sessões encerradas para %s.\n", $revoked, $email);

        break;

    case 'audit:list':
        $limit = (int) ($options['limit'] ?? '25');

        foreach ($application->auditLogger()->recent($limit) as $entry) {
            printf(
                "%s  %-22s %-24s %s\n",
                (string) $entry['created_at'],
                (string) $entry['action'],
                (string) ($entry['target'] ?? '-'),
                (string) ($entry['user_email'] ?? 'anônimo')
            );
        }

        break;

    case 'env:list':
        $store = $application->envStore();

        foreach ($store->masked() as $name => $masked) {
            printf("%-32s %s\n", $name, $masked);
        }

        printf("%d variável(is) cifrada(s) em %s\n", $store->count(), $store->path());

        break;

    case 'env:set':
        $name = (string) ($options['name'] ?? '');

        if ($name === '') {
            $fail('env:set exige --name.');
        }

        if (!EnvStore::isValidName($name)) {
            $fail('nome de variável inválido: ' . $name);
        }

        // O valor vem da entrada padrão, nunca dos argumentos: um segredo em
        // argv aparece na lista de processos do host.
        $value = readSecretFromStdin($name);

        try {
            $application->envStore()->set($name, $value);
        } catch (\Throwable $exception) {
            $fail(Failure::report($exception, 'CLI: env:set'));
        }

        printf("Variável %s gravada cifrada (AES-256-GCM).\n", $name);

        break;

    case 'env:get':
        $name = (string) ($options['name'] ?? '');

        if ($name === '') {
            $fail('env:get exige --name.');
        }

        $store = $application->envStore();

        if (!$store->has($name)) {
            $fail('variável não encontrada: ' . $name);
        }

        if (($options['reveal'] ?? '') === '1') {
            printf("%s\n", (string) $store->get($name));

            break;
        }

        printf("%s = %s\n", $name, EnvCipher::mask($name));

        break;

    case 'env:remove':
        $name = (string) ($options['name'] ?? '');

        if ($name === '') {
            $fail('env:remove exige --name.');
        }

        $application->envStore()->remove($name);

        printf("Variável %s removida.\n", $name);

        break;

    case 'env:key':
        $keyPath = $application->config()->envKeyPath();
        $mode = is_file($keyPath) ? (fileperms($keyPath) & 0777) : 0;

        printf("chave:  %s\n", $keyPath);
        printf("modo:   %04o\n", $mode);
        printf("dados:  %s\n", $application->config()->envStorePath());

        break;

    case 'proxy:init':
        $caddyfile = new ManagedCaddyfile(
            $application->config()->proxyCaddyfilePath(),
            $application->config()->proxyStorageRoot(),
            $application->config()->proxyAdminAddress(),
            $application->config()->acmeEmail(),
        );

        try {
            // Os sites publicados são a fonte da verdade: o arquivo é
            // reescrito com eles. Uma lista vazia tiraria do ar os domínios
            // que o painel já publicou — e a reexecução do instalador é
            // justamente o caminho de atualização de uma instalação viva.
            $caddyfile->write($application->proxyService()->sites());
        } catch (\Throwable $exception) {
            $fail(Failure::report($exception, 'CLI: proxy:init'));
        }

        printf("Configuração do proxy gerenciado pronta em %s.\n", $caddyfile->path());

        break;

    case '':
    case '-h':
    case '--help':
    case 'help':
        fwrite(STDOUT, <<<TXT
        Uso: panel-cli.php <comando> [opções]

          migrate
          user:create --email=... --name=... [--role=admin|operator] [--password=...]
          user:list
          user:password --email=... [--password=...]
          session:revoke [--email=...]
          audit:list [--limit=25]
          proxy:init
          env:list
          env:set --name=NOME          (o valor é lido da entrada padrão)
          env:get --name=NOME [--reveal]
          env:remove --name=NOME
          env:key

        TXT);

        break;

    default:
        $fail('comando desconhecido: ' . $command);
}

/**
 * @param list<string> $arguments
 *
 * @return array<string, string>
 */
function parseOptions(array $arguments): array
{
    $options = [];

    foreach ($arguments as $argument) {
        if (!str_starts_with($argument, '--')) {
            continue;
        }

        $argument = substr($argument, 2);
        $parts = explode('=', $argument, 2);
        $options[$parts[0]] = $parts[1] ?? '1';
    }

    return $options;
}

/**
 * Lê um segredo da entrada padrão, sem eco no terminal.
 *
 * O valor nunca vem dos argumentos do processo: em argv ele apareceria na
 * listagem de processos do host, legível por qualquer usuário da máquina.
 */
function readSecretFromStdin(string $name): string
{
    $interactive = function_exists('stream_isatty') && @stream_isatty(STDIN);

    if ($interactive) {
        fwrite(STDOUT, sprintf('Valor de %s (não será exibido): ', $name));

        if (function_exists('shell_exec')) {
            @shell_exec('stty -echo 2>/dev/null');
        }
    }

    $value = stream_get_contents(STDIN);

    if ($interactive) {
        if (function_exists('shell_exec')) {
            @shell_exec('stty echo 2>/dev/null');
        }

        fwrite(STDOUT, PHP_EOL);
    }

    return rtrim($value, "\r\n");
}

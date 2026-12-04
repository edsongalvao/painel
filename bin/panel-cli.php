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
 */

namespace Panel;

use Panel\Security\GateService;
use Panel\System\Application;

$panelDir = dirname(__DIR__);

/** @var Application $application */
$application = require $panelDir . '/src/bootstrap.php';

$command = $argv[1] ?? '';
$options = parseOptions(array_slice($argv, 2));

$fail = static function (string $message): never {
    fwrite(STDERR, 'Erro: ' . $message . PHP_EOL);

    exit(1);
};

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
            $fail($exception->getMessage());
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
            $fail($exception->getMessage());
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

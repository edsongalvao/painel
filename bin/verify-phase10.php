<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

final class ConsoleVerifyConnection implements \Ratchet\ConnectionInterface
{
    public array $messages = [];
    public bool $closed = false;

    public function send($data)
    {
        $this->messages[] = $data;
        return $this;
    }

    public function close()
    {
        $this->closed = true;
    }
}

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$databasePath = sys_get_temp_dir() . '/vps-panel-phase10-' . bin2hex(random_bytes(6)) . '.sqlite';
$database = new \Panel\Database\Database($databasePath);
$database->migrate();
$now = gmdate('Y-m-d\TH:i:s\Z');
$sessionId = str_repeat('a', 64);
$password = 'console-test-password-2026';
$passwordHash = password_hash($password, PASSWORD_DEFAULT);
$insertUser = $database->pdo()->prepare(
    'INSERT INTO users (email, password_hash, role, is_active, created_at, updated_at)
     VALUES (:email, :password_hash, :role, 1, :created_at, :updated_at)'
);
$insertUser->execute([
    'email' => 'admin@example.test',
    'password_hash' => $passwordHash,
    'role' => 'admin',
    'created_at' => $now,
    'updated_at' => $now,
]);
$adminId = (int) $database->pdo()->lastInsertId();
$insertSession = $database->pdo()->prepare(
    'INSERT INTO sessions (id, user_id, csrf_token, expires_at, created_at, updated_at)
     VALUES (:id, :user_id, :csrf_token, :expires_at, :created_at, :updated_at)'
);
$insertSession->execute([
    'id' => $sessionId,
    'user_id' => $adminId,
    'csrf_token' => str_repeat('b', 64),
    'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
    'created_at' => $now,
    'updated_at' => $now,
]);
$insertUser->execute([
    'email' => 'operator@example.test',
    'password_hash' => $passwordHash,
    'role' => 'operator',
    'created_at' => $now,
    'updated_at' => $now,
]);
$operatorId = (int) $database->pdo()->lastInsertId();
$operatorSessionId = str_repeat('c', 64);
$insertSession->execute([
    'id' => $operatorSessionId,
    'user_id' => $operatorId,
    'csrf_token' => str_repeat('d', 64),
    'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
    'created_at' => $now,
    'updated_at' => $now,
]);

$commandRunner = new \Panel\Console\CommandRunner();
$help = $commandRunner->run('help');
$assert(str_contains($help['output'], 'docker ps'), 'A lista de comandos não foi exibida.');
try {
    $commandRunner->run('docker ps; whoami');
    throw new RuntimeException('Comando arbitrário foi aceito.');
} catch (InvalidArgumentException $exception) {
    if ($exception->getMessage() !== 'Comando não permitido. Use help para ver a lista.') {
        throw $exception;
    }
}

$app = new \Panel\Console\WebSocketApp(
    $database,
    new \Panel\Audit\AuditLogger($database),
    $commandRunner
);
$request = static function (string $origin, string $cookie) {
    return new \GuzzleHttp\Psr7\ServerRequest(
        'GET',
        'http://panel.local:8080/console/ws',
        [
            'Host' => 'panel.local:8080',
            'Origin' => $origin,
            'X-Forwarded-Proto' => 'http',
            'Cookie' => $cookie,
        ]
    );
};

$wrongOrigin = new ConsoleVerifyConnection();
$app->onOpen($wrongOrigin, $request('http://attacker.example', 'panel_session=' . $sessionId));
$assert($wrongOrigin->closed, 'Origin externa foi aceita.');

$duplicateCookie = new ConsoleVerifyConnection();
$app->onOpen(
    $duplicateCookie,
    $request('http://panel.local:8080', 'panel_session=' . $sessionId . '; panel_session=' . $sessionId)
);
$assert($duplicateCookie->closed, 'Cookie de sessão duplicado foi aceito.');

$wrongScheme = new ConsoleVerifyConnection();
$app->onOpen($wrongScheme, $request('https://panel.local:8080', 'panel_session=' . $sessionId));
$assert($wrongScheme->closed, 'Origin com esquema incompatível foi aceito.');

$operatorConnection = new ConsoleVerifyConnection();
$app->onOpen($operatorConnection, $request('http://panel.local:8080', 'panel_session=' . $operatorSessionId));
$assert($operatorConnection->closed, 'Usuário operator recebeu acesso ao console.');

$connection = new ConsoleVerifyConnection();
$app->onOpen($connection, $request('http://panel.local:8080', 'panel_session=' . $sessionId));
$assert(!$connection->closed, 'Sessão admin válida foi recusada.');
$app->onMessage($connection, json_encode(['type' => 'reauth', 'password' => $password], JSON_THROW_ON_ERROR));
$messages = array_map(static fn (string $message): array => json_decode($message, true, 8, JSON_THROW_ON_ERROR), $connection->messages);
$assert(in_array('ready', array_column($messages, 'type'), true), 'Reautenticação admin falhou.');

$app->onMessage($connection, json_encode(['type' => 'input', 'data' => "help\r"], JSON_THROW_ON_ERROR));
$app->onMessage($connection, json_encode(['type' => 'input', 'data' => "docker ps; whoami\r"], JSON_THROW_ON_ERROR));
$messages = array_map(static fn (string $message): array => json_decode($message, true, 8, JSON_THROW_ON_ERROR), $connection->messages);
$assert(
    count(array_filter($messages, static fn (array $message): bool => ($message['type'] ?? '') === 'output' && str_contains($message['data'] ?? '', 'Comando não permitido'))) === 1,
    'Comando fora da lista não foi rejeitado.'
);
$app->onClose($connection);

$rateLimitSessionId = str_repeat('e', 64);
$insertSession->execute([
    'id' => $rateLimitSessionId,
    'user_id' => $adminId,
    'csrf_token' => str_repeat('f', 64),
    'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
    'created_at' => $now,
    'updated_at' => $now,
]);
for ($attempt = 1; $attempt <= 5; $attempt++) {
    $failedConnection = new ConsoleVerifyConnection();
    $app->onOpen($failedConnection, $request('http://panel.local:8080', 'panel_session=' . $rateLimitSessionId));
    $app->onMessage($failedConnection, json_encode(['type' => 'reauth', 'password' => 'incorrect'], JSON_THROW_ON_ERROR));
    $assert($failedConnection->closed === ($attempt === 5), 'Limite de reautenticação não persistiu entre conexões.');
    $app->onClose($failedConnection);
}
$rateLimitedConnection = new ConsoleVerifyConnection();
$app->onOpen($rateLimitedConnection, $request('http://panel.local:8080', 'panel_session=' . $rateLimitSessionId));
$app->onMessage($rateLimitedConnection, json_encode(['type' => 'reauth', 'password' => $password], JSON_THROW_ON_ERROR));
$assert($rateLimitedConnection->closed, 'Limite de tentativas foi contornado por nova conexão.');

$logoutConnection = new ConsoleVerifyConnection();
$app->onOpen($logoutConnection, $request('http://panel.local:8080', 'panel_session=' . $sessionId));
$app->onMessage($logoutConnection, json_encode(['type' => 'reauth', 'password' => $password], JSON_THROW_ON_ERROR));
$database->pdo()->prepare('DELETE FROM sessions WHERE id = :id')->execute(['id' => $sessionId]);
$app->expireConnections();
$assert($logoutConnection->closed, 'Logout não encerrou o WebSocket ativo.');
$app->onClose($logoutConnection);

$timeoutSessionId = str_repeat('9', 64);
$insertSession->execute([
    'id' => $timeoutSessionId,
    'user_id' => $adminId,
    'csrf_token' => str_repeat('8', 64),
    'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
    'created_at' => $now,
    'updated_at' => $now,
]);
$timeoutConnection = new ConsoleVerifyConnection();
$app->onOpen($timeoutConnection, $request('http://panel.local:8080', 'panel_session=' . $timeoutSessionId));
$app->onMessage($timeoutConnection, json_encode(['type' => 'reauth', 'password' => $password], JSON_THROW_ON_ERROR));
$app->expireConnections(time() + 900);
$assert($timeoutConnection->closed, 'Timeout de 15 minutos não encerrou conexão ociosa.');
$app->onClose($timeoutConnection);

$auditActions = $database->pdo()->query(
    "SELECT action FROM audit_logs WHERE user_id = {$adminId} ORDER BY id"
)->fetchAll(PDO::FETCH_COLUMN);
$assert(in_array('console.start', $auditActions, true), 'Início do console não foi auditado.');
$assert(in_array('console.command', $auditActions, true), 'Comando permitido não foi auditado.');
$assert(in_array('console.command_rejected', $auditActions, true), 'Comando rejeitado não foi auditado.');
$assert(in_array('console.end', $auditActions, true), 'Fim do console não foi auditado.');

@unlink($databasePath);
@unlink($databasePath . '-wal');
@unlink($databasePath . '-shm');

echo "Fase 10: verificação concluída\n";

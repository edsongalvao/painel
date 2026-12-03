<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$databasePath = sys_get_temp_dir() . '/vps-panel-phase2-' . bin2hex(random_bytes(8)) . '.sqlite';
$database = new \Panel\Database\Database($databasePath);
$database->migrate();

$auth = new \Panel\Auth\AuthService($database);
$audit = new \Panel\Audit\AuditLogger($database);
$gate = new \Panel\Security\GateService();

if ($auth->hasUsers()) {
    throw new RuntimeException('Banco temporário não deveria iniciar com usuários.');
}

$admin = $auth->createAdmin('admin@example.com', 'senha-segura-123');
if (($admin['role'] ?? null) !== 'admin') {
    throw new RuntimeException('Conta administrativa não foi criada corretamente.');
}
try {
    $auth->createUser('long-password@example.com', str_repeat('p', 73), 'operator');
    throw new RuntimeException('Senha além do limite bcrypt foi aceita.');
} catch (InvalidArgumentException $exception) {
    if ($exception->getMessage() === 'Senha além do limite bcrypt foi aceita.') {
        throw $exception;
    }
}

$loggedIn = $auth->login('admin@example.com', 'senha-segura-123');
if ($loggedIn === null) {
    throw new RuntimeException('Login válido foi rejeitado.');
}

if (!$gate->allows($loggedIn, 'console.access')) {
    throw new RuntimeException('Admin deveria ter acesso ao console.');
}

$operator = [
    'id' => 2,
    'role' => 'operator',
    'is_active' => 1,
];
if ($gate->allows($operator, 'console.access')) {
    throw new RuntimeException('Operator não pode acessar o console.');
}
if ($gate->allows($operator, 'telemetry.view') !== true) {
    throw new RuntimeException('Operator deveria visualizar telemetria.');
}
if ($gate->allows(null, 'telemetry.view')) {
    throw new RuntimeException('Usuário sem sessão não pode acessar telemetria.');
}

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'phase2-verification';
$sessions = new \Panel\Security\SessionManager($database, $_SERVER);
$session = $sessions->getOrCreate();
$anonymousId = $session['id'];
$anonymousCsrf = $session['csrf_token'];
$session = $sessions->bindUser($session, (int) $loggedIn['id']);

if ($session['id'] === $anonymousId || $session['csrf_token'] === $anonymousCsrf) {
    throw new RuntimeException('Login não rotacionou a sessão e o token CSRF.');
}
$oldSession = $database->pdo()->prepare('SELECT 1 FROM sessions WHERE id = :id');
$oldSession->execute(['id' => $anonymousId]);
if ($oldSession->fetchColumn() !== false) {
    throw new RuntimeException('A sessão anônima continuou ativa após o login.');
}

if (!$sessions->validateCsrf($session, $session['csrf_token'])) {
    throw new RuntimeException('CSRF válido foi rejeitado.');
}
if ($sessions->validateCsrf($session, str_repeat('0', 64))) {
    throw new RuntimeException('CSRF inválido foi aceito.');
}

$audit->record((int) $loggedIn['id'], 'verification.phase2', 'phase2', '127.0.0.1', [
    'result' => 'ok',
]);
$auditRow = $database->pdo()->query(
    "SELECT COUNT(*) AS total FROM audit_logs WHERE action = 'verification.phase2'"
)->fetch();
if ((int) ($auditRow['total'] ?? 0) !== 1) {
    throw new RuntimeException('Evento de auditoria não foi registrado.');
}

$sessions->destroy($session);
@unlink($databasePath);
@unlink($databasePath . '-wal');
@unlink($databasePath . '-shm');

echo "Fase 2: verificação concluída\n";

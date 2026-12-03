<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$databasePath = sys_get_temp_dir() . '/vps-panel-phase8-' . bin2hex(random_bytes(6)) . '.sqlite';
$database = new \Panel\Database\Database($databasePath);
$database->migrate();

foreach (['firewall_rules', 'ssh_keys'] as $table) {
    $stmt = $database->pdo()->prepare(
        'SELECT COUNT(*) FROM sqlite_master WHERE type = \'table\' AND name = :name'
    );
    $stmt->execute(['name' => $table]);
    if ((int) $stmt->fetchColumn() !== 1) {
        throw new RuntimeException('Tabela ausente: ' . $table);
    }
}

$gate = new \Panel\Security\GateService();
$admin = ['role' => 'admin', 'is_active' => 1];
$operator = ['role' => 'operator', 'is_active' => 1];
if (!$gate->allows($admin, 'firewall.manage') || !$gate->allows($admin, 'ssh.manage')) {
    throw new RuntimeException('Admin não possui permissões de firewall/SSH.');
}
if ($gate->allows($operator, 'firewall.manage') || $gate->allows($operator, 'ssh.manage')) {
    throw new RuntimeException('Operator não deve administrar firewall/SSH.');
}

$wrapperClient = new class extends \Panel\System\WrapperClient {
    public array $calls = [];

    public function run(array $arguments): string
    {
        $this->calls[] = $arguments;
        if (($arguments[0] ?? '') === 'ssh-key-add') {
            return 'SHA256:verificationFingerprint';
        }
        return 'ok';
    }
};
$firewall = new \Panel\Firewall\FirewallService($database, $wrapperClient);
$firewall->apply('allow', 443, 'tcp');
if (count($firewall->rules()) !== 1) {
    throw new RuntimeException('Regra UFW não foi registrada no banco.');
}
$firewall->apply('delete', 443, 'tcp', 'allow');
if ((int) $firewall->rules()[0]['is_active'] !== 0) {
    throw new RuntimeException('Remoção de regra UFW não foi registrada.');
}

$ssh = new \Panel\Ssh\SshKeyService($database, $wrapperClient);
try {
    $ssh->add("ssh-ed25519 invalid\nmalicious", 'invalid');
    throw new RuntimeException('Chave SSH com múltiplas linhas foi aceita.');
} catch (InvalidArgumentException $exception) {
    if ($exception->getMessage() === 'Chave SSH com múltiplas linhas foi aceita.') {
        throw $exception;
    }
}
$fingerprint = $ssh->add('ssh-ed25519 YWJjZGVmZ2hpamtsbW5vcA== workstation', 'workstation');
if ($fingerprint !== 'SHA256:verificationFingerprint' || count($ssh->keys()) !== 1) {
    throw new RuntimeException('Cadastro de chave SSH não persistiu.');
}
$ssh->revoke($fingerprint);
if (count($ssh->keys()) !== 0) {
    throw new RuntimeException('Revogação de chave SSH não foi persistida.');
}

$wrapper = file_get_contents(dirname(__DIR__) . '/bin/panel-wrapper.sh');
foreach ([
    'guard_ssh_port',
    'ssh-key-add',
    'ssh-key-revoke',
    'ufw allow',
    'ufw deny',
    'ufw --force delete',
    'runuser -u "$user"',
    'ssh_ports',
] as $needle) {
    if (!str_contains((string) $wrapper, $needle)) {
        throw new RuntimeException('Wrapper não contém proteção esperada: ' . $needle);
    }
}

$routes = file_get_contents(dirname(__DIR__) . '/public/index.php');
foreach (['/api/firewall', '/api/ssh-keys', '/api/ssh-keys/revoke'] as $route) {
    if (!str_contains((string) $routes, $route)) {
        throw new RuntimeException('Rota ausente: ' . $route);
    }
}

@unlink($databasePath);
@unlink($databasePath . '-wal');
@unlink($databasePath . '-shm');

echo "Fase 8: verificação concluída\n";

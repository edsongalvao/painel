<?php

declare(strict_types=1);

namespace Panel\Firewall;

use Panel\Database\Database;
use Panel\System\WrapperClient;
use InvalidArgumentException;
use RuntimeException;

final class FirewallService
{
    public function __construct(
        private readonly Database $database,
        private readonly WrapperClient $wrapper
    ) {
    }

    public function rules(): array
    {
        return $this->database->pdo()->query(
            'SELECT id, action, protocol, port, source, is_active, created_at
             FROM firewall_rules ORDER BY id DESC'
        )->fetchAll();
    }

    public function apply(string $action, int $port, string $protocol = 'tcp', ?string $ruleAction = null): void
    {
        if (!in_array($action, ['allow', 'deny', 'delete'], true)) {
            throw new InvalidArgumentException('Ação de firewall inválida.');
        }
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Porta fora do intervalo permitido.');
        }
        if (!in_array($protocol, ['tcp', 'udp'], true)) {
            throw new InvalidArgumentException('Protocolo inválido.');
        }

        $arguments = ['ufw', $action, (string) $port, $protocol];
        if ($action === 'delete') {
            if (!in_array($ruleAction, ['allow', 'deny'], true)) {
                throw new InvalidArgumentException('Informe se a regra a excluir é allow ou deny.');
            }
            $arguments[] = $ruleAction;
        }

        $this->wrapper->run($arguments);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        if ($action === 'delete') {
            $stmt = $this->database->pdo()->prepare(
                'UPDATE firewall_rules SET is_active = 0
                 WHERE port = :port AND protocol = :protocol AND action = :action AND is_active = 1'
            );
            $stmt->execute([
                'port' => (string) $port,
                'protocol' => $protocol,
                'action' => $ruleAction,
            ]);
            return;
        }

        $stmt = $this->database->pdo()->prepare(
            'INSERT INTO firewall_rules (action, protocol, port, source, is_active, created_at)
             VALUES (:action, :protocol, :port, NULL, 1, :created_at)'
        );
        $stmt->execute([
            'action' => $action,
            'protocol' => $protocol,
            'port' => (string) $port,
            'created_at' => $now,
        ]);
    }
}

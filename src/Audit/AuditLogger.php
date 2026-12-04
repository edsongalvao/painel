<?php

declare(strict_types=1);

namespace Panel\Audit;

use Panel\Database\Database;

/**
 * Registro de auditoria.
 *
 * Cada mutação relevante grava usuário, ação, alvo, IP e detalhes em JSON.
 * A auditoria nunca guarda senha, token de sessão ou conteúdo cifrado.
 */
final class AuditLogger
{
    public function __construct(private readonly Database $database)
    {
    }

    /**
     * @param array<string, mixed> $details
     */
    public function record(
        ?int $userId,
        string $action,
        ?string $target = null,
        ?string $ipAddress = null,
        array $details = [],
    ): int {
        $this->database->execute(
            'INSERT INTO audit_logs (user_id, action, target, ip_address, details_json, created_at)
             VALUES (:user_id, :action, :target, :ip_address, :details_json, :created_at)',
            [
                'user_id' => $userId,
                'action' => $action,
                'target' => $target,
                'ip_address' => $ipAddress,
                'details_json' => $details === [] ? null : json_encode(
                    $details,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                ),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]
        );

        return (int) $this->database->pdo()->lastInsertId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 50): array
    {
        $limit = max(1, min($limit, 500));

        return $this->database->fetchAll(
            'SELECT a.*, u.email AS user_email, u.name AS user_name
             FROM audit_logs a
             LEFT JOIN users u ON u.id = a.user_id
             ORDER BY a.id DESC
             LIMIT :limit',
            ['limit' => $limit]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forUser(int $userId, int $limit = 50): array
    {
        $limit = max(1, min($limit, 500));

        return $this->database->fetchAll(
            'SELECT * FROM audit_logs WHERE user_id = :user_id ORDER BY id DESC LIMIT :limit',
            ['user_id' => $userId, 'limit' => $limit]
        );
    }
}

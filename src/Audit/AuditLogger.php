<?php

declare(strict_types=1);

namespace Panel\Audit;

use Panel\Database\Database;

final class AuditLogger
{
    public function __construct(private readonly Database $database)
    {
    }

    public function record(
        ?int $userId,
        string $action,
        string $target,
        ?string $ipAddress,
        array $details = []
    ): void {
        $stmt = $this->database->pdo()->prepare(
            'INSERT INTO audit_logs
                (user_id, action, target, ip_address, details_json, created_at)
             VALUES
                (:user_id, :action, :target, :ip_address, :details_json, :created_at)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'action' => $action,
            'target' => $target,
            'ip_address' => $ipAddress,
            'details_json' => json_encode(
                $details,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ) ?: '{}',
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }
}

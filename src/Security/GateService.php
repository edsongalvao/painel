<?php

declare(strict_types=1);

namespace Panel\Security;

final class GateService
{
    private const PERMISSIONS = [
        'admin' => [
            'users.manage',
            'firewall.manage',
            'ssh.manage',
            'database.manage',
            'diagnostics.export',
            'console.access',
            'telemetry.view',
            'logs.view',
            'app.save',
            'container.control',
            'maintenance.run',
        ],
        'operator' => [
            'telemetry.view',
            'logs.view',
            'app.save',
            'container.control',
            'maintenance.run',
        ],
    ];

    public function allows(?array $user, string $permission): bool
    {
        if ($user === null || (int) ($user['is_active'] ?? 0) !== 1) {
            return false;
        }

        $role = $user['role'] ?? '';
        return in_array($permission, self::PERMISSIONS[$role] ?? [], true);
    }
}

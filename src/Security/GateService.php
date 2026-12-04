<?php

declare(strict_types=1);

namespace Panel\Security;

/**
 * Permissões por papel.
 *
 * O `admin` tem todas as permissões; o `operator` tem apenas as operações
 * previstas no RF-02 do PRD. A lista é explícita para que o painel possa
 * exibir exatamente o que cada papel pode fazer.
 */
final class GateService
{
    public const PERMISSION_TELEMETRY_VIEW = 'telemetry.view';
    public const PERMISSION_LOGS_VIEW = 'logs.view';
    public const PERMISSION_APP_SAVE = 'app.save';
    public const PERMISSION_CONTAINER_CONTROL = 'container.control';
    public const PERMISSION_MAINTENANCE_RUN = 'maintenance.run';
    public const PERMISSION_EXPOSURE_MANAGE = 'exposure.manage';
    public const PERMISSION_DATABASE_MANAGE = 'database.manage';
    public const PERMISSION_FIREWALL_MANAGE = 'firewall.manage';
    public const PERMISSION_SSH_MANAGE = 'ssh.manage';
    public const PERMISSION_USERS_MANAGE = 'users.manage';
    public const PERMISSION_CONSOLE_ACCESS = 'console.access';
    public const PERMISSION_DIAGNOSTICS_EXPORT = 'diagnostics.export';
    public const PERMISSION_SETTINGS_MANAGE = 'settings.manage';

    public const ROLE_ADMIN = 'admin';
    public const ROLE_OPERATOR = 'operator';

    /** @var array<string, list<string>> */
    private const ROLE_PERMISSIONS = [
        self::ROLE_ADMIN => [
            self::PERMISSION_TELEMETRY_VIEW,
            self::PERMISSION_LOGS_VIEW,
            self::PERMISSION_APP_SAVE,
            self::PERMISSION_CONTAINER_CONTROL,
            self::PERMISSION_MAINTENANCE_RUN,
            self::PERMISSION_EXPOSURE_MANAGE,
            self::PERMISSION_DATABASE_MANAGE,
            self::PERMISSION_FIREWALL_MANAGE,
            self::PERMISSION_SSH_MANAGE,
            self::PERMISSION_USERS_MANAGE,
            self::PERMISSION_CONSOLE_ACCESS,
            self::PERMISSION_DIAGNOSTICS_EXPORT,
            self::PERMISSION_SETTINGS_MANAGE,
        ],
        self::ROLE_OPERATOR => [
            self::PERMISSION_TELEMETRY_VIEW,
            self::PERMISSION_LOGS_VIEW,
            self::PERMISSION_APP_SAVE,
            self::PERMISSION_CONTAINER_CONTROL,
            self::PERMISSION_MAINTENANCE_RUN,
        ],
    ];

    public function allows(?string $role, string $permission): bool
    {
        if ($role === null) {
            return false;
        }

        return in_array($permission, $this->permissionsFor($role), true);
    }

    /**
     * @return list<string>
     */
    public function permissionsFor(string $role): array
    {
        return self::ROLE_PERMISSIONS[$role] ?? [];
    }

    /**
     * @return list<string>
     */
    public function roles(): array
    {
        return array_keys(self::ROLE_PERMISSIONS);
    }

    public function isValidRole(string $role): bool
    {
        return isset(self::ROLE_PERMISSIONS[$role]);
    }
}

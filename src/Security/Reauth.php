<?php

declare(strict_types=1);

namespace Panel\Security;

/**
 * Reautenticação por senha para ações sensíveis.
 *
 * O mesmo mecanismo serve ao console web e à gestão de exposição/domínio:
 * a senha é reconfirmada e a sessão ganha uma marca de reautenticação válida
 * por 15 minutos.
 */
final class Reauth
{
    public const VALIDITY_SECONDS = 900; // 15 minutos

    /** @var list<string> */
    private const SENSITIVE_PERMISSIONS = [
        GateService::PERMISSION_CONSOLE_ACCESS,
        GateService::PERMISSION_EXPOSURE_MANAGE,
        GateService::PERMISSION_USERS_MANAGE,
        GateService::PERMISSION_SSH_MANAGE,
        GateService::PERMISSION_FIREWALL_MANAGE,
    ];

    public function __construct(private readonly SessionManager $sessions)
    {
    }

    public function requiresReauthentication(?string $permission): bool
    {
        return $permission !== null && in_array($permission, self::SENSITIVE_PERMISSIONS, true);
    }

    /**
     * @param array<string, mixed> $session
     */
    public function isValid(array $session): bool
    {
        $grantedAt = $this->sessions->reauthenticatedAt($session);

        if ($grantedAt === null) {
            return false;
        }

        return (time() - $grantedAt) <= self::VALIDITY_SECONDS;
    }

    /**
     * @param array<string, mixed> $session
     */
    public function grant(array $session): void
    {
        $this->sessions->setReauthenticated((int) $session['id']);
    }
}

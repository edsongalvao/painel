<?php

declare(strict_types=1);

namespace Panel\Auth;

/**
 * Usuário do painel.
 */
final class User
{
    public function __construct(
        public readonly int $id,
        public readonly string $email,
        public readonly string $name,
        public readonly string $role,
        public readonly string $createdAt,
        public readonly ?string $lastLoginAt = null,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            email: (string) $row['email'],
            name: (string) $row['name'],
            role: (string) $row['role'],
            createdAt: (string) $row['created_at'],
            lastLoginAt: isset($row['last_login_at']) ? (string) $row['last_login_at'] : null,
        );
    }
}

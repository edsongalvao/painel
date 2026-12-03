<?php

declare(strict_types=1);

namespace Panel\Auth;

use Panel\Database\Database;

final class AuthService
{
    public function __construct(private readonly Database $database)
    {
    }

    public function hasUsers(): bool
    {
        $row = $this->database->pdo()->query('SELECT COUNT(*) AS total FROM users')->fetch();
        return (int) ($row['total'] ?? 0) > 0;
    }

    public function findById(?int $id): ?array
    {
        if ($id === null) {
            return null;
        }
        $stmt = $this->database->pdo()->prepare(
            'SELECT id, email, password_hash, role, is_active, created_at, updated_at
             FROM users WHERE id = :id'
        );
        $stmt->execute(['id' => $id]);
        $user = $stmt->fetch();
        return is_array($user) ? $user : null;
    }

    public function createAdmin(string $email, string $password): array
    {
        if ($this->hasUsers()) {
            throw new \DomainException('O setup inicial já foi concluído.');
        }
        $email = strtolower(trim($email));
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('E-mail inválido.');
        }
        if (strlen($password) < 12 || strlen($password) > 72) {
            throw new \InvalidArgumentException('A senha deve ter entre 12 e 72 bytes.');
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $stmt = $this->database->pdo()->prepare(
            'INSERT INTO users (email, password_hash, role, is_active, created_at, updated_at)
             VALUES (:email, :password_hash, \'admin\', 1, :created_at, :updated_at)'
        );
        $stmt->execute([
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return $this->findById((int) $this->database->pdo()->lastInsertId());
    }

    public function createUser(string $email, string $password, string $role): array
    {
        if (!in_array($role, ['admin', 'operator'], true)) {
            throw new \InvalidArgumentException('Papel inválido.');
        }
        $email = strtolower(trim($email));
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('E-mail inválido.');
        }
        if (strlen($password) < 12 || strlen($password) > 72) {
            throw new \InvalidArgumentException('A senha deve ter entre 12 e 72 bytes.');
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $stmt = $this->database->pdo()->prepare(
            'INSERT INTO users (email, password_hash, role, is_active, created_at, updated_at)
             VALUES (:email, :password_hash, :role, 1, :created_at, :updated_at)'
        );
        $stmt->execute([
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $role,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return $this->findById((int) $this->database->pdo()->lastInsertId());
    }

    public function login(string $email, string $password): ?array
    {
        $email = strtolower(trim($email));
        if (strlen($email) > 254 || strlen($password) > 1024) {
            return null;
        }
        $stmt = $this->database->pdo()->prepare(
            'SELECT id, email, password_hash, role, is_active, created_at, updated_at
             FROM users WHERE email = :email'
        );
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();

        if (!is_array($user) || (int) $user['is_active'] !== 1) {
            return null;
        }
        if (!password_verify($password, $user['password_hash'])) {
            return null;
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->database->pdo()->prepare(
                'UPDATE users SET password_hash = :password_hash, updated_at = :updated_at WHERE id = :id'
            )->execute([
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'id' => $user['id'],
            ]);
        }
        return $this->findById((int) $user['id']);
    }
}

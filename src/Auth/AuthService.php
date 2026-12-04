<?php

declare(strict_types=1);

namespace Panel\Auth;

use Panel\Audit\AuditLogger;
use Panel\Database\Database;
use Panel\Security\GateService;
use Panel\Security\SessionManager;

/**
 * Autenticação por senha com sessão persistida em SQLite.
 *
 * O hash usa o algoritmo padrão do PHP (Argon2id quando disponível, bcrypt
 * caso contrário). A verificação de senha de um e-mail inexistente executa um
 * `password_verify` contra um hash descartável, para que o tempo de resposta
 * não revele quais contas existem.
 */
final class AuthService
{
    public const MINIMUM_PASSWORD_LENGTH = 12;

    /** Hash descartável usado para igualar o tempo de resposta. */
    private const DUMMY_HASH = '$2y$12$eImiTXuWVxfM37uY4JANjQ3vK3jZQ8V1cPqz0k1h5S9J0k1h5S9J0k1';

    public function __construct(
        private readonly Database $database,
        private readonly SessionManager $sessions,
        private readonly AuditLogger $audit,
        private readonly GateService $gate,
    ) {
    }

    public function countUsers(): int
    {
        return (int) $this->database->fetchValue('SELECT COUNT(*) FROM users');
    }

    public function hasUsers(): bool
    {
        return $this->countUsers() > 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByEmail(string $email): ?array
    {
        return $this->database->fetchOne(
            'SELECT * FROM users WHERE email = :email',
            ['email' => mb_strtolower(trim($email))]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        return $this->database->fetchOne('SELECT * FROM users WHERE id = :id', ['id' => $id]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listUsers(): array
    {
        return $this->database->fetchAll('SELECT * FROM users ORDER BY id');
    }

    /**
     * Cria a conta inicial de administrador.
     *
     * Só é permitido enquanto não existir nenhum usuário; isso impede que
     * alguém reexecute o setup depois da instalação.
     *
     * @return array<string, mixed>
     */
    public function setupInitialAdmin(string $email, string $name, string $password): array
    {
        if ($this->hasUsers()) {
            throw new \RuntimeException('A conta inicial já foi criada.');
        }

        return $this->createUser($email, $name, $password, GateService::ROLE_ADMIN);
    }

    /**
     * @return array<string, mixed>
     */
    public function createUser(string $email, string $name, string $password, string $role): array
    {
        $email = mb_strtolower(trim($email));
        $name = trim($name);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('E-mail inválido.');
        }

        if ($name === '') {
            throw new \InvalidArgumentException('Informe o nome do usuário.');
        }

        $this->assertPasswordStrength($password);

        if (!$this->gate->isValidRole($role)) {
            throw new \InvalidArgumentException('Papel inválido: ' . $role);
        }

        if ($this->findByEmail($email) !== null) {
            throw new \RuntimeException('Já existe um usuário com este e-mail.');
        }

        $now = gmdate('Y-m-d H:i:s');

        $this->database->execute(
            'INSERT INTO users (email, name, password_hash, role, created_at, updated_at)
             VALUES (:email, :name, :password_hash, :role, :created_at, :updated_at)',
            [
                'email' => $email,
                'name' => $name,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => $role,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        $user = $this->findByEmail($email);

        if ($user === null) {
            throw new \RuntimeException('Falha ao criar o usuário.');
        }

        $this->audit->record(
            (int) $user['id'],
            'user.create',
            'user:' . $user['email'],
            null,
            ['role' => $role]
        );

        return $user;
    }

    /**
     * Tenta autenticar e abre uma sessão.
     *
     * @return array{user: User, token: string, csrf: string}|null
     */
    public function attemptLogin(
        string $email,
        string $password,
        string $ipAddress,
        string $userAgent,
    ): ?array {
        $user = $this->findByEmail($email);

        if ($user === null) {
            // Compara contra um hash descartável para não vazar a existência
            // da conta pelo tempo de resposta.
            password_verify($password, self::DUMMY_HASH);

            $this->audit->record(null, 'auth.login.failed', 'email:' . mb_strtolower(trim($email)), $ipAddress);

            return null;
        }

        if (!password_verify($password, (string) $user['password_hash'])) {
            $this->audit->record((int) $user['id'], 'auth.login.failed', 'user:' . $user['email'], $ipAddress);

            return null;
        }

        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
            $this->database->execute(
                'UPDATE users SET password_hash = :password_hash, updated_at = :updated_at WHERE id = :id',
                [
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                    'id' => (int) $user['id'],
                ]
            );
        }

        $session = $this->sessions->create((int) $user['id'], $ipAddress, $userAgent);

        $this->database->execute(
            'UPDATE users SET last_login_at = :last_login_at WHERE id = :id',
            ['last_login_at' => gmdate('Y-m-d H:i:s'), 'id' => (int) $user['id']]
        );

        $this->audit->record((int) $user['id'], 'auth.login', 'user:' . $user['email'], $ipAddress);

        return [
            'user' => User::fromRow($user),
            'token' => $session['token'],
            'csrf' => $session['csrf'],
        ];
    }

    /**
     * Resolve a sessão do cookie.
     *
     * @return array{user: User, session: array<string, mixed>}|null
     */
    public function authenticate(string $token): ?array
    {
        $session = $this->sessions->resolve($token);

        if ($session === null) {
            return null;
        }

        $user = $this->findById((int) $session['user_id']);

        if ($user === null) {
            $this->sessions->delete((int) $session['id']);

            return null;
        }

        return ['user' => User::fromRow($user), 'session' => $session];
    }

    public function logout(string $token, string $ipAddress, ?int $userId = null): bool
    {
        $destroyed = $this->sessions->destroyByToken($token);

        if ($destroyed) {
            $this->audit->record($userId, 'auth.logout', 'session', $ipAddress);
        }

        return $destroyed;
    }

    /**
     * Confirma a senha do usuário e renova a marca de reautenticação.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $session
     */
    public function reauthenticate(array $user, array $session, string $password, string $ipAddress): bool
    {
        if (!password_verify($password, (string) $user['password_hash'])) {
            $this->audit->record((int) $user['id'], 'auth.reauth.failed', 'session', $ipAddress);

            return false;
        }

        $this->sessions->setReauthenticated((int) $session['id']);

        $this->audit->record((int) $user['id'], 'auth.reauth', 'session', $ipAddress);

        return true;
    }

    /**
     * @param array<string, mixed> $user
     */
    public function verifyPassword(array $user, string $password): bool
    {
        return password_verify($password, (string) $user['password_hash']);
    }

    public function updatePassword(int $userId, string $password, string $ipAddress, ?int $actorId = null): void
    {
        $this->assertPasswordStrength($password);

        $this->database->execute(
            'UPDATE users SET password_hash = :password_hash, updated_at = :updated_at WHERE id = :id',
            [
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'id' => $userId,
            ]
        );

        // Trocar a senha encerra as sessões existentes.
        $this->sessions->revokeAllForUser($userId);

        $this->audit->record($actorId, 'user.password.changed', 'user:' . $userId, $ipAddress);
    }

    public function assertPasswordStrength(string $password): void
    {
        if (strlen($password) < self::MINIMUM_PASSWORD_LENGTH) {
            throw new \InvalidArgumentException(
                'A senha deve ter pelo menos ' . self::MINIMUM_PASSWORD_LENGTH . ' caracteres.'
            );
        }
    }
}

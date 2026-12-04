<?php

declare(strict_types=1);

namespace Panel\Security;

use Panel\Database\Database;

/**
 * Sessões persistidas em SQLite.
 *
 * O cookie carrega um token opaco; o banco guarda apenas o SHA-256 dele.
 * Um vazamento do banco não permite forjar sessão, e o token nunca é escrito
 * em log ou resposta.
 */
final class SessionManager
{
    public const COOKIE_NAME = 'tinypanel_session';

    /** Validade absoluta da sessão. */
    public const LIFETIME_SECONDS = 43200; // 12 horas

    /** Tempo máximo sem atividade antes de a sessão ser encerrada. */
    public const IDLE_TIMEOUT_SECONDS = 7200; // 2 horas

    public function __construct(private readonly Database $database)
    {
    }

    /**
     * @return array{token: string, csrf: string, session: array<string, mixed>}
     */
    public function create(int $userId, string $ipAddress, string $userAgent): array
    {
        $token = bin2hex(random_bytes(32));
        $csrf = Csrf::generate();
        $now = time();

        $this->database->execute(
            'INSERT INTO sessions (user_id, token_hash, csrf_token, ip_address, user_agent, created_at, last_seen_at, expires_at)
             VALUES (:user_id, :token_hash, :csrf_token, :ip_address, :user_agent, :created_at, :last_seen_at, :expires_at)',
            [
                'user_id' => $userId,
                'token_hash' => self::hash($token),
                'csrf_token' => $csrf,
                'ip_address' => $ipAddress,
                'user_agent' => substr($userAgent, 0, 255),
                'created_at' => self::timestamp($now),
                'last_seen_at' => self::timestamp($now),
                'expires_at' => self::timestamp($now + self::LIFETIME_SECONDS),
            ]
        );

        $session = $this->database->fetchOne(
            'SELECT * FROM sessions WHERE token_hash = :token_hash',
            ['token_hash' => self::hash($token)]
        );

        return [
            'token' => $token,
            'csrf' => $csrf,
            'session' => $session ?? [],
        ];
    }

    /**
     * Recupera a sessão pelo token do cookie.
     *
     * @return array<string, mixed>|null
     */
    public function resolve(string $token): ?array
    {
        if ($token === '' || strlen($token) !== 64) {
            return null;
        }

        $session = $this->database->fetchOne(
            'SELECT * FROM sessions WHERE token_hash = :token_hash',
            ['token_hash' => self::hash($token)]
        );

        if ($session === null) {
            return null;
        }

        if (self::isExpired($session)) {
            $this->delete((int) $session['id']);

            return null;
        }

        return $session;
    }

    /**
     * Registra atividade na sessão.
     *
     * @param array<string, mixed> $session
     */
    public function touch(array $session): void
    {
        $this->database->execute(
            'UPDATE sessions SET last_seen_at = :last_seen_at WHERE id = :id',
            [
                'last_seen_at' => self::timestamp(),
                'id' => (int) $session['id'],
            ]
        );
    }

    public function delete(int $sessionId): void
    {
        $this->database->execute('DELETE FROM sessions WHERE id = :id', ['id' => $sessionId]);
    }

    public function destroyByToken(string $token): bool
    {
        if ($token === '') {
            return false;
        }

        $statement = $this->database->execute(
            'DELETE FROM sessions WHERE token_hash = :token_hash',
            ['token_hash' => self::hash($token)]
        );

        return $statement->rowCount() > 0;
    }

    public function revokeAllForUser(int $userId): int
    {
        return $this->database->execute(
            'DELETE FROM sessions WHERE user_id = :user_id',
            ['user_id' => $userId]
        )->rowCount();
    }

    public function purgeExpired(): int
    {
        return $this->database->execute(
            'DELETE FROM sessions WHERE expires_at <= :now',
            ['now' => self::timestamp()]
        )->rowCount();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForUser(int $userId): array
    {
        return $this->database->fetchAll(
            'SELECT id, ip_address, user_agent, created_at, last_seen_at, expires_at
             FROM sessions WHERE user_id = :user_id ORDER BY last_seen_at DESC',
            ['user_id' => $userId]
        );
    }

    public function countActiveForUser(int $userId): int
    {
        return (int) $this->database->fetchValue(
            'SELECT COUNT(*) FROM sessions WHERE user_id = :user_id AND expires_at > :now',
            ['user_id' => $userId, 'now' => self::timestamp()]
        );
    }

    public function setReauthenticated(int $sessionId): void
    {
        $this->database->execute(
            'UPDATE sessions SET reauth_at = :reauth_at WHERE id = :id',
            ['reauth_at' => self::timestamp(), 'id' => $sessionId]
        );
    }

    /**
     * @param array<string, mixed> $session
     */
    public function reauthenticatedAt(array $session): ?int
    {
        $value = $session['reauth_at'] ?? null;

        if (!is_string($value) || $value === '') {
            return null;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : $timestamp;
    }

    public static function cookieHeader(string $token, bool $secure): string
    {
        $parts = [
            self::COOKIE_NAME . '=' . $token,
            'Path=/',
            'HttpOnly',
            'SameSite=Lax',
            'Max-Age=' . self::LIFETIME_SECONDS,
        ];

        if ($secure) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    public static function clearCookieHeader(bool $secure): string
    {
        $parts = [
            self::COOKIE_NAME . '=',
            'Path=/',
            'HttpOnly',
            'SameSite=Lax',
            'Max-Age=0',
        ];

        if ($secure) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    /**
     * @param array<string, mixed> $session
     */
    private static function isExpired(array $session): bool
    {
        $expiresAt = strtotime((string) ($session['expires_at'] ?? ''));
        $lastSeenAt = strtotime((string) ($session['last_seen_at'] ?? ''));

        if ($expiresAt === false || $expiresAt <= time()) {
            return true;
        }

        if ($lastSeenAt === false) {
            return true;
        }

        return (time() - $lastSeenAt) > self::IDLE_TIMEOUT_SECONDS;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function timestamp(?int $timestamp = null): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp ?? time());
    }
}

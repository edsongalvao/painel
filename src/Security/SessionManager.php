<?php

declare(strict_types=1);

namespace Panel\Security;

use PDO;
use Panel\Database\Database;

final class SessionManager
{
    private const COOKIE_NAME = 'panel_session';
    private const TTL_SECONDS = 28800;

    public function __construct(
        private readonly Database $database,
        private readonly array $server
    ) {
    }

    public function getOrCreate(): array
    {
        $id = $this->readCookie();
        $now = gmdate('Y-m-d\TH:i:s\Z');
        if ($id !== null) {
            $stmt = $this->database->pdo()->prepare(
                'SELECT * FROM sessions WHERE id = :id AND expires_at > :now'
            );
            $stmt->execute(['id' => $id, 'now' => $now]);
            $session = $stmt->fetch();
            if (is_array($session)) {
                $this->touch($session);
                return $session;
            }
        }

        $session = [
            'id' => bin2hex(random_bytes(32)),
            'user_id' => null,
            'csrf_token' => bin2hex(random_bytes(32)),
            'ip_address' => $this->ipAddress(),
            'user_agent' => substr($this->server['HTTP_USER_AGENT'] ?? '', 0, 512),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + self::TTL_SECONDS),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $stmt = $this->database->pdo()->prepare(
            'INSERT INTO sessions
                (id, user_id, csrf_token, ip_address, user_agent, expires_at, created_at, updated_at)
             VALUES
                (:id, :user_id, :csrf_token, :ip_address, :user_agent, :expires_at, :created_at, :updated_at)'
        );
        $stmt->execute($session);
        $this->setCookie($session['id'], self::TTL_SECONDS);
        return $session;
    }

    public function bindUser(array $session, int $userId): array
    {
        $previousId = $session['id'];
        $session['id'] = bin2hex(random_bytes(32));
        $session['user_id'] = $userId;
        $session['csrf_token'] = bin2hex(random_bytes(32));
        $session['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $session['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', time() + self::TTL_SECONDS);
        $stmt = $this->database->pdo()->prepare(
            'UPDATE sessions SET id = :new_id, user_id = :user_id, csrf_token = :csrf_token,
             expires_at = :expires_at, updated_at = :updated_at WHERE id = :previous_id'
        );
        $stmt->execute([
            'new_id' => $session['id'],
            'user_id' => $userId,
            'csrf_token' => $session['csrf_token'],
            'expires_at' => $session['expires_at'],
            'updated_at' => $session['updated_at'],
            'previous_id' => $previousId,
        ]);
        if ($stmt->rowCount() !== 1) {
            throw new \RuntimeException('A sessão não está mais disponível.');
        }
        $this->setCookie($session['id'], self::TTL_SECONDS);
        return $session;
    }

    public function destroy(array $session): void
    {
        $stmt = $this->database->pdo()->prepare('DELETE FROM sessions WHERE id = :id');
        $stmt->execute(['id' => $session['id']]);
        $this->setCookie('', -3600);
    }

    public function pruneExpired(): void
    {
        $this->database->pdo()->prepare('DELETE FROM sessions WHERE expires_at <= :now')
            ->execute(['now' => gmdate('Y-m-d\TH:i:s\Z')]);
    }

    public function csrfToken(array $session): string
    {
        return $session['csrf_token'];
    }

    public function validateCsrf(array $session, ?string $token): bool
    {
        return is_string($token)
            && $token !== ''
            && hash_equals($session['csrf_token'], $token);
    }

    private function touch(array $session): void
    {
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + self::TTL_SECONDS);
        $updatedAt = gmdate('Y-m-d\TH:i:s\Z');
        $stmt = $this->database->pdo()->prepare(
            'UPDATE sessions SET expires_at = :expires_at, updated_at = :updated_at WHERE id = :id'
        );
        $stmt->execute([
            'expires_at' => $expiresAt,
            'updated_at' => $updatedAt,
            'id' => $session['id'],
        ]);
    }

    private function readCookie(): ?string
    {
        $id = $_COOKIE[self::COOKIE_NAME] ?? null;
        return is_string($id) && preg_match('/^[a-f0-9]{64}$/', $id) === 1 ? $id : null;
    }

    private function setCookie(string $value, int $ttl): void
    {
        $secure = (($this->server['HTTPS'] ?? '') !== '' && ($this->server['HTTPS'] !== 'off'))
            || (($this->server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        setcookie(self::COOKIE_NAME, $value, [
            'expires' => time() + $ttl,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private function ipAddress(): ?string
    {
        $ip = $this->server['REMOTE_ADDR'] ?? null;
        return is_string($ip) ? substr($ip, 0, 45) : null;
    }
}

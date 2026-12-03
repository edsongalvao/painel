<?php

declare(strict_types=1);

namespace Panel\Console;

use Panel\Audit\AuditLogger;
use Panel\Database\Database;
use Psr\Http\Message\RequestInterface;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;
use SplObjectStorage;
use Throwable;

final class WebSocketApp implements MessageComponentInterface
{
    private const SESSION_SECONDS = 900;
    private const MAX_CONNECTIONS = 1;
    private const MAX_FAILED_PASSWORDS = 5;
    private const MAX_FRAME_BYTES = 4096;
    private const MAX_INPUT_BYTES = 512;

    private SplObjectStorage $connections;
    private array $passwordAttempts = [];

    public function __construct(
        private readonly Database $database,
        private readonly AuditLogger $audit,
        private readonly CommandRunner $commands
    ) {
        $this->connections = new SplObjectStorage();
    }

    public function onOpen(ConnectionInterface $connection, ?RequestInterface $request = null): void
    {
        if (
            $request === null
            || $this->connections->count() >= self::MAX_CONNECTIONS
            || !$this->isValidOrigin($request)
            || $request->getUri()->getPath() !== '/console/ws'
            || $request->getUri()->getQuery() !== ''
        ) {
            $connection->close();
            return;
        }

        $sessionId = $this->sessionCookie($request->getHeaderLine('Cookie'));
        $identity = $sessionId !== null ? $this->findAdminSession($sessionId) : null;
        if ($identity === null) {
            $connection->close();
            return;
        }

        $this->connections->offsetSet($connection, [
            'session_id' => $sessionId,
            'user_id' => (int) $identity['id'],
            'email' => $identity['email'],
            'connected_at' => time(),
            'authenticated_at' => null,
            'input' => '',
            'skip_lf' => false,
        ]);
        $this->send($connection, ['type' => 'auth_required']);
    }

    public function onMessage(ConnectionInterface $connection, $message): void
    {
        if (!$this->connections->offsetExists($connection)) {
            $connection->close();
            return;
        }
        if (!is_string($message) || strlen($message) > self::MAX_FRAME_BYTES) {
            $this->send($connection, ['type' => 'error', 'message' => 'Mensagem inválida ou muito grande.']);
            $connection->close();
            return;
        }

        $state = $this->connections[$connection];
        if (
            time() - $state['connected_at'] >= self::SESSION_SECONDS
            || !$this->sessionIsActive($state['session_id'], $state['user_id'])
        ) {
            $this->send($connection, ['type' => 'expired']);
            $connection->close();
            return;
        }

        try {
            $payload = json_decode($message, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->send($connection, ['type' => 'error', 'message' => 'Formato de mensagem inválido.']);
            return;
        }
        if (!is_array($payload) || !is_string($payload['type'] ?? null)) {
            $this->send($connection, ['type' => 'error', 'message' => 'Formato de mensagem inválido.']);
            return;
        }

        if ($payload['type'] === 'reauth') {
            $this->reauthenticate($connection, $state, $payload['password'] ?? null);
            return;
        }

        if ($payload['type'] === 'ping') {
            if ($this->isAuthenticated($connection, $state)) {
                $this->send($connection, ['type' => 'pong']);
            }
            return;
        }

        if (!$this->isAuthenticated($connection, $state)) {
            $this->send($connection, ['type' => 'auth_required']);
            return;
        }
        if ($payload['type'] !== 'input' || !is_string($payload['data'] ?? null)) {
            $this->send($connection, ['type' => 'error', 'message' => 'Entrada de terminal inválida.']);
            return;
        }
        if (strlen($payload['data']) > 128) {
            $this->send($connection, ['type' => 'error', 'message' => 'Entrada muito grande.']);
            return;
        }

        $this->handleInput($connection, $state, $payload['data']);
    }

    public function onClose(ConnectionInterface $connection): void
    {
        if (!$this->connections->offsetExists($connection)) {
            return;
        }
        $state = $this->connections[$connection];
        if ($state['authenticated_at'] !== null) {
            $this->audit->record(
                $state['user_id'],
                'console.end',
                'websocket',
                null,
                ['duration_seconds' => max(0, time() - $state['authenticated_at'])]
            );
        }
        $this->connections->offsetUnset($connection);
    }

    public function onError(ConnectionInterface $connection, Throwable $exception): void
    {
        $reference = bin2hex(random_bytes(8));
        error_log('Console WebSocket failure [' . $reference . ']: ' . get_class($exception));
        $connection->close();
    }

    public function expireConnections(?int $now = null): void
    {
        $now ??= time();
        $expired = [];
        foreach ($this->connections as $connection) {
            $state = $this->connections[$connection];
            if (
                $now - $state['connected_at'] >= self::SESSION_SECONDS
                || ($state['authenticated_at'] !== null && $now - $state['authenticated_at'] >= self::SESSION_SECONDS)
                || !$this->sessionIsActive($state['session_id'], $state['user_id'])
            ) {
                $expired[] = $connection;
            }
        }
        foreach ($expired as $connection) {
            $this->send($connection, ['type' => 'expired']);
            $connection->close();
        }
    }

    private function reauthenticate(ConnectionInterface $connection, array $state, mixed $password): void
    {
        if ($state['authenticated_at'] !== null) {
            $this->send($connection, ['type' => 'error', 'message' => 'Esta sessão já foi autenticada.']);
            return;
        }
        if ($this->passwordRateLimited($state['session_id'])) {
            $this->audit->record($state['user_id'], 'console.auth_rate_limited', 'websocket', null);
            $this->send($connection, ['type' => 'error', 'message' => 'Limite de tentativas atingido; tente novamente em 15 minutos.']);
            $connection->close();
            return;
        }
        if (!is_string($password) || $password === '' || strlen($password) > 1024) {
            $this->failedPassword($connection, $state);
            return;
        }

        $stmt = $this->database->pdo()->prepare(
            'SELECT password_hash FROM users WHERE id = :id AND role = \'admin\' AND is_active = 1'
        );
        $stmt->execute(['id' => $state['user_id']]);
        $passwordHash = $stmt->fetchColumn();
        if (!is_string($passwordHash) || !password_verify($password, $passwordHash)) {
            $this->failedPassword($connection, $state);
            return;
        }

        $state['authenticated_at'] = time();
        $this->connections[$connection] = $state;
        unset($this->passwordAttempts[$state['session_id']]);
        $this->audit->record(
            $state['user_id'],
            'console.start',
            'websocket',
            null,
            ['transport' => 'websocket']
        );
        $this->send($connection, ['type' => 'ready', 'valid_for_seconds' => self::SESSION_SECONDS]);
        $this->send($connection, ['type' => 'output', 'data' => "VPS Admin console (somente consulta)\r\nDigite help para ver os comandos.\r\n"]);
        $this->send($connection, ['type' => 'prompt']);
    }

    private function failedPassword(ConnectionInterface $connection, array $state): void
    {
        $now = time();
        foreach ($this->passwordAttempts as $sessionId => $attempt) {
            if ($now - $attempt['started_at'] >= self::SESSION_SECONDS) {
                unset($this->passwordAttempts[$sessionId]);
            }
        }
        $attempt = $this->passwordAttempts[$state['session_id']] ?? [
            'count' => 0,
            'started_at' => $now,
        ];
        if ($now - $attempt['started_at'] >= self::SESSION_SECONDS) {
            $attempt = ['count' => 0, 'started_at' => $now];
        }
        $attempt['count']++;
        $this->passwordAttempts[$state['session_id']] = $attempt;
        $this->audit->record($state['user_id'], 'console.auth_failed', 'websocket', null);
        if ($attempt['count'] >= self::MAX_FAILED_PASSWORDS) {
            $this->send($connection, ['type' => 'error', 'message' => 'Muitas tentativas; conexão encerrada.']);
            $connection->close();
            return;
        }
        $this->send($connection, ['type' => 'auth_failed', 'message' => 'Senha inválida.']);
    }

    private function passwordRateLimited(string $sessionId): bool
    {
        $attempt = $this->passwordAttempts[$sessionId] ?? null;
        if ($attempt === null) {
            return false;
        }
        if (time() - $attempt['started_at'] >= self::SESSION_SECONDS) {
            unset($this->passwordAttempts[$sessionId]);
            return false;
        }
        return $attempt['count'] >= self::MAX_FAILED_PASSWORDS;
    }

    private function isAuthenticated(ConnectionInterface $connection, array $state): bool
    {
        if ($state['authenticated_at'] === null) {
            return false;
        }
        if (time() - $state['authenticated_at'] >= self::SESSION_SECONDS) {
            $this->send($connection, ['type' => 'expired']);
            $connection->close();
            return false;
        }
        return true;
    }

    private function handleInput(ConnectionInterface $connection, array $state, string $data): void
    {
        foreach (str_split($data) as $character) {
            if ($state['skip_lf'] && $character === "\n") {
                $state['skip_lf'] = false;
                continue;
            }
            $state['skip_lf'] = false;

            if ($character === "\r" || $character === "\n") {
                $state['skip_lf'] = $character === "\r";
                $command = trim($state['input']);
                $state['input'] = '';
                $this->send($connection, ['type' => 'output', 'data' => "\r\n"]);
                if ($command !== '') {
                    $this->executeCommand($connection, $state, $command);
                }
                $this->send($connection, ['type' => 'prompt']);
                continue;
            }
            if ($character === "\x03") {
                $state['input'] = '';
                $this->send($connection, ['type' => 'output', 'data' => "^C\r\n"]);
                $this->send($connection, ['type' => 'prompt']);
                continue;
            }
            if ($character === "\x08" || $character === "\x7f") {
                if ($state['input'] !== '') {
                    $state['input'] = substr($state['input'], 0, -1);
                    $this->send($connection, ['type' => 'output', 'data' => "\x08 \x08"]);
                }
                continue;
            }
            if (preg_match('/^[\x20-\x7E]$/', $character) !== 1) {
                continue;
            }
            if (strlen($state['input']) >= self::MAX_INPUT_BYTES) {
                $this->send($connection, ['type' => 'error', 'message' => 'Comando excede o limite de entrada.']);
                $state['input'] = '';
                continue;
            }
            $state['input'] .= $character;
            $this->send($connection, ['type' => 'output', 'data' => $character]);
        }
        $this->connections[$connection] = $state;
    }

    private function executeCommand(ConnectionInterface $connection, array $state, string $command): void
    {
        try {
            $result = $this->commands->run($command);
        } catch (\InvalidArgumentException $exception) {
            $this->audit->record(
                $state['user_id'],
                'console.command_rejected',
                'websocket',
                null,
                ['command' => substr($command, 0, self::MAX_INPUT_BYTES)]
            );
            $this->send($connection, ['type' => 'output', 'data' => $exception->getMessage() . "\r\n"]);
            return;
        } catch (Throwable $exception) {
            $reference = bin2hex(random_bytes(8));
            error_log('Console command failure [' . $reference . ']: ' . get_class($exception));
            $this->audit->record(
                $state['user_id'],
                'console.command_failed',
                'websocket',
                null,
                ['command' => $command]
            );
            $this->send($connection, ['type' => 'output', 'data' => "Falha ao executar comando permitido.\r\n"]);
            return;
        }

        $this->audit->record(
            $state['user_id'],
            'console.command',
            'websocket',
            null,
            ['command' => $command, 'exit_code' => $result['exit_code']]
        );
        $this->send($connection, ['type' => $result['clear'] ? 'clear' : 'output', 'data' => $result['output']]);
    }

    private function findAdminSession(string $sessionId): ?array
    {
        $stmt = $this->database->pdo()->prepare(
            'SELECT u.id, u.email
             FROM sessions s
             JOIN users u ON u.id = s.user_id
             WHERE s.id = :id AND s.expires_at > :now
               AND u.role = \'admin\' AND u.is_active = 1'
        );
        $stmt->execute(['id' => $sessionId, 'now' => gmdate('Y-m-d\TH:i:s\Z')]);
        $identity = $stmt->fetch();
        return is_array($identity) ? $identity : null;
    }

    private function sessionIsActive(string $sessionId, int $userId): bool
    {
        $stmt = $this->database->pdo()->prepare(
            'SELECT 1
             FROM sessions s
             JOIN users u ON u.id = s.user_id
             WHERE s.id = :session_id AND s.user_id = :user_id AND s.expires_at > :now
               AND u.role = \'admin\' AND u.is_active = 1'
        );
        $stmt->execute([
            'session_id' => $sessionId,
            'user_id' => $userId,
            'now' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
        return $stmt->fetchColumn() !== false;
    }

    private function sessionCookie(string $cookieHeader): ?string
    {
        if (strlen($cookieHeader) > 8192) {
            return null;
        }
        $sessionId = null;
        foreach (explode(';', $cookieHeader) as $cookie) {
            $parts = explode('=', trim($cookie), 2);
            if (($parts[0] ?? '') !== 'panel_session') {
                continue;
            }
            if ($sessionId !== null || !isset($parts[1]) || preg_match('/^[a-f0-9]{64}$/', $parts[1]) !== 1) {
                return null;
            }
            $sessionId = $parts[1];
        }
        return $sessionId;
    }

    private function isValidOrigin(RequestInterface $request): bool
    {
        $origin = $request->getHeaderLine('Origin');
        $hostHeader = $request->getHeaderLine('Host');
        $forwardedProto = strtolower(trim(explode(',', $request->getHeaderLine('X-Forwarded-Proto'))[0] ?: 'http'));
        if (strlen($origin) > 512 || strlen($hostHeader) > 255) {
            return false;
        }
        $originParts = parse_url($origin);
        $hostParts = parse_url('http://' . $hostHeader);
        if (
            !is_array($originParts)
            || !is_array($hostParts)
            || !in_array($originParts['scheme'] ?? '', ['http', 'https'], true)
            || !in_array($forwardedProto, ['http', 'https'], true)
            || strtolower((string) ($originParts['scheme'] ?? '')) !== $forwardedProto
            || !isset($originParts['host'], $hostParts['host'])
            || array_key_exists('user', $originParts)
            || array_key_exists('pass', $originParts)
            || array_key_exists('path', $originParts)
            || array_key_exists('query', $originParts)
            || array_key_exists('fragment', $originParts)
            || array_key_exists('user', $hostParts)
            || array_key_exists('pass', $hostParts)
            || array_key_exists('path', $hostParts)
            || array_key_exists('query', $hostParts)
            || array_key_exists('fragment', $hostParts)
        ) {
            return false;
        }

        $originHost = strtolower($originParts['host']);
        $requestHost = strtolower($hostParts['host']);
        $originPort = $originParts['port'] ?? ($forwardedProto === 'https' ? 443 : 80);
        $requestPort = $hostParts['port'] ?? ($forwardedProto === 'https' ? 443 : 80);
        return $originHost === $requestHost && $originPort === $requestPort;
    }

    private function send(ConnectionInterface $connection, array $payload): void
    {
        $connection->send(json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        ));
    }
}

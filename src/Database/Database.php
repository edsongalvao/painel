<?php

declare(strict_types=1);

namespace Panel\Database;

/**
 * Conexão PDO com SQLite em WAL mode.
 *
 * A conexão é mantida viva durante a vida do processo. No modo Worker do
 * FrankenPHP isso é seguro: o estado do PDO pertence ao banco, não à memória
 * do processo, e o modo WAL permite leitores concorrentes sem bloquear o
 * escritor.
 */
final class Database
{
    private ?\PDO $pdo = null;

    private bool $migrated = false;

    public function __construct(
        private readonly string $path,
        private readonly bool $memory = false,
    ) {
    }

    public static function inMemory(): self
    {
        return new self(':memory:', true);
    }

    public function path(): string
    {
        return $this->path;
    }

    public function pdo(): \PDO
    {
        if ($this->pdo === null) {
            $this->pdo = $this->connect();
        }

        return $this->pdo;
    }

    /**
     * @param array<string|int, mixed> $params
     */
    public function execute(string $sql, array $params = []): \PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    /**
     * @param array<string|int, mixed> $params
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->execute($sql, $params)->fetchAll();

        return $rows;
    }

    /**
     * @param array<string|int, mixed> $params
     *
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->execute($sql, $params)->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string|int, mixed> $params
     */
    public function fetchValue(string $sql, array $params = []): mixed
    {
        $value = $this->execute($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * @template T
     *
     * @param callable(\PDO): T $callback
     *
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();

        try {
            $result = $callback($pdo);
            $pdo->commit();

            return $result;
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }
    }

    public function migrate(): void
    {
        if ($this->migrated) {
            return;
        }

        (new Migrator($this))->migrate();

        $this->migrated = true;
    }

    public function schemaVersion(): int
    {
        return (int) $this->pdo()->query('PRAGMA user_version')->fetchColumn();
    }

    private function connect(): \PDO
    {
        $dsn = $this->memory ? 'sqlite::memory:' : 'sqlite:' . $this->path;

        if (!$this->memory) {
            $directory = dirname($this->path);

            if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
                throw new \RuntimeException('Não foi possível criar o diretório do banco: ' . $directory);
            }
        }

        $pdo = new \PDO($dsn, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);

        // WAL mode: leitores não bloqueiam o escritor e o escritor não bloqueia
        // os leitores. Em bancos em memória o journal_mode é ignorado.
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA foreign_keys = ON');

        return $pdo;
    }
}

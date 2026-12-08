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
    /**
     * Permissão do arquivo de banco: só o dono lê e escreve.
     *
     * O mesmo alvo vale para o `-wal` e o `-shm`: eles são arquivos do
     * mesmo banco e carregam o mesmo dado.
     */
    public const FILE_MODE = 0600;

    /** Permissão do diretório do banco: o dono e o grupo do painel. */
    public const DIRECTORY_MODE = 0750;

    /**
     * A umask que faz um arquivo criado pelo SQLite nascer privado.
     *
     * O SQLite cria o arquivo do banco, o `-wal` e o `-shm` com a umask do
     * processo: sem esta janela restritiva, eles nasceriam legíveis pelo
     * grupo e pelos outros.
     */
    private const FILE_UMASK = 0077;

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

        // A migração é a primeira escrita do banco: é nela que o SQLite
        // cria o `-wal` e o `-shm`. A janela de umask restritiva garante
        // que eles nasçam privados.
        $previousUmask = umask(self::FILE_UMASK);

        try {
            (new Migrator($this))->migrate();
        } finally {
            umask($previousUmask);
        }

        $this->restrictPermissions();

        $this->migrated = true;
    }

    /**
     * Restringe o arquivo do banco e os arquivos auxiliares.
     *
     * O `-wal` e o `-shm` já nascem dentro da janela de umask restritiva;
     * o chmod cobre o caso de um banco que existia antes, criado com uma
     * umask mais aberta.
     */
    public function restrictPermissions(): void
    {
        if ($this->memory) {
            return;
        }

        foreach ([$this->path, $this->path . '-wal', $this->path . '-shm'] as $file) {
            if (is_file($file)) {
                @chmod($file, self::FILE_MODE);
            }
        }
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

            if (!is_dir($directory) && !@mkdir($directory, self::DIRECTORY_MODE, true) && !is_dir($directory)) {
                throw new \RuntimeException('Não foi possível criar o diretório do banco: ' . $directory);
            }

            @chmod($directory, self::DIRECTORY_MODE);
        }

        // O SQLite cria o arquivo do banco — e os arquivos `-wal` e `-shm` —
        // com a umask do processo. A janela restritiva garante que eles
        // nasçam privados.
        $previousUmask = umask(self::FILE_UMASK);

        try {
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
        } finally {
            umask($previousUmask);
        }

        $this->restrictPermissions();

        return $pdo;
    }
}

<?php

declare(strict_types=1);

namespace Panel\Database;

use PDO;
use RuntimeException;

final class Database
{
    public const METRIC_RETENTION_SECONDS = 86400;

    private PDO $pdo;
    private string $path;

    public function __construct(?string $path = null)
    {
        $path ??= getenv('PANEL_DB_PATH') ?: dirname(__DIR__, 2) . '/data/panel.sqlite';
        $this->path = $path;
        $directory = dirname($path);
        if (!is_dir($directory)) {
            if (!mkdir($directory, 0750, true) && !is_dir($directory)) {
                throw new RuntimeException('Não foi possível criar o diretório do banco.');
            }
        }
        if (is_link($directory) || is_link($path)) {
            throw new RuntimeException('Caminho do banco de dados inválido.');
        }
        if (file_exists($path) && !is_file($path)) {
            throw new RuntimeException('Caminho do banco de dados inválido.');
        }
        if (!file_exists($path)) {
            $handle = fopen($path, 'x+b');
            if ($handle === false) {
                throw new RuntimeException('Não foi possível criar o arquivo do banco.');
            }
            if (!chmod($path, 0600)) {
                fclose($handle);
                unlink($path);
                throw new RuntimeException('Não foi possível proteger o banco de dados.');
            }
            fclose($handle);
        }
        if (!chmod($path, 0600)) {
            throw new RuntimeException('Não foi possível proteger o banco de dados.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && (fileperms($path) & 0777) !== 0600) {
            throw new RuntimeException('Permissões inseguras no banco de dados.');
        }

        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA synchronous = NORMAL');
        $this->pdo->exec('PRAGMA temp_store = MEMORY');
        foreach ([$path . '-wal', $path . '-shm'] as $sidecar) {
            if (file_exists($sidecar)) {
                if (is_link($sidecar) || !chmod($sidecar, 0600)) {
                    throw new RuntimeException('Não foi possível proteger os arquivos auxiliares do banco.');
                }
                if (PHP_OS_FAMILY !== 'Windows' && (fileperms($sidecar) & 0777) !== 0600) {
                    throw new RuntimeException('Permissões inseguras nos arquivos auxiliares do banco.');
                }
            }
        }
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function migrate(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL CHECK(role IN (\'admin\', \'operator\')),
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS sessions (
                id TEXT PRIMARY KEY,
                user_id INTEGER NULL,
                csrf_token TEXT NOT NULL,
                ip_address TEXT NULL,
                user_agent TEXT NULL,
                expires_at TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NULL,
                action TEXT NOT NULL,
                target TEXT NOT NULL,
                ip_address TEXT NULL,
                details_json TEXT NOT NULL DEFAULT \'{}\',
                created_at TEXT NOT NULL,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
            )'
        );
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_sessions_user ON sessions(user_id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_sessions_expiry ON sessions(expires_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_logs(created_at)');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS apps (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE,
                preset TEXT NOT NULL,
                domain TEXT NULL,
                compose_path TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT \'stopped\',
                env_ciphertext TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS databases (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE,
                engine TEXT NOT NULL CHECK(engine IN (\'postgresql\', \'mysql\', \'redis\')),
                container_name TEXT NOT NULL,
                volume_name TEXT NOT NULL,
                credentials_ciphertext TEXT NULL,
                status TEXT NOT NULL DEFAULT \'stopped\',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS firewall_rules (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                action TEXT NOT NULL CHECK(action IN (\'allow\', \'deny\', \'delete\')),
                protocol TEXT NOT NULL DEFAULT \'tcp\',
                port TEXT NOT NULL,
                source TEXT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS ssh_keys (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                fingerprint TEXT NOT NULL UNIQUE,
                label TEXT NOT NULL,
                key_type TEXT NOT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL,
                revoked_at TEXT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS metric_samples (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                sampled_at TEXT NOT NULL,
                cpu_percent REAL NOT NULL,
                ram_used_mb REAL NOT NULL,
                ram_percent REAL NOT NULL,
                swap_used_mb REAL NOT NULL,
                swap_percent REAL NOT NULL,
                disk_used_gb REAL NOT NULL,
                disk_percent REAL NOT NULL,
                load_1m REAL NOT NULL,
                load_5m REAL NOT NULL,
                load_15m REAL NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_metric_sample_minute
             ON metric_samples(strftime(\'%Y-%m-%dT%H:%M\', sampled_at))'
        );
        $this->pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_metric_sample_time
             ON metric_samples(sampled_at)'
        );
        $this->pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_apps_status ON apps(status)'
        );
        $this->pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_databases_engine ON databases(engine)'
        );
        $this->pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_firewall_active ON firewall_rules(is_active)'
        );
        $this->pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_ssh_keys_active ON ssh_keys(is_active)'
        );
    }

    public function pruneMetricSamples(?int $olderThanSeconds = null): int
    {
        $olderThanSeconds ??= self::METRIC_RETENTION_SECONDS;
        $threshold = gmdate(
            'Y-m-d\TH:i:s\Z',
            time() - $olderThanSeconds
        );
        $stmt = $this->pdo->prepare(
            'DELETE FROM metric_samples WHERE sampled_at < :threshold'
        );
        $stmt->execute(['threshold' => $threshold]);
        return $stmt->rowCount();
    }

    public function recordMetric(array $metric): bool
    {
        $sampledAt = $metric['sampled_at'] ?? gmdate('Y-m-d\TH:i:s\Z');
        $minute = substr($sampledAt, 0, 16);
        $check = $this->pdo->prepare(
            'SELECT 1 FROM metric_samples
             WHERE substr(sampled_at, 1, 16) = :minute LIMIT 1'
        );
        $check->execute(['minute' => $minute]);
        if ($check->fetchColumn() !== false) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO metric_samples (
                sampled_at, cpu_percent, ram_used_mb, ram_percent,
                swap_used_mb, swap_percent, disk_used_gb, disk_percent,
                load_1m, load_5m, load_15m
             ) VALUES (
                :sampled_at, :cpu_percent, :ram_used_mb, :ram_percent,
                :swap_used_mb, :swap_percent, :disk_used_gb, :disk_percent,
                :load_1m, :load_5m, :load_15m
             )'
        );
        $stmt->execute([
            'sampled_at' => $sampledAt,
            'cpu_percent' => (float) ($metric['cpu_percent'] ?? 0),
            'ram_used_mb' => (float) ($metric['ram_used_mb'] ?? 0),
            'ram_percent' => (float) ($metric['ram_percent'] ?? 0),
            'swap_used_mb' => (float) ($metric['swap_used_mb'] ?? 0),
            'swap_percent' => (float) ($metric['swap_percent'] ?? 0),
            'disk_used_gb' => (float) ($metric['disk_used_gb'] ?? 0),
            'disk_percent' => (float) ($metric['disk_percent'] ?? 0),
            'load_1m' => (float) ($metric['load_1m'] ?? 0),
            'load_5m' => (float) ($metric['load_5m'] ?? 0),
            'load_15m' => (float) ($metric['load_15m'] ?? 0),
        ]);
        return true;
    }

    public function transaction(callable $callback): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $callback($this->pdo);
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}

<?php

declare(strict_types=1);

namespace Panel\Database;

/**
 * Migrações do esquema SQLite.
 *
 * A versão aplicada é registrada em PRAGMA user_version. Cada migração é
 * executada uma única vez, dentro de uma transação, e o número da migração é
 * sempre maior que a versão anterior.
 *
 * Os comandos usam `IF NOT EXISTS` de propósito: no modo Worker do
 * FrankenPHP cada thread constrói a aplicação no seu próprio processo, e as
 * threads sobem ao mesmo tempo. Sem isso, a thread que chegasse depois
 * encontraria a tabela já criada e a migração inteira falharia.
 */
final class Migrator
{
    /**
     * @var array<int, list<string>>
     */
    private const MIGRATIONS = [
        1 => [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL CHECK (role IN ('admin', 'operator')),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                last_login_at TEXT
            )
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS sessions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                token_hash TEXT NOT NULL UNIQUE,
                csrf_token TEXT NOT NULL,
                reauth_at TEXT,
                ip_address TEXT,
                user_agent TEXT,
                created_at TEXT NOT NULL,
                last_seen_at TEXT NOT NULL,
                expires_at TEXT NOT NULL
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_sessions_token_hash ON sessions (token_hash)',
            'CREATE INDEX IF NOT EXISTS idx_sessions_user ON sessions (user_id)',
            'CREATE INDEX IF NOT EXISTS idx_sessions_expires ON sessions (expires_at)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
                action TEXT NOT NULL,
                target TEXT,
                ip_address TEXT,
                details_json TEXT,
                created_at TEXT NOT NULL
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_logs (created_at)',
            'CREATE INDEX IF NOT EXISTS idx_audit_user ON audit_logs (user_id)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS apps (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                slug TEXT NOT NULL UNIQUE,
                domain TEXT,
                type TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending',
                compose_path TEXT,
                env_cipher TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS databases (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE,
                type TEXT NOT NULL,
                engine_version TEXT,
                host TEXT NOT NULL DEFAULT 'panel_internal_net',
                port INTEGER NOT NULL,
                database_name TEXT NOT NULL,
                username TEXT NOT NULL,
                password_cipher TEXT,
                volume TEXT,
                status TEXT NOT NULL DEFAULT 'pending',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS firewall_rules (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                action TEXT NOT NULL CHECK (action IN ('allow', 'deny')),
                port INTEGER NOT NULL,
                protocol TEXT NOT NULL DEFAULT 'tcp' CHECK (protocol IN ('tcp', 'udp')),
                comment TEXT,
                created_at TEXT NOT NULL,
                UNIQUE (action, port, protocol)
            )
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS metric_samples (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cpu_percent REAL NOT NULL DEFAULT 0,
                ram_used_mb REAL NOT NULL DEFAULT 0,
                ram_percent REAL NOT NULL DEFAULT 0,
                swap_used_mb REAL NOT NULL DEFAULT 0,
                swap_percent REAL NOT NULL DEFAULT 0,
                disk_used_gb REAL NOT NULL DEFAULT 0,
                disk_percent REAL NOT NULL DEFAULT 0,
                load1 REAL NOT NULL DEFAULT 0,
                load5 REAL NOT NULL DEFAULT 0,
                load15 REAL NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS idx_metric_samples_created ON metric_samples (created_at)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS panel_domains (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                domain TEXT NOT NULL UNIQUE,
                purpose TEXT NOT NULL DEFAULT 'panel',
                status TEXT NOT NULL DEFAULT 'pending',
                cert_expires_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS settings (
                key TEXT PRIMARY KEY,
                value TEXT,
                updated_at TEXT NOT NULL
            )
            SQL,
        ],
        2 => [
            // As variáveis que cada aplicação recebe. O valor NÃO fica aqui:
            // ele vive cifrado no EnvStore, e o deploy o injeta no ambiente
            // do processo do Docker Compose. A tabela guarda só a ligação.
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS app_variables (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                app_id INTEGER NOT NULL REFERENCES apps(id) ON DELETE CASCADE,
                name TEXT NOT NULL,
                created_at TEXT NOT NULL,
                UNIQUE (app_id, name)
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS idx_app_variables_app ON app_variables (app_id)',
        ],
        3 => [
            // Os sites publicados pelo proxy gerenciado. O Caddyfile do painel
            // é o que está no ar; esta tabela é o registro do que o painel
            // administrou — e o que ele sabe recriar.
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS proxy_sites (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                domain TEXT NOT NULL UNIQUE,
                target TEXT NOT NULL,
                app_slug TEXT,
                upstream TEXT NOT NULL,
                ssl_mode TEXT NOT NULL DEFAULT 'auto',
                status TEXT NOT NULL DEFAULT 'pending',
                cert_expires_at TEXT,
                last_error TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS idx_proxy_sites_status ON proxy_sites (status)',
        ],
        4 => [
            // As renovações de certificado.
            //
            // A renovação roda em segundo plano, no host: o pedido do
            // navegador termina na hora e o resultado chega depois. Esta
            // tabela é a memória do painel sobre esse processo — ela diz o que
            // foi pedido, por quem, e se já terminou. É ela que garante que a
            // auditoria da conclusão seja escrita uma única vez.
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS proxy_renewals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                domain TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'running',
                requested_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
                ip_address TEXT,
                started_at TEXT NOT NULL,
                finished_at TEXT,
                expires_at TEXT,
                message TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS idx_proxy_renewals_domain ON proxy_renewals (domain)',
            'CREATE INDEX IF NOT EXISTS idx_proxy_renewals_status ON proxy_renewals (status)',
        ],
    ];

    public function __construct(private readonly Database $database)
    {
    }

    public function migrate(): void
    {
        $current = $this->database->schemaVersion();

        foreach (self::MIGRATIONS as $version => $statements) {
            if ($version <= $current) {
                continue;
            }

            $this->database->transaction(function () use ($statements, $version): void {
                foreach ($statements as $statement) {
                    $this->database->pdo()->exec($statement);
                }

                // PRAGMA não aceita parâmetros preparados.
                $this->database->pdo()->exec('PRAGMA user_version = ' . (int) $version);
            });
        }
    }

    /**
     * @return list<int>
     */
    public function availableVersions(): array
    {
        return array_keys(self::MIGRATIONS);
    }
}

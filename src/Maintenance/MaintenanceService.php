<?php

declare(strict_types=1);

namespace Panel\Maintenance;

use DateTimeImmutable;
use Panel\Audit\AuditLogger;
use Panel\Database\Database;
use Panel\Docker\DockerService;
use Panel\Security\EnvCipher;
use RuntimeException;

final class MaintenanceService
{
    private string $backupDirectory;

    public function __construct(
        private readonly Database $database,
        private readonly AuditLogger $audit,
        private readonly DockerService $docker,
        private readonly EnvCipher $cipher,
        ?string $backupDirectory = null
    ) {
        $this->backupDirectory = $backupDirectory
            ?? (getenv('PANEL_BACKUP_DIR') ?: dirname(__DIR__, 2) . '/data/backups');
        $createdDirectory = false;
        if (!is_dir($this->backupDirectory)) {
            if (!mkdir($this->backupDirectory, 0700, true) && !is_dir($this->backupDirectory)) {
                throw new RuntimeException('Não foi possível criar o diretório de backups.');
            }
            $createdDirectory = true;
        }
        if (is_link($this->backupDirectory)) {
            throw new RuntimeException('Não foi possível proteger o diretório de backups.');
        }
        $defaultBackupDirectory = dirname(__DIR__, 2) . '/data/backups';
        if ($createdDirectory || $this->backupDirectory === $defaultBackupDirectory) {
            if (!chmod($this->backupDirectory, 0700)) {
                throw new RuntimeException('Não foi possível proteger o diretório de backups.');
            }
        }
        if (
            PHP_OS_FAMILY !== 'Windows'
            && (fileperms($this->backupDirectory) & 0777) !== 0700
        ) {
            throw new RuntimeException('Permissões inseguras no diretório de backups.');
        }
    }

    public function backup(): array
    {
        $created = [];
        $stamp = gmdate('Ymd-His');
        $sqliteDump = $this->backupDirectory . '/panel-' . $stamp . '.sql.gz';
        $this->streamCommandToGzip(
            [$this->sqliteBinary(), $this->database->path(), '.dump'],
            $sqliteDump
        );
        $created[] = $sqliteDump;

        $rows = $this->database->pdo()->query(
            'SELECT name, engine, container_name, credentials_ciphertext
             FROM databases ORDER BY id'
        )->fetchAll();
        foreach ($rows as $row) {
            $name = $this->safeName((string) $row['name']);
            $container = (string) $row['container_name'];
            $this->assertContainerName($container);
            $engine = (string) $row['engine'];
            $credentials = [];
            if (is_string($row['credentials_ciphertext']) && $row['credentials_ciphertext'] !== '') {
                $decoded = json_decode($this->cipher->decrypt($row['credentials_ciphertext']), true);
                $credentials = is_array($decoded) ? $decoded : [];
            }

            if ($engine === 'postgresql') {
                $destination = $this->backupDirectory . '/' . $name . '-' . $stamp . '.sql.gz';
                $this->streamCommandToGzip([
                    $this->dockerBinary(),
                    'exec',
                    $container,
                    'pg_dump',
                    '-U',
                    'postgres',
                    'panel',
                ], $destination);
            } elseif ($engine === 'mysql') {
                $password = (string) ($credentials['password'] ?? '');
                if ($password === '') {
                    throw new RuntimeException('Credencial MySQL ausente para backup: ' . $name);
                }
                $destination = $this->backupDirectory . '/' . $name . '-' . $stamp . '.sql.gz';
                $this->streamCommandToGzip([
                    $this->dockerBinary(),
                    'exec',
                    '-i',
                    $container,
                    'sh',
                    '-c',
                    'IFS= read -r MYSQL_PWD; export MYSQL_PWD; exec mysqldump -uroot panel',
                ], $destination, $password . "\n");
            } elseif ($engine === 'redis') {
                $password = (string) ($credentials['password'] ?? '');
                if ($password === '') {
                    throw new RuntimeException('Credencial Redis ausente para backup: ' . $name);
                }
                $this->redisSave($container, $password);
                $destination = $this->backupDirectory . '/' . $name . '-' . $stamp . '.rdb';
                $this->streamCommandToFile([
                    $this->dockerBinary(),
                    'exec',
                    $container,
                    'cat',
                    '/data/dump.rdb',
                ], $destination);
            } else {
                throw new RuntimeException('Engine desconhecida para backup.');
            }
            $created[] = $destination;
        }

        foreach ($created as $path) {
            if (!chmod($path, 0600)) {
                throw new RuntimeException('Não foi possível proteger um arquivo de backup.');
            }
            if (PHP_OS_FAMILY !== 'Windows' && (fileperms($path) & 0777) !== 0600) {
                throw new RuntimeException('Permissões inseguras em um arquivo de backup.');
            }
        }
        $this->audit->record(null, 'maintenance.backup', 'all', null, [
            'files' => array_map('basename', $created),
        ]);
        return $created;
    }

    public function prune(): array
    {
        $removedContainers = $this->pruneStoppedContainers();
        $images = $this->docker->run(['image', 'prune', '--filter', 'dangling=true', '-f']);
        if ($images['code'] !== 0) {
            throw new RuntimeException('Falha ao remover imagens Docker dangling.');
        }
        $removedBackups = $this->pruneBackups();
        $result = [
            'containers_removed' => $removedContainers,
            'images_output' => $images['stdout'],
            'backups_removed' => $removedBackups,
        ];
        $this->audit->record(null, 'maintenance.prune', 'all', null, $result);
        return $result;
    }

    private function pruneStoppedContainers(): int
    {
        $list = $this->docker->run(['ps', '-aq', '--filter', 'status=exited']);
        if ($list['code'] !== 0) {
            throw new RuntimeException('Falha ao listar containers parados.');
        }
        $threshold = time() - 86400;
        $removed = 0;
        foreach (preg_split('/\R/', $list['stdout']) ?: [] as $container) {
            $container = trim($container);
            if ($container === '') {
                continue;
            }
            if (!preg_match('/^[a-f0-9]{12,64}$/i', $container)) {
                throw new RuntimeException('Docker retornou um ID de container inválido.');
            }
            $inspect = $this->docker->run([
                'inspect',
                '--format',
                '{{.State.FinishedAt}}',
                $container,
            ]);
            if ($inspect['code'] !== 0) {
                throw new RuntimeException('Falha ao inspecionar container parado.');
            }
            try {
                $finishedAt = (new DateTimeImmutable($inspect['stdout']))->getTimestamp();
            } catch (\Throwable) {
                throw new RuntimeException('Data de parada do container inválida.');
            }
            if ($finishedAt > 0 && $finishedAt < $threshold) {
                $remove = $this->docker->run(['rm', $container]);
                if ($remove['code'] !== 0) {
                    throw new RuntimeException('Falha ao remover container parado.');
                }
                $removed++;
            }
        }
        return $removed;
    }

    private function pruneBackups(): int
    {
        $removed = 0;
        $threshold = time() - (7 * 86400);
        foreach (new \DirectoryIterator($this->backupDirectory) as $entry) {
            if (!$entry->isFile() || $entry->isLink()) {
                continue;
            }
            $name = $entry->getFilename();
            if (!preg_match('/^[a-z0-9-]+-\d{8}-\d{6}\.(?:sql\.gz|rdb)$/i', $name)) {
                continue;
            }
            if ($entry->getMTime() < $threshold && !unlink($entry->getPathname())) {
                throw new RuntimeException('Falha ao remover backup expirado: ' . $name);
            }
            if ($entry->getMTime() < $threshold) {
                $removed++;
            }
        }
        return $removed;
    }

    private function redisSave(string $container, string $password): void
    {
        $save = $this->docker->runWithInput([
            'exec',
            '-i',
            $container,
            'sh',
            '-c',
            'IFS= read -r REDISCLI_AUTH; export REDISCLI_AUTH; exec redis-cli BGSAVE',
        ], $password . "\n");
        if ($save['code'] !== 0) {
            throw new RuntimeException('Redis não iniciou o backup RDB.');
        }

        $deadline = time() + 60;
        do {
            $status = $this->docker->runWithInput([
                'exec',
                '-i',
                $container,
                'sh',
                '-c',
                'IFS= read -r REDISCLI_AUTH; export REDISCLI_AUTH; exec redis-cli INFO persistence',
            ], $password . "\n");
            if ($status['code'] !== 0) {
                throw new RuntimeException('Falha ao consultar estado do backup Redis.');
            }
            if (str_contains($status['stdout'], 'rdb_bgsave_in_progress:0')
                && str_contains($status['stdout'], 'rdb_last_bgsave_status:ok')) {
                return;
            }
            sleep(1);
        } while (time() < $deadline);
        throw new RuntimeException('Timeout aguardando o backup RDB do Redis.');
    }

    private function streamCommandToGzip(array $command, string $destination, string $input = ''): void
    {
        $temporary = $destination . '.tmp';
        $output = gzopen($temporary, 'wb9');
        if ($output === false) {
            throw new RuntimeException('Não foi possível criar o arquivo gzip.');
        }
        if (!chmod($temporary, 0600)) {
            gzclose($output);
            unlink($temporary);
            throw new RuntimeException('Não foi possível proteger o arquivo gzip.');
        }
        try {
            $this->streamProcess($command, $output, $input, true);
        } catch (\Throwable $exception) {
            gzclose($output);
            @unlink($temporary);
            throw $exception;
        }
        gzclose($output);
        if (!is_file($temporary) || filesize($temporary) === 0 || !rename($temporary, $destination)) {
            @unlink($temporary);
            throw new RuntimeException('Comando de dump não produziu um backup válido.');
        }
    }

    private function streamCommandToFile(array $command, string $destination): void
    {
        $temporary = $destination . '.tmp';
        $output = fopen($temporary, 'wb');
        if ($output === false) {
            throw new RuntimeException('Não foi possível criar o arquivo RDB.');
        }
        if (!chmod($temporary, 0600)) {
            fclose($output);
            unlink($temporary);
            throw new RuntimeException('Não foi possível proteger o arquivo RDB.');
        }
        try {
            $this->streamProcess($command, $output, '', false);
        } catch (\Throwable $exception) {
            fclose($output);
            @unlink($temporary);
            throw $exception;
        }
        fclose($output);
        if (!is_file($temporary) || filesize($temporary) === 0 || !rename($temporary, $destination)) {
            @unlink($temporary);
            throw new RuntimeException('Comando de dump não produziu um RDB válido.');
        }
    }

    private function streamProcess(array $command, mixed $output, string $input, bool $gzip): void
    {
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Não foi possível iniciar o comando de backup.');
        }
        if ($input !== '') {
            fwrite($pipes[0], $input);
        }
        fclose($pipes[0]);
        while (!feof($pipes[1])) {
            $chunk = fread($pipes[1], 1048576);
            if ($chunk === false) {
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                throw new RuntimeException('Falha ao ler o dump de backup.');
            }
            if ($chunk !== '') {
                $written = $gzip ? gzwrite($output, $chunk) : fwrite($output, $chunk);
                if ($written === false) {
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    proc_close($process);
                    throw new RuntimeException('Falha ao gravar o dump de backup.');
                }
            }
        }
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0) {
            throw new RuntimeException(trim((string) $error) ?: 'Comando de backup falhou.');
        }
    }

    private function sqliteBinary(): string
    {
        foreach (['/usr/bin/sqlite3', '/usr/local/bin/sqlite3'] as $binary) {
            if (is_file($binary) && is_executable($binary)) {
                return $binary;
            }
        }
        throw new RuntimeException('sqlite3 CLI não está instalado.');
    }

    private function dockerBinary(): string
    {
        foreach (['/usr/bin/docker', '/usr/local/bin/docker'] as $binary) {
            if (is_file($binary) && is_executable($binary)) {
                return $binary;
            }
        }
        throw new RuntimeException('Docker Engine não está disponível.');
    }

    private function safeName(string $name): string
    {
        if (!preg_match('/^[a-z][a-z0-9-]{1,42}$/', $name)) {
            throw new RuntimeException('Nome de banco inválido para backup.');
        }
        return $name;
    }

    private function assertContainerName(string $name): void
    {
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$/', $name)) {
            throw new RuntimeException('Nome de container inválido para backup.');
        }
    }
}

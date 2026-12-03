<?php

declare(strict_types=1);

namespace Panel\Docker;

use Panel\Database\Database;
use Panel\Security\EnvCipher;
use InvalidArgumentException;
use RuntimeException;

final class DatabaseService
{
    public function __construct(
        private readonly Database $database,
        private readonly DockerService $docker,
        private readonly EnvCipher $cipher
    ) {
    }

    public function create(string $name, string $engine): array
    {
        if (!preg_match('/^[a-z][a-z0-9-]{1,42}$/', $name)) {
            throw new InvalidArgumentException('Nome de banco inválido.');
        }
        if (!in_array($engine, ['postgresql', 'mysql', 'redis'], true)) {
            throw new InvalidArgumentException('Engine de banco inválida.');
        }

        $containerName = 'panel-' . $engine . '-' . $name;
        $volumeName = 'panel-' . $engine . '-volume-' . $name;
        $password = bin2hex(random_bytes(24));
        $arguments = ['volume', 'create', $volumeName];
        $volume = $this->docker->run($arguments);
        if ($volume['code'] !== 0) {
            throw new RuntimeException('Não foi possível criar o volume persistente.');
        }

        $runArguments = [
            'run', '-d',
            '--name', $containerName,
            '--network', 'panel_internal_net',
            '--restart', 'unless-stopped',
            '--volume', $volumeName . ':' . $this->dataPath($engine),
        ];
        $credentials = [];

        if ($engine === 'postgresql') {
            $runArguments[] = '--env';
            $runArguments[] = 'POSTGRES_PASSWORD';
            $runArguments[] = '--env';
            $runArguments[] = 'POSTGRES_DB=panel';
            $runArguments[] = 'postgres:16-alpine';
            $credentials = ['host' => $containerName, 'port' => 5432, 'database' => 'panel', 'password' => $password];
        } elseif ($engine === 'mysql') {
            $runArguments[] = '--env';
            $runArguments[] = 'MYSQL_ROOT_PASSWORD';
            $runArguments[] = '--env';
            $runArguments[] = 'MYSQL_DATABASE=panel';
            $runArguments[] = 'mysql:8.4';
            $credentials = ['host' => $containerName, 'port' => 3306, 'database' => 'panel', 'password' => $password];
        } else {
            $runArguments[] = '--env';
            $runArguments[] = 'REDIS_PASSWORD';
            $runArguments[] = '--entrypoint';
            $runArguments[] = '/bin/sh';
            $runArguments[] = 'redis:7-alpine';
            $runArguments[] = '-c';
            $runArguments[] = 'exec redis-server --requirepass "$REDIS_PASSWORD"';
            $credentials = ['host' => $containerName, 'port' => 6379, 'password' => $password];
        }

        $environment = match ($engine) {
            'postgresql' => ['POSTGRES_PASSWORD' => $password],
            'mysql' => ['MYSQL_ROOT_PASSWORD' => $password],
            'redis' => ['REDIS_PASSWORD' => $password],
        };
        $result = $this->docker->run($runArguments, $environment);
        if ($result['code'] !== 0) {
            throw new RuntimeException('Não foi possível provisionar o banco em Docker.');
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $stmt = $this->database->pdo()->prepare(
            'INSERT INTO databases
                (name, engine, container_name, volume_name, credentials_ciphertext, status, created_at, updated_at)
             VALUES
                (:name, :engine, :container_name, :volume_name, :credentials, \'running\', :created_at, :updated_at)'
        );
        $stmt->execute([
            'name' => $name,
            'engine' => $engine,
            'container_name' => $containerName,
            'volume_name' => $volumeName,
            'credentials' => $this->cipher->encrypt(json_encode($credentials, JSON_UNESCAPED_SLASHES)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'name' => $name,
            'engine' => $engine,
            'container_name' => $containerName,
            'volume_name' => $volumeName,
        ];
    }

    private function dataPath(string $engine): string
    {
        return match ($engine) {
            'postgresql' => '/var/lib/postgresql/data',
            'mysql' => '/var/lib/mysql',
            'redis' => '/data',
        };
    }
}

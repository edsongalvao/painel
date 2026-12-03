<?php

declare(strict_types=1);

namespace Panel\Docker;

use InvalidArgumentException;
use RuntimeException;

final class DockerService
{
    private ?string $dockerBinary = null;

    public function __construct()
    {
        foreach (['/usr/bin/docker', '/usr/local/bin/docker'] as $binary) {
            if (is_file($binary) && is_executable($binary)) {
                $this->dockerBinary = $binary;
                break;
            }
        }
    }

    public function run(array $arguments, array $environment = []): array
    {
        if ($this->dockerBinary === null) {
            throw new RuntimeException('Docker Engine não está disponível.');
        }
        $processEnvironment = array_replace(getenv(), $environment);
        $process = proc_open(
            array_merge([$this->dockerBinary], $arguments),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $processEnvironment
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Não foi possível executar o Docker.');
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        return [
            'code' => $code,
            'stdout' => trim((string) $stdout),
            'stderr' => trim((string) $stderr),
        ];
    }

    public function runWithInput(array $arguments, string $input): array
    {
        if ($this->dockerBinary === null) {
            throw new RuntimeException('Docker Engine não está disponível.');
        }
        $process = proc_open(
            array_merge([$this->dockerBinary], $arguments),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Não foi possível executar o Docker.');
        }
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        return [
            'code' => $code,
            'stdout' => trim((string) $stdout),
            'stderr' => trim((string) $stderr),
        ];
    }

    public function start(string $container): void
    {
        $this->assertName($container);
        $result = $this->run(['start', $container]);
        $this->throwOnError($result, 'Não foi possível iniciar o container.');
    }

    public function stop(string $container): void
    {
        $this->assertName($container);
        $result = $this->run(['stop', $container]);
        $this->throwOnError($result, 'Não foi possível parar o container.');
    }

    public function restart(string $container): void
    {
        $this->assertName($container);
        $result = $this->run(['restart', $container]);
        $this->throwOnError($result, 'Não foi possível reiniciar o container.');
    }

    public function remove(string $container, bool $removeVolume = false): void
    {
        $this->assertName($container);
        $arguments = ['rm', '-f', $container];
        $result = $this->run($arguments);
        $this->throwOnError($result, 'Não foi possível remover o container.');
    }

    public function inspect(string $container): array
    {
        $this->assertName($container);
        $result = $this->run(['inspect', $container]);
        $this->throwOnError($result, 'Não foi possível consultar o container.');
        $decoded = json_decode($result['stdout'], true);
        if (!is_array($decoded) || !isset($decoded[0])) {
            throw new RuntimeException('Resposta de inspeção inválida.');
        }
        $details = $decoded[0];
        return [
            'name' => ltrim((string) ($details['Name'] ?? $container), '/'),
            'image' => (string) ($details['Config']['Image'] ?? ''),
            'state' => (string) ($details['State']['Status'] ?? 'unknown'),
            'created' => (string) ($details['Created'] ?? ''),
            'ports' => is_array($details['NetworkSettings']['Ports'] ?? null)
                ? $details['NetworkSettings']['Ports']
                : [],
        ];
    }

    public function logs(string $container, int $tail = 100): string
    {
        $this->assertName($container);
        $tail = max(1, min(1000, $tail));
        $result = $this->run(['logs', '--tail', (string) $tail, $container]);
        $this->throwOnError($result, 'Não foi possível ler os logs do container.');
        return $result['stdout'] . ($result['stderr'] !== '' ? "\n" . $result['stderr'] : '');
    }

    public function composeUp(string $composeFile, array $environment = []): void
    {
        if ($this->dockerBinary === null) {
            throw new RuntimeException('Docker Engine não está disponível.');
        }
        if (count($environment) > 100) {
            throw new InvalidArgumentException('Limite de 100 variáveis de ambiente excedido.');
        }
        $processEnvironment = getenv();
        foreach (array_values($environment) as $index => $value) {
            if (!is_string($value) || str_contains($value, "\0")) {
                throw new InvalidArgumentException('Valor de ambiente inválido.');
            }
            $processEnvironment['PANEL_DEPLOY_ENV_' . $index] = $value;
        }
        $process = proc_open([
            $this->dockerBinary,
            'compose',
            '-f',
            $composeFile,
            'up',
            '-d',
        ], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $processEnvironment);
        if (!is_resource($process)) {
            throw new RuntimeException('Não foi possível iniciar o Docker Compose.');
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0) {
            throw new RuntimeException('Docker Compose retornou erro durante o deploy.');
        }
    }

    private function assertName(string $name): void
    {
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$/', $name)) {
            throw new InvalidArgumentException('Nome de container inválido.');
        }
    }

    private function throwOnError(array $result, string $message): void
    {
        if ((int) $result['code'] !== 0) {
            throw new RuntimeException($message);
        }
    }
}

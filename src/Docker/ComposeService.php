<?php

declare(strict_types=1);

namespace Panel\Docker;

use InvalidArgumentException;
use RuntimeException;

final class ComposeService
{
    private const PRESETS = [
        'php-frankenphp',
        'node-api',
        'python-asgi',
        'queue-worker',
    ];

    public function __construct(private readonly string $appsDirectory)
    {
        $this->ensureDirectory($appsDirectory, true);
    }

    public function create(string $name, string $preset, ?string $domain, array $environment): array
    {
        if (!preg_match('/^[a-z][a-z0-9-]{1,42}$/', $name)) {
            throw new InvalidArgumentException('Nome inválido: use letras minúsculas, números e hífens.');
        }
        if (!in_array($preset, self::PRESETS, true)) {
            throw new InvalidArgumentException('Preset Docker inválido.');
        }
        if ($domain !== null && $domain !== '' && !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $domain)) {
            throw new InvalidArgumentException('Domínio inválido.');
        }
        if (count($environment) > 100) {
            throw new InvalidArgumentException('Limite de 100 variáveis de ambiente excedido.');
        }

        $directory = rtrim($this->appsDirectory, '/') . '/' . $name;
        if (is_link($directory) || file_exists($directory)) {
            throw new InvalidArgumentException('Já existe uma aplicação com esse nome.');
        }
        if (!mkdir($directory, 0750)) {
            throw new RuntimeException('Não foi possível criar o diretório da aplicação.');
        }
        $this->ensureDirectory($directory, false);

        $environmentKeys = [];
        foreach ($environment as $key => $value) {
            if (!preg_match('/^[A-Z_][A-Z0-9_]*$/', (string) $key)) {
                throw new InvalidArgumentException('Variável de ambiente inválida.');
            }
            if (!is_string($value)) {
                throw new InvalidArgumentException('Valor de ambiente inválido.');
            }
            if (str_contains($value, "\0")) {
                throw new InvalidArgumentException('Valor de ambiente inválido.');
            }
            $environmentKeys[] = $key;
        }

        $compose = $this->composeYaml($name, $preset, $environmentKeys);
        $composeFile = $directory . '/compose.yaml';
        $this->writeFile($composeFile, $compose, 0640);

        $proxyFile = null;
        if ($domain !== null && $domain !== '') {
            $proxyFile = $directory . '/proxy.caddy.generated';
            $proxyConfig = "# Gerado pelo painel. Importar somente após revisão; não substitui Caddy existente.\n"
                . $domain . " {\n"
                . "    reverse_proxy " . $name . ":8080\n"
                . "}\n";
            $this->writeFile($proxyFile, $proxyConfig, 0640);
        }

        return [
            'directory' => $directory,
            'compose_file' => $composeFile,
            'proxy_file' => $proxyFile,
        ];
    }

    private function composeYaml(string $name, string $preset, array $environmentKeys): string
    {
        $images = [
            'php-frankenphp' => 'dunglas/frankenphp:php8.4',
            'node-api' => 'node:22-alpine',
            'python-asgi' => 'python:3.13-slim',
            'queue-worker' => 'node:22-alpine',
        ];
        $command = $preset === 'queue-worker'
            ? "command: [\"node\", \"worker.js\"]"
            : "command: [\"sh\", \"-c\", \"sleep infinity\"]";
        $environmentYaml = '';
        if ($environmentKeys !== []) {
            $environmentYaml = "    environment:\n";
            foreach ($environmentKeys as $index => $key) {
                $placeholder = '${PANEL_DEPLOY_ENV_' . $index . ':?Required environment variable missing}';
                $environmentYaml .= '      ' . $key . ': '
                    . json_encode($placeholder, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
                    . "\n";
            }
        }

        return "name: panel-" . $name . "\n"
            . "services:\n"
            . "  " . $name . ":\n"
            . "    image: " . $images[$preset] . "\n"
            . "    restart: unless-stopped\n"
            . $environmentYaml
            . "    " . $command . "\n"
            . "    networks:\n"
            . "      - panel_internal_net\n"
            . "\n"
            . "networks:\n"
            . "  panel_internal_net:\n"
            . "    external: true\n";
    }

    public function ensureNetwork(): void
    {
        $process = proc_open([
            '/usr/bin/docker',
            'network',
            'inspect',
            'panel_internal_net',
        ], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($process)) {
            $code = proc_close($process);
            if ($code === 0) {
                return;
            }
        }

        $process = proc_open([
            '/usr/bin/docker',
            'network',
            'create',
            'panel_internal_net',
        ], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Não foi possível criar a rede Docker.');
        }
        $code = proc_close($process);
        if ($code !== 0) {
            throw new RuntimeException('Falha ao criar a rede panel_internal_net.');
        }
    }

    private function ensureDirectory(string $path, bool $recursive): void
    {
        if (is_link($path)) {
            throw new RuntimeException('Diretório de aplicações inválido.');
        }
        $created = false;
        if (!is_dir($path)) {
            if (!mkdir($path, 0750, $recursive) && !is_dir($path)) {
                throw new RuntimeException('Não foi possível criar o diretório de aplicações.');
            }
            $created = true;
        }
        if (is_link($path)) {
            throw new RuntimeException('Não foi possível proteger o diretório de aplicações.');
        }
        if ($created && !chmod($path, 0750)) {
            throw new RuntimeException('Não foi possível proteger o diretório de aplicações.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && (fileperms($path) & 0777) !== 0750) {
            throw new RuntimeException('Permissões inseguras no diretório de aplicações.');
        }
    }

    private function writeFile(string $path, string $contents, int $mode): void
    {
        $temporary = $path . '.tmp-' . bin2hex(random_bytes(8));
        $handle = fopen($temporary, 'x+b');
        if ($handle === false) {
            throw new RuntimeException('Não foi possível criar um arquivo de deploy.');
        }
        if (!chmod($temporary, $mode)) {
            fclose($handle);
            unlink($temporary);
            throw new RuntimeException('Não foi possível proteger um arquivo de deploy.');
        }

        $offset = 0;
        $length = strlen($contents);
        while ($offset < $length) {
            $written = fwrite($handle, substr($contents, $offset));
            if ($written === false || $written === 0) {
                fclose($handle);
                unlink($temporary);
                throw new RuntimeException('Não foi possível gravar um arquivo de deploy.');
            }
            $offset += $written;
        }
        if (!fflush($handle)) {
            fclose($handle);
            unlink($temporary);
            throw new RuntimeException('Não foi possível gravar um arquivo de deploy.');
        }
        fclose($handle);
        if (!chmod($temporary, $mode)) {
            unlink($temporary);
            throw new RuntimeException('Não foi possível proteger um arquivo de deploy.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && (fileperms($temporary) & 0777) !== $mode) {
            unlink($temporary);
            throw new RuntimeException('Permissões inseguras em um arquivo de deploy.');
        }
        if (!rename($temporary, $path)) {
            unlink($temporary);
            throw new RuntimeException('Não foi possível instalar um arquivo de deploy.');
        }
    }
}

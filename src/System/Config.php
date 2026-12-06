<?php

declare(strict_types=1);

namespace Panel\System;

/**
 * Configuração do painel, resolvida a partir do ambiente do processo.
 *
 * Os valores são lidos uma única vez, na inicialização do processo. No modo
 * Worker isso significa que a configuração é constante entre requisições;
 * qualquer valor que dependa da requisição deve ser resolvido por requisição.
 */
final class Config
{
    public function __construct(
        public readonly string $panelDir,
        public readonly string $configDir,
        public readonly string $dataDir,
        public readonly string $publicDir,
        public readonly int $port,
        public readonly bool $debug,
    ) {
    }

    public static function fromEnvironment(string $panelDir): self
    {
        $panelDir = rtrim($panelDir, '/');
        $configDir = rtrim(self::env('PANEL_CONFIG_DIR', '/etc/tinypanel'), '/');
        $dataDir = rtrim(self::env('PANEL_DATA_DIR', $panelDir . '/data'), '/');

        return new self(
            panelDir: $panelDir,
            configDir: $configDir,
            dataDir: $dataDir,
            publicDir: rtrim(self::env('PANEL_PUBLIC_DIR', $panelDir . '/public'), '/'),
            port: self::envInt('PANEL_PORT', 8080),
            debug: self::env('PANEL_DEBUG', '') === '1',
        );
    }

    public function databasePath(): string
    {
        return $this->dataDir . '/panel.sqlite';
    }

    /**
     * Chave do EnvCipher: fora do webroot, com permissão 0600.
     */
    public function envKeyPath(): string
    {
        return $this->configDir . '/env.key';
    }

    /**
     * Arquivo com as variáveis cifradas em repouso.
     */
    public function envStorePath(): string
    {
        return $this->dataDir . '/env/variables.json';
    }

    /**
     * Diretório das aplicações publicadas.
     *
     * Cada aplicação tem um subdiretório com o `compose.yaml` — e nada mais:
     * nenhum `.env` é criado aqui.
     */
    public function appsDir(): string
    {
        return $this->dataDir . '/apps';
    }

    /**
     * O Caddyfile do proxy gerenciado.
     *
     * É o único arquivo que o painel escreve para configurar o proxy. Ele fica
     * fora do webroot e em um diretório próprio, separado do Caddyfile do
     * próprio painel.
     */
    public function proxyCaddyfilePath(): string
    {
        return self::env('PANEL_PROXY_CADDYFILE', $this->configDir . '/proxy/Caddyfile');
    }

    /**
     * Onde o proxy gerenciado guarda certificados e chaves.
     *
     * O padrão é ao lado do armazenamento do Caddy do próprio painel, dentro
     * de XDG_DATA_HOME: os dois nunca dividem um diretório de chaves, e o
     * caminho é o mesmo que a unidade do proxy tem permissão de gravar.
     */
    public function proxyStorageRoot(): string
    {
        $state = rtrim(self::env('XDG_DATA_HOME', $this->dataDir), '/');

        return self::env('PANEL_PROXY_STORAGE', $state . '/proxy');
    }

    /**
     * O endereço da API de administração do proxy gerenciado.
     *
     * Fica em loopback: a API do Caddy permite recarregar a configuração e
     * ler certificados, e não deve escutar na rede.
     */
    public function proxyAdminAddress(): string
    {
        return self::env('PANEL_PROXY_ADMIN', '127.0.0.1:2020');
    }

    /**
     * O e-mail do ACME, quando o administrador configurou um.
     */
    public function acmeEmail(): ?string
    {
        $email = self::env('PANEL_ACME_EMAIL', '');

        return $email === '' ? null : $email;
    }

    public function isProduction(): bool
    {
        return !$this->debug;
    }

    private static function env(string $key, string $default): string
    {
        $value = getenv($key);

        if ($value === false || $value === '') {
            $value = $_SERVER[$key] ?? null;
        }

        if (!is_string($value) || $value === '') {
            return $default;
        }

        return $value;
    }

    private static function envInt(string $key, int $default): int
    {
        $value = self::env($key, (string) $default);

        if (!preg_match('/^[0-9]+$/', $value)) {
            return $default;
        }

        return (int) $value;
    }
}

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

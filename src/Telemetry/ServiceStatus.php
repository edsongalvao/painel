<?php

declare(strict_types=1);

namespace Panel\Telemetry;

/**
 * Estado dos serviços monitorados pelo painel.
 *
 * As verificações são feitas por arquivo e binário — sem executar comandos e
 * sem abrir conexões — para que a tela de serviços responda instantaneamente
 * e não dependa de ferramentas externas no host.
 */
final class ServiceStatus
{
    public const STATUS_OK = 'ok';

    public const STATUS_WARN = 'warn';

    public const STATUS_OFF = 'off';

    public const STATUS_UNKNOWN = 'unknown';

    /**
     * @param array<string, string> $paths Sobrescritas de caminho, usadas nos testes
     */
    public function __construct(
        private readonly string $configDir,
        private readonly array $paths = [],
        private readonly bool $workerMode = false,
    ) {
    }

    /**
     * @return list<array{name: string, label: string, status: string, detail: string}>
     */
    public function all(): array
    {
        return [
            $this->panel(),
            $this->docker(),
            $this->proxy(),
            $this->firewall(),
        ];
    }

    /**
     * @return array{name: string, label: string, status: string, detail: string}
     */
    public function panel(): array
    {
        $sapi = PHP_SAPI;
        $frankenphp = $this->frankenphpVersion();

        if ($frankenphp !== null) {
            $mode = $this->workerMode ? 'Worker mode' : 'modo clássico';

            return [
                'name' => 'panel',
                'label' => 'Painel (FrankenPHP)',
                'status' => self::STATUS_OK,
                'detail' => 'FrankenPHP ' . $frankenphp . ' · ' . $mode . ' · PHP ' . PHP_VERSION,
            ];
        }

        return [
            'name' => 'panel',
            'label' => 'Painel (FrankenPHP)',
            'status' => self::STATUS_WARN,
            'detail' => 'SAPI "' . $sapi . '" — o runtime esperado é o FrankenPHP.',
        ];
    }

    /**
     * @return array{name: string, label: string, status: string, detail: string}
     */
    public function docker(): array
    {
        $socket = $this->path('docker_socket', '/var/run/docker.sock');
        $binary = $this->path('docker_bin', '/usr/bin/docker');

        if (file_exists($socket)) {
            return [
                'name' => 'docker',
                'label' => 'Docker Engine',
                'status' => self::STATUS_OK,
                'detail' => 'Socket acessível em /var/run/docker.sock.',
            ];
        }

        if (file_exists($binary)) {
            return [
                'name' => 'docker',
                'label' => 'Docker Engine',
                'status' => self::STATUS_WARN,
                'detail' => 'Binário presente, mas o socket do daemon não foi encontrado.',
            ];
        }

        return [
            'name' => 'docker',
            'label' => 'Docker Engine',
            'status' => self::STATUS_OFF,
            'detail' => 'Docker não encontrado neste host.',
        ];
    }

    /**
     * @return array{name: string, label: string, status: string, detail: string}
     */
    public function proxy(): array
    {
        $caddyfile = $this->path('caddyfile', $this->configDir . '/Caddyfile');
        $binary = $this->path('caddy_bin', '/usr/bin/caddy');

        if (file_exists($caddyfile) && file_exists($binary)) {
            return [
                'name' => 'proxy',
                'label' => 'Proxy (Caddy)',
                'status' => self::STATUS_OK,
                'detail' => 'Caddy instalado e configuração gerenciada presente.',
            ];
        }

        if (file_exists($caddyfile)) {
            return [
                'name' => 'proxy',
                'label' => 'Proxy (Caddy)',
                'status' => self::STATUS_WARN,
                'detail' => 'Configuração presente, mas o binário do Caddy não foi encontrado.',
            ];
        }

        if (file_exists($binary)) {
            return [
                'name' => 'proxy',
                'label' => 'Proxy (Caddy)',
                'status' => self::STATUS_WARN,
                'detail' => 'Caddy instalado, mas ainda sem configuração gerenciada.',
            ];
        }

        return [
            'name' => 'proxy',
            'label' => 'Proxy (Caddy)',
            'status' => self::STATUS_OFF,
            'detail' => 'Proxy não configurado neste host.',
        ];
    }

    /**
     * @return array{name: string, label: string, status: string, detail: string}
     */
    public function firewall(): array
    {
        $config = $this->path('ufw_conf', '/etc/ufw/ufw.conf');
        $binary = $this->path('ufw_bin', '/usr/sbin/ufw');

        if (file_exists($config) || file_exists($binary)) {
            return [
                'name' => 'firewall',
                'label' => 'Firewall (UFW)',
                'status' => self::STATUS_OK,
                'detail' => 'UFW presente no host.',
            ];
        }

        return [
            'name' => 'firewall',
            'label' => 'Firewall (UFW)',
            'status' => self::STATUS_OFF,
            'detail' => 'UFW não encontrado neste host.',
        ];
    }

    private function frankenphpVersion(): ?string
    {
        $version = $_SERVER['FRANKENPHP_VERSION'] ?? null;

        if (is_string($version) && $version !== '') {
            return $version;
        }

        if (PHP_SAPI === 'frankenphp') {
            return 'worker';
        }

        return null;
    }

    private function path(string $key, string $default): string
    {
        $override = $this->paths[$key] ?? null;

        return is_string($override) && $override !== '' ? $override : $default;
    }
}

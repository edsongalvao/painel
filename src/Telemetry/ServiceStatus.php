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
     * @param bool $workerMode O painel está no modo Worker do FrankenPHP
     * @param bool|null $frankenphp Força (ou nega) o runtime FrankenPHP; null detecta
     */
    public function __construct(
        private readonly string $configDir,
        private readonly array $paths = [],
        private readonly bool $workerMode = false,
        private readonly ?bool $frankenphp = null,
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
        if (!$this->runningOnFrankenphp()) {
            return [
                'name' => 'panel',
                'label' => 'Painel (FrankenPHP)',
                'status' => self::STATUS_WARN,
                'detail' => 'SAPI "' . PHP_SAPI . '" — o runtime esperado é o FrankenPHP.',
            ];
        }

        $version = $this->frankenphpVersion();
        $mode = $this->workerMode ? 'modo Worker' : 'modo clássico';

        return [
            'name' => 'panel',
            'label' => 'Painel (FrankenPHP)',
            'status' => self::STATUS_OK,
            'detail' => 'FrankenPHP'
                . ($version !== null ? ' ' . $version : '')
                . ' · ' . $mode . ' · PHP ' . PHP_VERSION,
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
     * Estado do proxy reverso que atende o painel.
     *
     * O FrankenPHP embute o Caddy: quando o painel é servido por ele, o proxy
     * já está no ar e um binário separado não é esperado no host — procurar
     * `/usr/bin/caddy` ali marcaria um proxy perfeitamente operacional como
     * ausente. Fora do FrankenPHP vale a detecção pelo binário independente.
     *
     * @return array{name: string, label: string, status: string, detail: string}
     */
    public function proxy(): array
    {
        $caddyfile = $this->path('caddyfile', $this->configDir . '/Caddyfile');
        $binary = $this->path('caddy_bin', '/usr/bin/caddy');
        $hasFile = file_exists($caddyfile);
        $hasBinary = file_exists($binary);

        if ($this->runningOnFrankenphp()) {
            $detail = 'Caddy embutido no FrankenPHP atendendo o painel';

            if ($hasFile) {
                $detail .= ' · configuração gerenciada presente';
            }

            if ($hasBinary) {
                $detail .= ' · Caddy independente também instalado';
            }

            return [
                'name' => 'proxy',
                'label' => 'Proxy (Caddy)',
                'status' => $hasFile ? self::STATUS_OK : self::STATUS_WARN,
                'detail' => $hasFile ? $detail . '.' : $detail . ', mas ainda sem configuração gerenciada.',
            ];
        }

        if ($hasFile && $hasBinary) {
            return [
                'name' => 'proxy',
                'label' => 'Proxy (Caddy)',
                'status' => self::STATUS_OK,
                'detail' => 'Caddy instalado e configuração gerenciada presente.',
            ];
        }

        if ($hasFile) {
            return [
                'name' => 'proxy',
                'label' => 'Proxy (Caddy)',
                'status' => self::STATUS_WARN,
                'detail' => 'Configuração presente, mas o binário do Caddy não foi encontrado.',
            ];
        }

        if ($hasBinary) {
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

    /**
     * O runtime atual é o FrankenPHP?
     *
     * Nos dois modos — Worker e clássico — o FrankenPHP serve as requisições
     * com o Caddy embutido, que é o proxy do painel.
     */
    private function runningOnFrankenphp(): bool
    {
        if ($this->frankenphp !== null) {
            return $this->frankenphp;
        }

        return PHP_SAPI === 'frankenphp' || $this->frankenphpVersion() !== null;
    }

    /**
     * Versão do FrankenPHP, quando o runtime a expõe.
     */
    private function frankenphpVersion(): ?string
    {
        $version = $_SERVER['FRANKENPHP_VERSION'] ?? null;

        if (is_string($version) && $version !== '') {
            return $version;
        }

        return null;
    }

    private function path(string $key, string $default): string
    {
        $override = $this->paths[$key] ?? null;

        return is_string($override) && $override !== '' ? $override : $default;
    }
}

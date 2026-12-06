<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * Plano de publicação já validado.
 *
 * O plano é reconstruído no servidor a cada requisição: o navegador nunca
 * manda um plano pronto. Ele carrega o domínio normalizado, o destino e o
 * upstream — nada mais. O arquivo Caddyfile é gerado a partir dele.
 */
final class ProxyPlan
{
    /** Modos de TLS aceitos. */
    public const SSL_MODES = [ProxySite::SSL_AUTO, ProxySite::SSL_INTERNAL, ProxySite::SSL_NONE];

    /** Destinos aceitos. */
    public const TARGETS = [ProxySite::TARGET_APP, ProxySite::TARGET_PANEL, ProxySite::TARGET_MANUAL];

    /** Portas reservadas ao proxy — nunca são upstream de aplicação. */
    public const RESERVED_PORTS = [80, 443];

    /** Host do upstream quando o destino é local. */
    public const LOOPBACK = '127.0.0.1';

    private function __construct(
        public readonly DomainName $domain,
        public readonly string $target,
        public readonly ?string $appSlug,
        public readonly string $upstreamHost,
        public readonly int $upstreamPort,
        public readonly string $sslMode,
    ) {
    }

    /**
     * Monta o plano a partir dos dados do formulário.
     *
     * @param array<string, mixed> $input
     * @param array{panel_port: int, apps: array<string, array{name: string, port: int|null}>} $context
     *
     * @throws ProxyException quando algum campo não passa na validação
     */
    public static function fromInput(array $input, array $context): self
    {
        $domain = DomainName::parse((string) ($input['domain'] ?? ''));

        $target = trim((string) ($input['target'] ?? ProxySite::TARGET_APP));

        if (!in_array($target, self::TARGETS, true)) {
            throw new ProxyException('Destino inválido: ' . ($target === '' ? '(vazio)' : $target));
        }

        $sslMode = trim((string) ($input['ssl_mode'] ?? ProxySite::SSL_AUTO));

        if ($sslMode === '') {
            $sslMode = ProxySite::SSL_AUTO;
        }

        if (!in_array($sslMode, self::SSL_MODES, true)) {
            throw new ProxyException('Modo de TLS inválido: ' . $sslMode);
        }

        $appSlug = null;
        $host = self::LOOPBACK;
        $port = 0;

        if ($target === ProxySite::TARGET_APP) {
            $appSlug = trim((string) ($input['app'] ?? ''));

            if ($appSlug === '') {
                throw new ProxyException('Escolha a aplicação que o domínio vai publicar.');
            }

            $app = $context['apps'][$appSlug] ?? null;

            if ($app === null) {
                throw new ProxyException('A aplicação "' . $appSlug . '" não existe neste painel.');
            }

            $port = (int) ($app['port'] ?? 0);

            if ($port <= 0) {
                throw new ProxyException(
                    'A aplicação "' . $app['name'] . '" não publica porta no host: defina a porta pública no deploy.'
                );
            }
        } elseif ($target === ProxySite::TARGET_PANEL) {
            $port = (int) ($context['panel_port'] ?? 0);

            if ($port <= 0) {
                throw new ProxyException('A porta do painel não foi encontrada na configuração.');
            }
        } else {
            $host = trim((string) ($input['upstream_host'] ?? ''));
            $port = self::parsePort($input['upstream_port'] ?? null);

            if ($host === '') {
                throw new ProxyException('Informe o endereço de destino que o proxy vai encaminhar.');
            }

            if (!self::isValidHost($host)) {
                throw new ProxyException('Endereço de destino inválido: ' . $host);
            }
        }

        if (in_array($port, self::RESERVED_PORTS, true)) {
            throw new ProxyException(
                'A porta ' . $port . ' é reservada ao proxy: escolha o destino em outro endereço.'
            );
        }

        return new self($domain, $target, $appSlug, $host, $port, $sslMode);
    }

    /**
     * O upstream no formato host:porta.
     */
    public function upstream(): string
    {
        return $this->upstreamHost . ':' . $this->upstreamPort;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'domain' => $this->domain->value,
            'target' => $this->target,
            'app' => $this->appSlug,
            'upstream' => $this->upstream(),
            'ssl_mode' => $this->sslMode,
            'url' => $this->sslMode === ProxySite::SSL_NONE
                ? 'http://' . $this->domain->value
                : 'https://' . $this->domain->value,
        ];
    }

    /**
     * @param mixed $value
     */
    private static function parsePort(mixed $value): int
    {
        $raw = trim((string) $value);

        if ($raw === '') {
            throw new ProxyException('Informe a porta de destino.');
        }

        if (preg_match('/^[0-9]{1,5}$/', $raw) !== 1) {
            throw new ProxyException('Porta de destino inválida: ' . $raw);
        }

        $port = (int) $raw;

        if ($port < 1 || $port > 65535) {
            throw new ProxyException('Porta de destino fora do intervalo permitido: ' . $port);
        }

        return $port;
    }

    /**
     * O host do upstream é um endereço ou um nome de máquina válido?
     */
    private static function isValidHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        return preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/i', $host) === 1;
    }
}

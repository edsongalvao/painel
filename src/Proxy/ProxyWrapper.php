<?php

declare(strict_types=1);

namespace Panel\Proxy;

use Panel\Deploy\Wrapper;

/**
 * Operações de proxy no host, pelo wrapper privilegiado.
 *
 * O painel não fala com o systemd nem com o socket do Docker diretamente: as
 * duas operações que dependem de privilégio passam por
 * `/usr/local/bin/panel-wrapper`, que só aceita subcomandos de uma allowlist.
 */
final class ProxyWrapper implements ProxyRunner
{
    /** Tempo máximo de cada operação. */
    public const TIMEOUT_SECONDS = 60;

    /**
     * Tempo máximo do pedido de renovação.
     *
     * O pedido é rápido: ele agenda a renovação e devolve na hora. A
     * renovação em si roda em segundo plano, no host, e o painel acompanha o
     * resultado por leitura do arquivo de estado.
     */
    public const RENEW_TIMEOUT_SECONDS = 30;

    public function __construct(private readonly Wrapper $wrapper = new Wrapper())
    {
    }

    public function state(): HostState
    {
        $result = $this->wrapper->run(['proxy-status'], '', self::TIMEOUT_SECONDS);

        if ($result['status'] !== 0) {
            return HostState::unknown();
        }

        return HostState::fromWrapperOutput($result['stdout']);
    }

    public function reload(): array
    {
        return $this->wrapper->run(['proxy-reload'], '', self::TIMEOUT_SECONDS);
    }

    public function renew(string $domain): array
    {
        // O pedido agenda a renovação: o wrapper devolve assim que o processo
        // em segundo plano está no ar.
        return $this->wrapper->run(['proxy-renew', $domain], '', self::RENEW_TIMEOUT_SECONDS);
    }
}

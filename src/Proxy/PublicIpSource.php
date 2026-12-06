<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * Descoberta do IP público da VPS.
 *
 * O contrato existe pelo mesmo motivo do {@see DnsSource}: o serviço de proxy
 * precisa saber para onde o domínio aponta, e o teste não pode sair para a
 * rede.
 */
interface PublicIpSource
{
    /**
     * Descobre o IP público.
     *
     * @param string|null $observedIp o IP visto na requisição (fallback)
     */
    public function resolve(?string $observedIp = null): PublicIp;
}

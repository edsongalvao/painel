<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * Consulta de DNS.
 *
 * O contrato existe para que o serviço de proxy seja exercitável sem rede: os
 * testes usam uma implementação de mentira e nunca tocam um servidor DNS.
 */
interface DnsSource
{
    /**
     * Os endereços resolvidos para o domínio.
     *
     * @return array{a: list<string>, aaaa: list<string>}
     */
    public function resolve(string $domain): array;

    /**
     * O domínio resolve para algum endereço?
     *
     * @param array{a: list<string>, aaaa: list<string>} $addresses
     */
    public function resolves(array $addresses): bool;

    /**
     * O domínio aponta para o IP informado?
     *
     * @param array{a: list<string>, aaaa: list<string>} $addresses
     */
    public function pointsTo(array $addresses, string $ip): bool;

    /**
     * Todos os endereços resolvidos, em uma lista só.
     *
     * @param array{a: list<string>, aaaa: list<string>} $addresses
     *
     * @return list<string>
     */
    public function flatten(array $addresses): array;
}

<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * Consulta de DNS do domínio publicado.
 *
 * O painel não emite certificado às cegas: ele compara o registro A/AAAA do
 * domínio com o IP público da VPS e diz ao administrador se o nome já aponta
 * para cá. A comparação é apenas informativa — a emissão é do Caddy, via
 * ACME, e ela própria falha se o DNS não estiver propagado.
 */
final class DnsResolver implements DnsSource
{
    /**
     * Os endereços resolvidos para o domínio.
     *
     * @return array{a: list<string>, aaaa: list<string>}
     */
    public function resolve(string $domain): array
    {
        $addresses = ['a' => [], 'aaaa' => []];

        $records = @dns_get_record($domain, DNS_A);

        if (is_array($records)) {
            foreach ($records as $record) {
                $ip = $record['ip'] ?? null;

                if (is_string($ip) && $ip !== '') {
                    $addresses['a'][] = $ip;
                }
            }
        }

        $records = @dns_get_record($domain, DNS_AAAA);

        if (is_array($records)) {
            foreach ($records as $record) {
                $ip = $record['ipv6'] ?? null;

                if (is_string($ip) && $ip !== '') {
                    $addresses['aaaa'][] = $ip;
                }
            }
        }

        return $addresses;
    }

    /**
     * O domínio resolve para algum endereço?
     *
     * @param array{a: list<string>, aaaa: list<string>} $addresses
     */
    public function resolves(array $addresses): bool
    {
        return $addresses['a'] !== [] || $addresses['aaaa'] !== [];
    }

    /**
     * O domínio aponta para o IP informado?
     *
     * @param array{a: list<string>, aaaa: list<string>} $addresses
     */
    public function pointsTo(array $addresses, string $ip): bool
    {
        if ($ip === '') {
            return false;
        }

        foreach ($addresses['a'] as $address) {
            if ($address === $ip) {
                return true;
            }
        }

        foreach ($addresses['aaaa'] as $address) {
            if ($address === $ip) {
                return true;
            }
        }

        return false;
    }

    /**
     * Todos os endereços resolvidos, em uma lista só.
     *
     * @param array{a: list<string>, aaaa: list<string>} $addresses
     *
     * @return list<string>
     */
    public function flatten(array $addresses): array
    {
        return array_values(array_unique(array_merge($addresses['a'], $addresses['aaaa'])));
    }
}

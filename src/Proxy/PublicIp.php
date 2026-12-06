<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * Endereço IP público da VPS, com a origem da descoberta.
 *
 * A origem importa para a tela: um IP vindo da consulta externa é o que o
 * mundo enxerga, um IP vindo da requisição é o do visitante e um IP das
 * interfaces é o da máquina. O painel mostra os três para que o administrador
 * compare com o registro DNS.
 */
final class PublicIp
{
    /**
     * @param list<string> $candidates
     */
    public function __construct(
        public readonly ?string $ip,
        public readonly string $source,
        public readonly array $candidates = [],
    ) {
    }

    public function known(): bool
    {
        return $this->ip !== null && $this->ip !== '';
    }

    /**
     * @param list<string> $candidates
     */
    public function withCandidates(array $candidates): self
    {
        return new self($this->ip, $this->source, $candidates);
    }
}

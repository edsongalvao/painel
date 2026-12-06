<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * Contrato das operações de proxy que dependem do host.
 *
 * As duas operações — ler o estado das portas e recarregar o proxy gerenciado —
 * precisam de privilégio: só o root enxerga o processo que ocupa a porta 80 e
 * só ele recarrega a unidade do systemd. Ambas passam pelo wrapper.
 *
 * O contrato existe para que o serviço de proxy seja exercitável sem host: os
 * testes usam uma implementação de mentira.
 */
interface ProxyRunner
{
    /**
     * O estado do proxy gerenciado e das portas 80/443.
     */
    public function state(): HostState;

    /**
     * Recarrega o proxy gerenciado com o arquivo de configuração atual.
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    public function reload(): array;
}

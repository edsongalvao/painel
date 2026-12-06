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

    /**
     * Pede a renovação do certificado de um domínio publicado.
     *
     * O pedido é agendado, não executado: a renovação reinicia o proxy
     * gerenciado, e o reinício derrubaria a requisição que o disparou. O
     * resultado chega depois, pelo arquivo de estado do host.
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    public function renew(string $domain): array;
}

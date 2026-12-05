<?php

declare(strict_types=1);

namespace Panel\Deploy;

/**
 * Contrato das chamadas ao wrapper privilegiado.
 *
 * Existe para que o serviço de deploy possa ser exercitado sem o host: os
 * testes usam uma implementação que registra o que foi enviado, e o painel
 * usa o {@see Wrapper}, que fala com o `/usr/local/bin/panel-wrapper`.
 */
interface WrapperRunner
{
    /**
     * @param list<string> $arguments
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    public function run(array $arguments, string $stdin = '', int $timeout = 120): array;

    /**
     * A porta está em escuta no host?
     */
    public function portInUse(int $port): ?bool;

    /**
     * O Docker Engine está disponível?
     */
    public function dockerAvailable(): bool;
}

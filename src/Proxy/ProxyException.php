<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * Falha na operação de proxy.
 *
 * A mensagem é escrita para o administrador: ela diz o que aconteceu e o que
 * fazer, sem expor caminhos internos, segredos ou saída de ferramenta.
 */
final class ProxyException extends \RuntimeException
{
}

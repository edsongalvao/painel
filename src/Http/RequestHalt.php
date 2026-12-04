<?php

declare(strict_types=1);

namespace Panel\Http;

/**
 * Interrompe o processamento da requisição sem encerrar o worker do FrankenPHP.
 *
 * Em Worker mode, exit()/die() encerram o processo do worker e forçam um novo
 * boot. Esta exceção devolve o controle ao arquivo público de entrada, que a
 * captura no fim, preservando o worker entre requisições.
 */
final class RequestHalt extends \Exception
{
}

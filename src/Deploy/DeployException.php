<?php

declare(strict_types=1);

namespace Panel\Deploy;

use RuntimeException;

/**
 * Falha previsível do deploy.
 *
 * A mensagem é escrita para quem opera o painel: ela aparece na tela e na
 * resposta da API. Nenhum valor de variável entra na mensagem — quando o erro
 * vem do wrapper, o {@see DeployService} substitui os valores conhecidos por
 * uma máscara antes de devolver o texto.
 */
final class DeployException extends RuntimeException
{
}

<?php

declare(strict_types=1);

namespace Panel\Support;

/**
 * O caminho único de tratamento de erro.
 *
 * Toda falha que chega ao usuário passa por aqui: o detalhe vai para o log
 * do servidor — que é de onde o administrador vai entender o que aconteceu
 * — e o que volta é a mensagem segura, sem caminho interno e sem segredo.
 *
 * Antes desta classe, cada ponto do painel escrevia a exceção por conta
 * própria, e o detalhe vazava de formas diferentes conforme o caminho.
 */
final class Failure
{
    /**
     * Registra a falha no log do servidor e devolve a mensagem segura.
     *
     * @param string $context Onde a falha aconteceu, para o log
     */
    public static function report(\Throwable $exception, string $context): string
    {
        error_log(sprintf(
            'TinyPanel: %s (%s): %s',
            $context,
            $exception::class,
            Sanitizer::log($exception->getMessage())
        ));

        return Sanitizer::display($exception->getMessage());
    }

    /**
     * A mensagem segura de um texto de erro.
     */
    public static function message(string $text): string
    {
        return Sanitizer::display($text);
    }
}

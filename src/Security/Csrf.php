<?php

declare(strict_types=1);

namespace Panel\Security;

/**
 * Tokens CSRF.
 *
 * O token em sessão é comparado em tempo constante. O token de visitante usa
 * o padrão double-submit: o mesmo valor vai para um cookie e para o campo do
 * formulário, e o atacante não consegue ler o cookie da vítima.
 */
final class Csrf
{
    /** Cookie do token de visitante (formulários pré-autenticação). */
    public const GUEST_COOKIE = 'tinypanel_csrf';

    /**
     * Gera um token CSRF.
     *
     * Usa random_bytes: o modo Worker do FrankenPHP não reinicializa os
     * geradores legados (mt_rand, rand, shuffle) entre requisições, então
     * qualquer valor sensível precisa vir de um CSPRNG.
     */
    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function verify(string $expected, ?string $provided): bool
    {
        if ($expected === '' || $provided === null || $provided === '') {
            return false;
        }

        return hash_equals($expected, $provided);
    }

    /**
     * Compara o valor do cookie com o valor enviado no formulário.
     */
    public static function verifyDoubleSubmit(?string $cookieValue, ?string $submitted): bool
    {
        return self::verify($cookieValue ?? '', $submitted);
    }
}

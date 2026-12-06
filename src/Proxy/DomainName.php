<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * Domínio FQDN validado e normalizado.
 *
 * O valor normalizado é o que vai para o Caddyfile e para o banco: minúsculas,
 * punycode quando o nome tem acento, sem esquema, porta ou caminho. A
 * validação é feita uma vez, na entrada, e o objeto carrega o resultado — o
 * resto do sistema nunca manipula o texto cru do navegador.
 */
final class DomainName
{
    /** Cada parte do domínio: letras, números e hífen, sem hífen nas pontas. */
    private const LABEL_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/';

    /** Nomes que não podem virar um endereço publicado. */
    private const RESERVED = ['localhost'];

    private function __construct(public readonly string $value)
    {
    }

    /**
     * Valida e normaliza o domínio informado.
     *
     * @throws ProxyException quando o domínio não serve para um site público
     */
    public static function parse(string $raw): self
    {
        $domain = strtolower(trim($raw));

        if ($domain === '') {
            throw new ProxyException('Informe o domínio que o proxy vai publicar.');
        }

        if (mb_strlen($domain) > 253) {
            throw new ProxyException('O domínio excede o limite de 253 caracteres.');
        }

        if (str_contains($domain, '://') || str_contains($domain, '/') || str_contains($domain, ':')) {
            throw new ProxyException('Informe apenas o domínio, sem esquema, porta ou caminho.');
        }

        if (str_contains($domain, '*')) {
            throw new ProxyException('Domínios curinga (exemplo: *.exemplo.com) não são aceitos.');
        }

        if (filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            throw new ProxyException('Informe um domínio, não um endereço IP.');
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $domain) === 1) {
            throw new ProxyException('O domínio contém caracteres de controle.');
        }

        $ascii = self::toAscii($domain);
        $labels = explode('.', $ascii);

        if (count($labels) < 2) {
            throw new ProxyException('O domínio precisa ter ao menos duas partes (exemplo: app.exemplo.com).');
        }

        foreach ($labels as $label) {
            if (preg_match(self::LABEL_PATTERN, $label) !== 1) {
                throw new ProxyException('O domínio tem uma parte inválida: "' . $label . '".');
            }
        }

        $tld = $labels[count($labels) - 1];

        if (ctype_digit($tld)) {
            throw new ProxyException('O domínio não pode terminar em números.');
        }

        if (in_array($ascii, self::RESERVED, true)) {
            throw new ProxyException('"' . $ascii . '" é um nome reservado e não pode ser publicado.');
        }

        return new self($ascii);
    }

    /**
     * O domínio já é válido?
     */
    public static function isValid(string $raw): bool
    {
        try {
            self::parse($raw);
        } catch (ProxyException) {
            return false;
        }

        return true;
    }

    /**
     * O texto aceito pela versão do navegador (aceita acentos).
     */
    public function display(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    /**
     * Converte para ASCII (punycode) quando o nome tem caracteres não-ASCII.
     */
    private static function toAscii(string $domain): string
    {
        if (preg_match('/^[\x20-\x7e]+$/', $domain) === 1) {
            return $domain;
        }

        if (!function_exists('idn_to_ascii')) {
            throw new ProxyException(
                'Este host não converte nomes internacionalizados: use o domínio em punycode.'
            );
        }

        $info = [];
        $ascii = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46, $info);

        if ($ascii === false || $ascii === '') {
            throw new ProxyException('O domínio não pôde ser convertido para punycode.');
        }

        return strtolower($ascii);
    }
}

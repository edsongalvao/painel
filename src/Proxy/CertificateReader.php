<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * Leitura do certificado emitido para um domínio.
 *
 * O proxy gerenciado guarda os certificados no armazenamento do Caddy. O
 * painel lê o arquivo para informar o prazo de validade e quem emitiu — sem
 * pedir nada ao processo do proxy e sem expor o material da chave.
 */
final class CertificateReader
{
    public function __construct(private readonly ManagedCaddyfile $caddyfile)
    {
    }

    /**
     * O certificado do domínio, quando existe.
     *
     * @return array{expiresAt: string, expiresIn: int, issuer: string}|null
     */
    public function inspect(string $domain): ?array
    {
        $path = $this->latestCertificate($domain);

        if ($path === null) {
            return null;
        }

        $pem = @file_get_contents($path);

        if ($pem === false || $pem === '') {
            return null;
        }

        $parsed = @openssl_x509_parse($pem, false);

        if (!is_array($parsed) || !isset($parsed['validTo_time_t'])) {
            return null;
        }

        $expiresAt = (int) $parsed['validTo_time_t'];

        return [
            'expiresAt' => gmdate('Y-m-d H:i:s', $expiresAt),
            'expiresIn' => $expiresAt - time(),
            'issuer' => self::issuerName($parsed),
        ];
    }

    /**
     * O nome de quem emitiu o certificado.
     *
     * O OpenSSL entrega o emissor como uma lista de campos, com o nome longo
     * (`commonName`) ou o curto (`CN`), conforme a versão. O mesmo campo pode
     * vir como texto ou como lista quando há mais de um valor.
     *
     * @param array<string, mixed> $parsed
     */
    private static function issuerName(array $parsed): string
    {
        $issuer = $parsed['issuer'] ?? null;

        if (!is_array($issuer)) {
            return 'desconhecido';
        }

        $fields = ['commonName', 'organizationName', 'organizationalUnitName', 'CN', 'O', 'OU'];

        foreach ($fields as $field) {
            $value = $issuer[$field] ?? null;

            if (is_string($value) && $value !== '') {
                return $value;
            }

            if (!is_array($value)) {
                continue;
            }

            foreach ($value as $item) {
                if (is_string($item) && $item !== '') {
                    return $item;
                }
            }
        }

        return 'desconhecido';
    }

    /**
     * O certificado mais recente do domínio.
     *
     * O Caddy guarda um arquivo por autoridade emissora. O mais novo é o que
     * está em vigor.
     */
    private function latestCertificate(string $domain): ?string
    {
        $latest = null;
        $latestTime = 0;

        foreach ($this->caddyfile->certificateFiles($domain) as $path) {
            $time = @filemtime($path);

            if ($time === false) {
                continue;
            }

            if ($latest === null || $time > $latestTime) {
                $latest = $path;
                $latestTime = $time;
            }
        }

        return $latest;
    }
}

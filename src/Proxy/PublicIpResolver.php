<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * Descoberta do IP público da VPS.
 *
 * A ordem é a do PRD: primeiro uma consulta externa, depois o IP observado na
 * requisição e, por último, as interfaces locais. A consulta externa tem prazo
 * curto — quando a VPS está atrás de NAT ou sem saída, ela falha rápido e o
 * painel segue com os outros caminhos.
 */
final class PublicIpResolver implements PublicIpSource
{
    /** Serviços consultados, por ordem de preferência. */
    public const SERVICES = [
        'https://api.ipify.org',
        'https://ifconfig.me/ip',
    ];

    /** Prazo de cada consulta, em segundos. */
    public const TIMEOUT_SECONDS = 3;

    /**
     * Descobre o IP público.
     *
     * @param string|null $observedIp o IP visto na requisição (fallback)
     */
    public function resolve(?string $observedIp = null): PublicIp
    {
        $candidates = [];

        foreach (self::SERVICES as $service) {
            $value = $this->query($service);

            if ($value === null) {
                continue;
            }

            $candidates[] = $value;

            return new PublicIp($value, 'externo', $candidates);
        }

        if ($observedIp !== null && $observedIp !== '' && $this->isPublic($observedIp)) {
            $candidates[] = $observedIp;

            return new PublicIp($observedIp, 'requisição', $candidates);
        }

        $local = $this->localAddress();

        if ($local !== null) {
            $candidates[] = $local;

            return new PublicIp($local, 'interface', $candidates);
        }

        return new PublicIp(null, 'desconhecido', $candidates);
    }

    /**
     * Consulta um serviço que devolve o IP em texto puro.
     */
    private function query(string $url): ?string
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => self::TIMEOUT_SECONDS,
                'ignore_errors' => true,
                'header' => "User-Agent: TinyPanel\r\nAccept: text/plain\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $body = @file_get_contents($url, false, $context);

        if ($body === false || $body === '') {
            return null;
        }

        $value = trim((string) $body);

        return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;
    }

    /**
     * O endereço das interfaces locais.
     */
    private function localAddress(): ?string
    {
        $host = gethostname();

        if ($host === false || $host === '') {
            return null;
        }

        $address = gethostbyname($host);

        if ($address === $host || filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        if (str_starts_with($address, '127.')) {
            return null;
        }

        return $address;
    }

    /**
     * O endereço é público (e não um endereço privado ou de loopback)?
     */
    private function isPublic(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }
}

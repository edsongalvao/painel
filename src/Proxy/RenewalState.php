<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * O estado de uma renovação de certificado.
 *
 * A renovação acontece em segundo plano: o proxy gerenciado é reiniciado, e
 * o reinício derruba a conexão de quem está acessando o painel pelo domínio
 * publicado. Por isso o pedido do navegador termina na hora, e o resultado
 * chega depois — por um arquivo de estado que o wrapper escreve e o painel
 * lê.
 *
 * O objeto é a forma normalizada desse arquivo. Ele sabe dizer se a
 * renovação ainda está em andamento e se terminou bem ou mal.
 */
final class RenewalState
{
    /** A renovação foi pedida e ainda não terminou. */
    public const STATUS_RUNNING = 'running';

    /** A renovação terminou e o certificado novo entrou no lugar do antigo. */
    public const STATUS_DONE = 'done';

    /** A renovação terminou mal; o certificado anterior foi restaurado. */
    public const STATUS_FAILED = 'failed';

    public function __construct(
        public readonly string $domain,
        public readonly string $status,
        public readonly ?string $startedAt = null,
        public readonly ?string $finishedAt = null,
        public readonly ?string $expiresAt = null,
        public readonly ?string $message = null,
    ) {
    }

    /**
     * O estado lido do arquivo, quando o arquivo existe e é legível.
     *
     * @param array<string, string> $values
     */
    public static function fromArray(string $domain, array $values): ?self
    {
        $status = $values['status'] ?? '';

        if (!in_array($status, [self::STATUS_RUNNING, self::STATUS_DONE, self::STATUS_FAILED], true)) {
            return null;
        }

        return new self(
            $domain,
            $status,
            self::value($values, 'started_at'),
            self::value($values, 'finished_at'),
            self::value($values, 'expires_at'),
            self::value($values, 'message'),
        );
    }

    /**
     * A renovação ainda está em andamento?
     */
    public function running(): bool
    {
        return $this->status === self::STATUS_RUNNING;
    }

    /**
     * A renovação terminou — bem ou mal?
     */
    public function finished(): bool
    {
        return !$this->running();
    }

    /**
     * A renovação terminou com o certificado novo no lugar?
     */
    public function succeeded(): bool
    {
        return $this->status === self::STATUS_DONE;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'domain' => $this->domain,
            'status' => $this->status,
            'started_at' => $this->startedAt,
            'finished_at' => $this->finishedAt,
            'expires_at' => $this->expiresAt,
            'message' => $this->message,
        ];
    }

    /**
     * @param array<string, string> $values
     */
    private static function value(array $values, string $key): ?string
    {
        $value = trim($values[$key] ?? '');

        return $value === '' ? null : $value;
    }
}

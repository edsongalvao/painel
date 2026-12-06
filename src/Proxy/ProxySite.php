<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * Um site publicado pelo proxy gerenciado.
 *
 * É a linha da tabela `proxy_sites` já convertida em objeto: o domínio, o
 * destino (aplicação, painel ou endereço manual), o upstream e o modo de TLS.
 */
final class ProxySite
{
    public const TARGET_APP = 'app';
    public const TARGET_PANEL = 'panel';
    public const TARGET_MANUAL = 'manual';

    public const SSL_AUTO = 'auto';
    public const SSL_INTERNAL = 'internal';
    public const SSL_NONE = 'none';

    public const STATUS_PENDING = 'pending';
    public const STATUS_ISSUED = 'issued';
    public const STATUS_ERROR = 'error';

    public function __construct(
        public readonly string $domain,
        public readonly string $target,
        public readonly string $upstream,
        public readonly ?string $appSlug = null,
        public readonly string $sslMode = self::SSL_AUTO,
        public readonly string $status = self::STATUS_PENDING,
        public readonly ?string $certExpiresAt = null,
        public readonly ?string $lastError = null,
    ) {
    }

    /**
     * A linha do banco convertida em objeto.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['domain'],
            (string) $row['target'],
            (string) $row['upstream'],
            isset($row['app_slug']) && $row['app_slug'] !== null ? (string) $row['app_slug'] : null,
            (string) ($row['ssl_mode'] ?? self::SSL_AUTO),
            (string) ($row['status'] ?? self::STATUS_PENDING),
            isset($row['cert_expires_at']) && $row['cert_expires_at'] !== null
                ? (string) $row['cert_expires_at']
                : null,
            isset($row['last_error']) && $row['last_error'] !== null ? (string) $row['last_error'] : null,
        );
    }

    /**
     * O endereço público do site.
     */
    public function url(): string
    {
        return $this->sslMode === self::SSL_NONE
            ? 'http://' . $this->domain
            : 'https://' . $this->domain;
    }

    /**
     * O site usa TLS?
     */
    public function secure(): bool
    {
        return $this->sslMode !== self::SSL_NONE;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'domain' => $this->domain,
            'target' => $this->target,
            'upstream' => $this->upstream,
            'app_slug' => $this->appSlug,
            'ssl_mode' => $this->sslMode,
            'status' => $this->status,
            'cert_expires_at' => $this->certExpiresAt,
            'last_error' => $this->lastError,
            'url' => $this->url(),
        ];
    }
}

<?php

declare(strict_types=1);

namespace Panel\Http;

/**
 * Resposta HTTP imutável.
 *
 * Os cabeçalhos são guardados como lista de pares para que a mesma resposta
 * possa carregar mais de um Set-Cookie (sessão e token de visitante).
 */
final class Response
{
    /**
     * @param list<array{0: string, 1: string}> $headers
     * @param (\Closure(): void)|null $stream Produz o corpo em fluxo, quando a resposta é progressiva
     */
    private function __construct(
        private readonly int $status,
        private readonly array $headers,
        private readonly string $body,
        private readonly ?\Closure $stream = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function json(array $data, int $status = 200): self
    {
        $body = json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return new self(
            $status,
            [['Content-Type', 'application/json; charset=utf-8']],
            $body === false ? '{}' : $body,
        );
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($status, [['Content-Type', 'text/html; charset=utf-8']], $html);
    }

    public static function text(string $text, int $status = 200): self
    {
        return new self($status, [['Content-Type', 'text/plain; charset=utf-8']], $text);
    }

    public static function redirect(string $location, int $status = 302): self
    {
        return new self($status, [['Location', $location]], '');
    }

    /**
     * Resposta progressiva de Server-Sent Events.
     *
     * O produtor é executado no envio, depois dos cabeçalhos: é o que permite
     * enviar eventos incrementalmente em vez de montar o corpo inteiro antes.
     */
    public static function sse(callable $producer): self
    {
        return new self(
            200,
            [
                ['Content-Type', 'text/event-stream; charset=utf-8'],
                ['Cache-Control', 'no-cache, no-store, no-transform'],
                ['Connection', 'keep-alive'],
                ['X-Accel-Buffering', 'no'],
            ],
            '',
            \Closure::fromCallable($producer),
        );
    }

    public function withHeader(string $name, string $value): self
    {
        $headers = [];

        foreach ($this->headers as [$header, $headerValue]) {
            if (strcasecmp($header, $name) !== 0) {
                $headers[] = [$header, $headerValue];
            }
        }

        $headers[] = [$name, $value];

        return new self($this->status, $headers, $this->body);
    }

    /**
     * Adiciona um cabeçalho sem remover os anteriores de mesmo nome.
     */
    public function withAddedHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $headers[] = [$name, $value];

        return new self($this->status, $headers, $this->body);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        $map = [];

        foreach ($this->headers as [$name, $value]) {
            $map[$name] = $value;
        }

        return $map;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function headerLines(): array
    {
        return $this->headers;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as [$header, $value]) {
            if (strcasecmp($header, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);

            foreach ($this->headers as [$name, $value]) {
                header($name . ': ' . $value, true);
            }
        }

        if ($this->stream !== null) {
            ($this->stream)();

            return;
        }

        echo $this->body;
    }
}

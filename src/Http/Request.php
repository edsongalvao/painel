<?php

declare(strict_types=1);

namespace Panel\Http;

/**
 * Requisição HTTP imutável.
 *
 * No modo Worker do FrankenPHP as superglobals já são reinicializadas a cada
 * requisição, por isso Request::capture() pode lê-las diretamente.
 */
final class Request
{
    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @param array<string, mixed>  $server
     */
    private function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $headers,
        public readonly string $body,
        public readonly array $server,
        public readonly array $post,
        public readonly array $cookies,
    ) {
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @param array<string, mixed>  $server
     */
    public static function fromArray(
        string $method,
        string $path,
        array $query = [],
        array $headers = [],
        string $body = '',
        array $server = [],
    ): self {
        return new self(
            strtoupper($method),
            self::normalisePath($path),
            $query,
            array_change_key_case($headers, CASE_LOWER),
            $body,
            $server,
            self::parsePost($body, $headers),
            self::parseCookies($headers['cookie'] ?? $headers['Cookie'] ?? ''),
        );
    }

    public static function capture(): self
    {
        $server = $_SERVER;
        $uri = (string) ($server['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));

        $body = '';

        if (!in_array($method, ['GET', 'HEAD'], true)) {
            $raw = file_get_contents('php://input');
            $body = $raw === false ? '' : $raw;
        }

        $headers = self::extractHeaders($server);
        $post = self::parsePost($body, $headers);

        return new self(
            $method,
            self::normalisePath(is_string($path) ? $path : '/'),
            self::stringMap($_GET),
            $headers,
            $body,
            $server,
            $post,
            self::parseCookies($headers['cookie'] ?? ''),
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function queryParam(string $name, ?string $default = null): ?string
    {
        $value = $this->query[$name] ?? null;

        return $value === null ? $default : $value;
    }

    public function post(string $name, ?string $default = null): ?string
    {
        $value = $this->post[$name] ?? null;

        return $value === null ? $default : $value;
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    public function isSecure(): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));

        if ($https !== '' && $https !== 'off') {
            return true;
        }

        $proto = strtolower((string) $this->header('x-forwarded-proto'));

        if ($proto === 'https') {
            return true;
        }

        return (int) ($this->server['SERVER_PORT'] ?? 0) === 443;
    }

    /**
     * Endereço IP do cliente.
     *
     * O Caddy é a única fonte confiável: REMOTE_ADDR é o proxy, enquanto
     * X-Forwarded-For carrega o cliente original.
     */
    public function clientIp(): string
    {
        $forwarded = $this->header('x-forwarded-for');

        if ($forwarded !== null && $forwarded !== '') {
            $first = trim(explode(',', $forwarded)[0]);

            if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                return $first;
            }
        }

        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '');

        return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '0.0.0.0';
    }

    public function isLoopback(): bool
    {
        return in_array($this->clientIp(), ['127.0.0.1', '::1'], true);
    }

    private static function normalisePath(string $path): string
    {
        $decoded = rawurldecode($path);
        $trimmed = trim($decoded, '/');

        return $trimmed === '' ? '/' : '/' . $trimmed;
    }

    /**
     * @param array<string, mixed> $server
     *
     * @return array<string, string>
     */
    private static function extractHeaders(array $server): array
    {
        $headers = [];

        foreach ($server as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }

            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = (string) $value;
                continue;
            }

            if ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] = (string) $value;
            }
        }

        return $headers;
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    private static function parsePost(string $body, array $headers): array
    {
        if ($body === '') {
            /** @var array<array-key, mixed> $post */
            $post = $_POST;

            return self::stringMap($post);
        }

        $contentType = strtolower($headers['content-type'] ?? '');

        if (!str_contains($contentType, 'application/x-www-form-urlencoded')) {
            return [];
        }

        $parsed = [];
        parse_str($body, $parsed);

        /** @var array<array-key, mixed> $parsed */
        return self::stringMap($parsed);
    }

    /**
     * @return array<string, string>
     */
    private static function parseCookies(string $header): array
    {
        $cookies = [];

        foreach (explode(';', $header) as $pair) {
            $pair = trim($pair);

            if ($pair === '' || !str_contains($pair, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $pair, 2);
            $cookies[trim($name)] = urldecode(trim($value));
        }

        return $cookies;
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<string, string>
     */
    private static function stringMap(array $values): array
    {
        $map = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && is_scalar($value)) {
                $map[$key] = (string) $value;
            }
        }

        return $map;
    }
}

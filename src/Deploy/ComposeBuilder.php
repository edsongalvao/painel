<?php

declare(strict_types=1);

namespace Panel\Deploy;

use RuntimeException;

/**
 * Geração do `compose.yaml` de uma aplicação.
 *
 * O YAML é escrito por modelo, não por dump de array: a estrutura fica
 * garantida e, principalmente, **nenhum valor de variável entra no arquivo**.
 * As variáveis aparecem só pelo nome, em `environment:` — o Docker Compose
 * completa cada uma com o valor que encontrar no ambiente do próprio processo
 * de deploy. É isso que evita um `.env` em disco: o valor existe só no
 * ambiente do `docker compose`, e some com ele.
 *
 * Um `env_file:` também nunca é emitido, e o deploy passa `--env-file
 * /dev/null` ao Compose para que nem um `.env` deixado no diretório do projeto
 * seja lido.
 */
final class ComposeBuilder
{
    /** Padrão de imagem Docker aceita. */
    private const IMAGE_PATTERN = '#^[a-z0-9][a-z0-9._/-]*(:[a-zA-Z0-9._-]+)?$#';

    /** Padrão de nome de variável aceito no `environment:`. */
    private const VARIABLE_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /** Memória padrão do container. */
    public const DEFAULT_MEMORY = '512M';

    /**
     * Monta o compose.yaml.
     *
     * @param array{slug: string, preset: array<string, mixed>, domain?: ?string, publicPort?: ?int, variables: list<string>, memory?: string} $spec
     */
    public function build(array $spec): string
    {
        $slug = (string) $spec['slug'];
        $preset = $spec['preset'];
        $variables = $spec['variables'] ?? [];
        $domain = $spec['domain'] ?? null;
        $publicPort = $spec['publicPort'] ?? null;
        $memory = (string) ($spec['memory'] ?? self::DEFAULT_MEMORY);

        if (!self::isValidSlug($slug)) {
            throw new RuntimeException('Nome de aplicação inválido: ' . $slug);
        }

        $image = (string) $preset['image'];

        if (!self::isValidImage($image)) {
            throw new RuntimeException('Imagem Docker inválida: ' . $image);
        }

        $lines = [];
        $lines[] = '# Gerado pelo TinyPanel. Não edite à mão.';
        $lines[] = '#';
        $lines[] = '# As variáveis aparecem apenas pelo nome: o valor vem do ambiente do';
        $lines[] = '# processo de deploy e nunca é gravado neste arquivo.';
        $lines[] = '';
        $lines[] = 'name: ' . $slug;
        $lines[] = '';
        $lines[] = 'services:';
        $lines[] = '  app:';
        $lines[] = '    image: ' . $image;
        $lines[] = '    restart: unless-stopped';
        $lines[] = '    working_dir: /app';
        $lines[] = '    command: ' . self::inlineList((array) $preset['command']);
        // O código da aplicação vive no diretório dela, e esse diretório é
        // montado no container. O caminho relativo resolve para o diretório
        // onde está este compose.yaml — um arquivo por aplicação, sem
        // compartilhamento com o painel.
        $lines[] = '    volumes:';
        $lines[] = '      - .:/app';

        if ($variables !== []) {
            $lines[] = '    environment:';

            foreach ($variables as $variable) {
                if (!self::isValidVariable($variable)) {
                    throw new RuntimeException('Nome de variável inválido: ' . $variable);
                }

                // Só o nome: o valor vem do ambiente do processo de deploy.
                $lines[] = '      - ' . $variable;
            }
        }

        if ($publicPort !== null) {
            $lines[] = '    ports:';
            $lines[] = '      - "' . (int) $publicPort . ':' . (int) $preset['port'] . '"';
        } elseif ($preset['port'] !== null) {
            $lines[] = '    expose:';
            $lines[] = '      - "' . (int) $preset['port'] . '"';
        }

        $lines[] = '    networks:';
        $lines[] = '      - ' . Preset::NETWORK;
        $lines[] = '    deploy:';
        $lines[] = '      resources:';
        $lines[] = '        limits:';
        $lines[] = '          memory: ' . $memory;
        $lines[] = '';
        $lines[] = 'networks:';
        $lines[] = '  ' . Preset::NETWORK . ':';
        $lines[] = '    name: ' . Preset::NETWORK;
        $lines[] = '    external: true';

        if ($domain !== null && $domain !== '') {
            $lines[] = '';
            $lines[] = '# Domínio gerenciado pelo painel: ' . $domain;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Monta o Caddyfile do preset `php-frankenphp`.
     *
     * A aplicação do usuário tem a própria configuração e o próprio runtime: o
     * Caddy embutido do painel não é tocado.
     */
    public function buildCaddyfile(string $slug, int $port): string
    {
        $lines = [];
        $lines[] = '# Caddyfile da aplicação ' . $slug . ', gerado pelo TinyPanel.';
        $lines[] = '';
        $lines[] = ':' . $port . ' {';
        $lines[] = '    root * /app/public';
        $lines[] = '    php_server';
        $lines[] = '}';

        return implode("\n", $lines) . "\n";
    }

    public static function isValidSlug(string $slug): bool
    {
        return preg_match('/^[a-z0-9]([a-z0-9-]{1,62}[a-z0-9])?$/', $slug) === 1;
    }

    /**
     * A porta que o container publica no host, lida do compose.yaml.
     *
     * O arquivo é escrito pelo próprio painel, então o formato é conhecido:
     * a linha de `ports:` traz "host:container" (ou "ip:host:container").
     * O proxy usa essa porta para montar o upstream do site.
     */
    public static function publishedPort(string $yaml): ?int
    {
        $inPorts = false;

        foreach (preg_split('/\R/', $yaml) ?: [] as $line) {
            $trimmed = trim($line);

            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            if (preg_match('/^ports:\s*$/', $trimmed) === 1) {
                $inPorts = true;

                continue;
            }

            if (!$inPorts) {
                continue;
            }

            // A lista de portas termina quando a indentação volta ao nível do
            // serviço.
            if (preg_match('/^\s{0,4}\S/', $line) === 1 && !str_starts_with($trimmed, '-')) {
                break;
            }

            if (!str_starts_with($trimmed, '-')) {
                continue;
            }

            $value = trim(substr($trimmed, 1));
            $value = trim($value, "\"'");
            $parts = explode(':', $value);
            $host = count($parts) === 3 ? $parts[1] : ($parts[0] ?? '');

            if ($host !== '' && preg_match('/^[0-9]{1,5}$/', $host) === 1) {
                $port = (int) $host;

                if ($port > 0 && $port <= 65535) {
                    return $port;
                }
            }
        }

        return null;
    }

    public static function isValidImage(string $image): bool
    {
        return preg_match(self::IMAGE_PATTERN, $image) === 1;
    }

    public static function isValidVariable(string $variable): bool
    {
        return preg_match(self::VARIABLE_PATTERN, $variable) === 1;
    }

    /**
     * Converte um nome em slug de aplicação.
     */
    public static function slugify(string $name): string
    {
        $slug = strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9-]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        $slug = preg_replace('/-+/', '-', $slug) ?? '';

        return substr($slug, 0, 63);
    }

    /**
     * @param list<string> $items
     */
    private static function inlineList(array $items): string
    {
        $quoted = [];

        foreach ($items as $item) {
            $quoted[] = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $item) . '"';
        }

        return '[' . implode(', ', $quoted) . ']';
    }
}

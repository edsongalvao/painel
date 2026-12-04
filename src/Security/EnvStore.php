<?php

declare(strict_types=1);

namespace Panel\Security;

use RuntimeException;

/**
 * Armazenamento cifrado das variáveis de ambiente.
 *
 * As variáveis ficam em um único arquivo JSON fora do webroot, e cada valor é
 * gravado já cifrado pelo {@see EnvCipher}. O arquivo em disco não contém
 * nenhum texto claro: só payloads `v1:…`, que só voltam a ser legíveis com a
 * chave. O nome da variável entra como dado adicional autenticado da cifra,
 * então um valor não pode ser reaproveitado em outra variável.
 *
 * A leitura para exibição passa por {@see masked()}; o texto claro só é
 * devolvido quando alguém pede explicitamente, e nada é registrado em log.
 */
final class EnvStore
{
    /** Versão do formato do arquivo. */
    public const FILE_VERSION = 1;

    /** Limite de variáveis por painel. */
    public const MAX_VARIABLES = 200;

    /** Permissão do arquivo: somente o dono lê e escreve. */
    public const FILE_MODE = 0600;

    /** Nome válido de variável de ambiente. */
    private const NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /** @var array<string, string>|null */
    private ?array $cache = null;

    public function __construct(
        private readonly EnvCipher $cipher,
        private readonly string $path,
    ) {
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * O nome é válido para ser uma variável de ambiente?
     */
    public static function isValidName(string $name): bool
    {
        return $name !== '' && preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /**
     * Nomes das variáveis, em ordem alfabética.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = array_keys($this->read());
        sort($names, SORT_STRING);

        return $names;
    }

    public function count(): int
    {
        return count($this->read());
    }

    /**
     * Limite de variáveis do painel.
     */
    public function limit(): int
    {
        return self::MAX_VARIABLES;
    }

    /**
     * Quantas variáveis ainda podem ser gravadas.
     */
    public function remaining(): int
    {
        return max(0, self::MAX_VARIABLES - $this->count());
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->read());
    }

    /**
     * Texto claro de uma variável.
     */
    public function get(string $name): ?string
    {
        $payload = $this->read()[$name] ?? null;

        if ($payload === null) {
            return null;
        }

        return $this->cipher->decrypt($payload, $name);
    }

    /**
     * Todas as variáveis, com o texto claro.
     *
     * @return array<string, string>
     */
    public function all(): array
    {
        $values = [];

        foreach ($this->read() as $name => $payload) {
            $values[$name] = $this->cipher->decrypt($payload, $name);
        }

        return $values;
    }

    /**
     * Todas as variáveis, com o valor mascarado.
     *
     * @return array<string, string>
     */
    public function masked(): array
    {
        $values = [];

        foreach ($this->read() as $name => $_payload) {
            $values[$name] = EnvCipher::mask($name);
        }

        return $values;
    }

    /**
     * Grava (ou substitui) o valor de uma variável.
     */
    public function set(string $name, string $value): void
    {
        if (!self::isValidName($name)) {
            throw new RuntimeException('Nome de variável inválido: ' . $name);
        }

        $variables = $this->read();

        if (!array_key_exists($name, $variables) && count($variables) >= self::MAX_VARIABLES) {
            throw new RuntimeException(
                'Limite de ' . self::MAX_VARIABLES . ' variáveis atingido. Remova alguma antes de adicionar outra.'
            );
        }

        $variables[$name] = $this->cipher->encrypt($value, $name);

        $this->write($variables);
    }

    /**
     * Remove uma variável.
     */
    public function remove(string $name): void
    {
        $variables = $this->read();

        if (!array_key_exists($name, $variables)) {
            return;
        }

        unset($variables[$name]);

        $this->write($variables);
    }

    /**
     * Remove todas as variáveis.
     */
    public function clear(): void
    {
        $this->write([]);
    }

    /**
     * Lê um bloco `.env` e devolve as variáveis válidas.
     *
     * Aceita `CHAVE=valor`, `export CHAVE=valor`, aspas simples ou duplas e
     * comentários de linha inteira. Comentário inline só é descartado em valor
     * sem aspas e quando precedido de espaço — é a mesma regra do Compose, e
     * evita cortar um valor que por acaso contenha " #".
     *
     * @return array<string, string>
     */
    public static function parseEnv(string $content): array
    {
        $variables = [];

        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }

            if (!str_contains($line, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $line, 2);
            $name = trim($name);
            $value = trim($value);

            if (!self::isValidName($name)) {
                continue;
            }

            $quoted = strlen($value) >= 2
                && ($value[0] === '"' || $value[0] === "'")
                && $value[strlen($value) - 1] === $value[0];

            if ($quoted) {
                $value = substr($value, 1, -1);
            } else {
                $comment = strpos($value, ' #');

                if ($comment !== false) {
                    $value = rtrim(substr($value, 0, $comment));
                }
            }

            $variables[$name] = $value;
        }

        return $variables;
    }

    /**
     * Serializa as variáveis no formato `.env`.
     *
     * @param array<string, string> $variables
     */
    public static function formatEnv(array $variables): string
    {
        $lines = [];

        foreach ($variables as $name => $value) {
            $lines[] = $name . '=' . self::quoteEnvValue($value);
        }

        return implode("\n", $lines) . "\n";
    }

    private static function quoteEnvValue(string $value): string
    {
        if ($value === '') {
            return '""';
        }

        if (preg_match('/^[A-Za-z0-9_.\/:@+-]+$/', $value) === 1) {
            return $value;
        }

        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    /**
     * @return array<string, string>
     */
    private function read(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        if (!is_file($this->path)) {
            return $this->cache = [];
        }

        $contents = @file_get_contents($this->path);

        if ($contents === false || trim($contents) === '') {
            return $this->cache = [];
        }

        $decoded = json_decode($contents, true);

        if (!is_array($decoded) || !isset($decoded['variables']) || !is_array($decoded['variables'])) {
            throw new RuntimeException('Arquivo de variáveis corrompido: ' . $this->path);
        }

        $variables = [];

        foreach ($decoded['variables'] as $name => $payload) {
            if (is_string($name) && is_string($payload)) {
                $variables[$name] = $payload;
            }
        }

        return $this->cache = $variables;
    }

    /**
     * @param array<string, string> $variables
     */
    private function write(array $variables): void
    {
        $dir = dirname($this->path);

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Não foi possível criar o diretório de variáveis: ' . $dir);
        }

        @chmod($dir, 0700);

        $payload = json_encode(
            [
                'version' => self::FILE_VERSION,
                'variables' => (object) $variables,
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        );

        if ($payload === false) {
            throw new RuntimeException('Não foi possível serializar as variáveis.');
        }

        $temporary = $this->path . '.' . bin2hex(random_bytes(6)) . '.tmp';

        try {
            if (@file_put_contents($temporary, $payload, LOCK_EX) === false) {
                throw new RuntimeException('Não foi possível gravar as variáveis: ' . $this->path);
            }

            @chmod($temporary, self::FILE_MODE);

            // A troca é atômica: o arquivo final nunca fica pela metade.
            if (!@rename($temporary, $this->path)) {
                throw new RuntimeException('Não foi possível gravar as variáveis: ' . $this->path);
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        @chmod($this->path, self::FILE_MODE);

        $this->cache = $variables;
    }
}

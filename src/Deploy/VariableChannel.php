<?php

declare(strict_types=1);

namespace Panel\Deploy;

use RuntimeException;

/**
 * Canal de transporte das variáveis entre o painel e o wrapper.
 *
 * As variáveis **não** vão por argumento de processo: um argumento aparece em
 * `ps`, no `/proc/<pid>/cmdline` e no histórico do shell. Elas trafegam pela
 * entrada padrão do wrapper, uma por linha, no formato:
 *
 *     NOME<TAB>valor-em-base64
 *
 * O base64 existe porque o valor cru pode conter qualquer byte: quebra de
 * linha, tabulação, byte nulo. O wrapper decodifica e injeta cada valor no
 * ambiente do processo do Docker Compose.
 *
 * Nada disso é gravado: o valor nasce no EnvStore cifrado, decifra em
 * memória, passa pelo pipe e desaparece com o processo de deploy.
 */
final class VariableChannel
{
    /** Nome válido de variável de ambiente. */
    public const NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /**
     * Codifica as variáveis no formato do canal.
     *
     * Cada registro termina com quebra de linha: é o que torna a leitura
     * por linha no wrapper completa, inclusive a última variável.
     *
     * @param array<string, string> $variables
     */
    public static function encode(array $variables): string
    {
        $lines = [];

        foreach ($variables as $name => $value) {
            if (!self::isValidName((string) $name)) {
                throw new RuntimeException('Nome de variável inválido: ' . $name);
            }

            if (str_contains($value, "\0")) {
                throw new RuntimeException(
                    'A variável ' . $name . ' contém um byte nulo, que uma variável de ambiente não aceita.'
                );
            }

            $lines[] = $name . "\t" . base64_encode($value);
        }

        if ($lines === []) {
            return '';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Decodifica o payload do canal.
     *
     * Existe para os testes e para a leitura de receipts: o wrapper decodifica
     * em bash, e este método garante que as duas pontas falam o mesmo idioma.
     *
     * @return array<string, string>
     */
    public static function decode(string $payload): array
    {
        $variables = [];

        foreach (preg_split('/\r\n|\r|\n/', $payload) ?: [] as $line) {
            if ($line === '') {
                continue;
            }

            if (!str_contains($line, "\t")) {
                throw new RuntimeException('Linha malformada no canal de variáveis.');
            }

            [$name, $encoded] = explode("\t", $line, 2);
            $decoded = base64_decode($encoded, true);

            if ($decoded === false) {
                throw new RuntimeException('Valor inválido no canal de variáveis: ' . $name);
            }

            $variables[$name] = $decoded;
        }

        return $variables;
    }

    /**
     * O nome é válido para ser uma variável de ambiente?
     */
    public static function isValidName(string $name): bool
    {
        return $name !== '' && preg_match(self::NAME_PATTERN, $name) === 1;
    }
}

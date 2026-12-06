<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * Os arquivos de estado das renovações.
 *
 * O wrapper escreve o arquivo; o painel lê. O formato é uma chave por linha —
 * o mesmo do `proxy-status` — porque ele é escrito por shell e lido por PHP,
 * e não por um serializador que os dois precisariam compartilhar.
 *
 * O arquivo fica no armazenamento do proxy, e não no banco: quem escreve é
 * um processo privilegiado em outro host de execução, e o painel só precisa
 * ler o resultado.
 */
final class RenewalStore
{
    public function __construct(private readonly string $storageRoot)
    {
    }

    /**
     * O caminho do arquivo de estado de um domínio.
     */
    public function path(string $domain): string
    {
        return $this->storageRoot . '/state/renew-' . $domain . '.state';
    }

    /**
     * O estado da renovação de um domínio, quando existe.
     */
    public function state(string $domain): ?RenewalState
    {
        $path = $this->path($domain);

        if (!is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if ($contents === false || $contents === '') {
            return null;
        }

        $values = [];

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $separator = strpos($line, '=');

            if ($separator === false) {
                continue;
            }

            $key = trim(substr($line, 0, $separator));
            $value = trim(substr($line, $separator + 1));

            if ($key !== '') {
                $values[$key] = $value;
            }
        }

        return RenewalState::fromArray($domain, $values);
    }
}

<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * O arquivo Caddy do proxy gerenciado.
 *
 * O painel escreve **apenas** este arquivo, e o proxy gerenciado roda em uma
 * instância própria — separada do runtime do painel. Um Caddy ou Nginx já
 * instalado no host nunca é lido, reescrito ou reiniciado por aqui: no máximo
 * é detectado, para que o painel avise que a porta 80 está ocupada.
 *
 * O arquivo é montado por modelo, nunca por concatenação de texto do
 * navegador: o domínio e o upstream chegam já validados, e cada site vira um
 * bloco com a forma abaixo.
 *
 *     app.exemplo.com {
 *         reverse_proxy 127.0.0.1:3000
 *     }
 *
 * O conteúdo entre os marcadores é reescrito a cada publicação; o que está
 * fora deles é preservado, para que uma adjustment manual do administrador
 * nas opções globais não seja perdida.
 */
final class ManagedCaddyfile
{
    /** Início da região administrada pelo painel. */
    public const MARKER_BEGIN = '# >>> tinypanel:sites >>>';

    /** Fim da região administrada pelo painel. */
    public const MARKER_END = '# <<< tinypanel:sites <<<';

    public function __construct(
        private readonly string $path,
        private readonly string $storageRoot,
        private readonly string $adminAddress = '127.0.0.1:2020',
        private readonly ?string $acmeEmail = null,
    ) {
    }

    /**
     * O caminho do arquivo gerenciado.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * O conteúdo atual do arquivo ('' quando ele ainda não existe).
     */
    public function read(): string
    {
        if (!is_file($this->path)) {
            return '';
        }

        $contents = @file_get_contents($this->path);

        return $contents === false ? '' : $contents;
    }

    /**
     * O arquivo completo, pronto para ser gravado.
     *
     * @param list<ProxySite> $sites
     */
    public function render(array $sites): string
    {
        return $this->header() . $this->renderSites($sites);
    }

    /**
     * Grava o arquivo com os sites informados.
     *
     * A gravação é atômica: um arquivo temporário é escrito no mesmo
     * diretório e movido por rename. O Caddy nunca lê um arquivo pela
     * metade.
     *
     * @param list<ProxySite> $sites
     */
    public function write(array $sites): string
    {
        $current = $this->read();
        $contents = $current === ''
            ? $this->render($sites)
            : self::replaceRegion($current, $this->renderSites($sites));

        return $this->writeContents($contents);
    }

    /**
     * Grava um conteúdo pronto no arquivo.
     *
     * É o caminho de restauração: quando o proxy recusa a configuração nova,
     * o conteúdo anterior volta exatamente como estava.
     */
    public function writeContents(string $contents): string
    {
        $directory = dirname($this->path);

        if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new ProxyException('Não foi possível criar o diretório do proxy: ' . $directory);
        }

        $temporary = $this->path . '.' . bin2hex(random_bytes(6)) . '.tmp';

        try {
            if (@file_put_contents($temporary, $contents, LOCK_EX) === false) {
                throw new ProxyException('Não foi possível gravar a configuração do proxy.');
            }

            @chmod($temporary, 0640);

            if (!@rename($temporary, $this->path)) {
                throw new ProxyException('Não foi possível gravar a configuração do proxy.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        @chmod($this->path, 0640);

        return $this->path;
    }

    /**
     * Restaura o conteúdo anterior do arquivo.
     *
     * Usado quando o proxy não recarrega: o arquivo volta ao estado que
     * estava em vigor, e o painel informa o erro.
     */
    public function restore(string $contents): void
    {
        $directory = dirname($this->path);

        if (!is_dir($directory)) {
            return;
        }

        $temporary = $this->path . '.' . bin2hex(random_bytes(6)) . '.tmp';

        try {
            if (@file_put_contents($temporary, $contents, LOCK_EX) === false) {
                return;
            }

            @chmod($temporary, 0640);

            if (!@rename($temporary, $this->path)) {
                return;
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        @chmod($this->path, 0640);
    }

    /**
     * Os certificados de um domínio no armazenamento do proxy.
     *
     * O Caddy organiza o armazenamento por autoridade emissora:
     * `certificates/<autoridade>/<dominio>/<dominio>.crt`. A autoridade é a CA
     * interna (`local`) ou a do ACME (`acme-v02.api.letsencrypt.org`), então o
     * caminho completo só é conhecido depois da emissão.
     *
     * @return list<string>
     */
    public function certificateFiles(string $domain): array
    {
        $pattern = $this->storageRoot . '/certificates/*/' . $domain . '/' . $domain . '.crt';

        $files = glob($pattern);

        if ($files === false) {
            return [];
        }

        sort($files);

        return array_values($files);
    }

    /**
     * Substitui a região administrada, preservando o resto do arquivo.
     */
    public static function replaceRegion(string $current, string $region): string
    {
        $begin = strpos($current, self::MARKER_BEGIN);

        if ($begin === false) {
            return rtrim($current, "\n") . "\n\n" . $region;
        }

        $end = strpos($current, self::MARKER_END, $begin);

        if ($end === false) {
            return rtrim($current, "\n") . "\n\n" . $region;
        }

        $end += strlen(self::MARKER_END);

        return substr($current, 0, $begin) . rtrim($region, "\n") . substr($current, $end);
    }

    /**
     * Os sites já publicados, lidos do arquivo.
     *
     * A leitura é por blocos: cada endereço de site começa na primeira
     * coluna e o bloco vai até a chave de fechamento.
     *
     * @return list<array{domain: string, upstream: string, ssl: string}>
     */
    public function readSites(): array
    {
        $contents = $this->read();

        if ($contents === '') {
            return [];
        }

        $begin = strpos($contents, self::MARKER_BEGIN);
        $end = strpos($contents, self::MARKER_END);

        $region = $contents;

        if ($begin !== false) {
            $region = substr($contents, $begin);
        }

        if ($end !== false && $begin !== false) {
            $offset = strpos($region, self::MARKER_END);

            if ($offset !== false) {
                $region = substr($region, 0, $offset);
            }
        }

        $sites = [];
        $address = null;
        $upstream = null;
        $ssl = ProxySite::SSL_AUTO;
        $depth = 0;

        foreach (preg_split('/\R/', $region) ?: [] as $line) {
            $trimmed = trim($line);

            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            if ($depth === 0) {
                if (!str_ends_with($trimmed, '{')) {
                    continue;
                }

                $address = trim(substr($trimmed, 0, -1));
                $upstream = null;
                $ssl = ProxySite::SSL_AUTO;
                $depth = 1;

                continue;
            }

            if ($trimmed === '}') {
                $depth = 0;

                if ($address !== null) {
                    $sites[] = [
                        'domain' => $address,
                        'upstream' => (string) $upstream,
                        'ssl' => $ssl,
                    ];
                }

                $address = null;

                continue;
            }

            if (str_starts_with($trimmed, 'reverse_proxy ')) {
                $upstream = trim(substr($trimmed, strlen('reverse_proxy ')));
            }

            if ($trimmed === 'tls internal') {
                $ssl = ProxySite::SSL_INTERNAL;
            }
        }

        return $sites;
    }

    /**
     * O cabeçalho e as opções globais do arquivo.
     */
    private function header(): string
    {
        $lines = [];
        $lines[] = '# Caddyfile do proxy gerenciado pelo TinyPanel.';
        $lines[] = '#';
        $lines[] = '# Este arquivo pertence ao painel e é o único que ele escreve. O proxy';
        $lines[] = '# roda em uma instância própria, separada do runtime do painel: um Caddy';
        $lines[] = '# ou Nginx já instalado no host nunca é lido nem reconfigurado por aqui.';
        $lines[] = '#';
        $lines[] = '# A região entre os marcadores é reescrita a cada publicação. O que está';
        $lines[] = '# fora dela é preservado.';
        $lines[] = '';
        $lines[] = '{';
        $lines[] = "\tadmin " . $this->adminAddress;
        $lines[] = "\tskip_install_trust";

        if ($this->acmeEmail !== null && $this->acmeEmail !== '') {
            $lines[] = "\temail " . $this->acmeEmail;
        }

        $lines[] = "\tstorage file_system {";
        $lines[] = "\t\troot " . $this->storageRoot;
        $lines[] = "\t}";
        $lines[] = '';
        $lines[] = "\tservers {";
        $lines[] = "\t\ttrusted_proxies static private_ranges";
        $lines[] = "\t\tenable_full_duplex";
        $lines[] = "\t}";
        $lines[] = '}';
        $lines[] = '';

        return implode("\n", $lines) . "\n";
    }

    /**
     * A região dos sites.
     *
     * @param list<ProxySite> $sites
     */
    private function renderSites(array $sites): string
    {
        $lines = [];
        $lines[] = self::MARKER_BEGIN;

        foreach ($sites as $site) {
            $lines[] = '';
            $lines[] = self::renderSite($site);
        }

        $lines[] = '';
        $lines[] = self::MARKER_END;
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * Um bloco de site.
     */
    private static function renderSite(ProxySite $site): string
    {
        $address = $site->sslMode === ProxySite::SSL_NONE
            ? 'http://' . $site->domain
            : $site->domain;

        $lines = [];
        $lines[] = $address . ' {';

        if ($site->sslMode === ProxySite::SSL_INTERNAL) {
            $lines[] = "\ttls internal";
        }

        $lines[] = "\treverse_proxy " . $site->upstream;
        $lines[] = '}';

        return implode("\n", $lines);
    }
}

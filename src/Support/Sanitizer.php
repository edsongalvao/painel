<?php

declare(strict_types=1);

namespace Panel\Support;

/**
 * Higienização do texto que sai do painel.
 *
 * O painel fala com três públicos: o navegador do administrador, o log do
 * servidor e o terminal de quem opera a VPS. Cada um tem uma regra
 * diferente, e é aqui que a regra mora.
 *
 * - **Tela e API** — {@see display()}: nunca há caminho interno, segredo,
 *   caractere de escape ou texto demais. O que o administrador lê precisa
 *   fazer sentido sem conhecer a máquina.
 * - **Log do servidor** — {@see log()}: o detalhe fica aqui, porque é o canal
 *   de quem administra o host. O que não pode é ser um texto que injete
 *   linha no log ou traga um segredo.
 *
 * O caminho interno é redigido pela raiz de sistema a que pertence
 * (`/opt/…`, `/etc/…`, `C:\…`): o resultado é o mesmo em qualquer
 * instalação, e o que fica no lugar do caminho diz apenas que houve um
 * caminho. Uma rota do painel (`/api/variables/save`) não é redigida: ela
 * não denuncia a máquina.
 */
final class Sanitizer
{
    /** Texto que substitui um caminho interno. */
    public const PATH_PLACEHOLDER = '[caminho interno]';

    /** Texto que substitui um valor secreto. */
    public const SECRET_PLACEHOLDER = '[oculto]';

    /** Comprimento máximo de um texto exibido. */
    public const MAX_LENGTH = 500;

    /**
     * Raízes de sistema que denunciam a instalação do host.
     *
     * Um caminho que começa por uma delas é sempre interno. Um caminho que
     * começa por outra coisa não é redigido: `/api/variables/save` é rota do
     * painel, não caminho de arquivo.
     */
    private const SYSTEM_ROOTS = 'bin|boot|dev|etc|home|lib|lib64|media|mnt|opt|proc|root|run|sbin|srv|sys|tmp|usr|var';

    /** Pontuação que pode fechar um caminho sem fazer parte dele. */
    private const TRAILING = '.,;:!?)]}\'"';

    /**
     * Os caminhos que o próprio painel conhece, do mais longo para o mais
     * curto.
     *
     * O redigimento por raiz de sistema cobre o lugar comum de uma
     * instalação; estes cobrem o lugar incomum. Um painel instalado em
     * `/www/tinypanel` não tem raiz de sistema conhecida, e o caminho dele
     * ainda assim não pode aparecer na tela.
     *
     * @var list<string>
     */
    private static array $internalPaths = [];

    /**
     * Registra um caminho interno do painel.
     *
     * O caminho é redigido junto com o que estiver embaixo dele.
     */
    public static function registerPath(string $path): void
    {
        $path = self::normalize($path);

        if ($path === '' || in_array($path, self::$internalPaths, true)) {
            return;
        }

        self::$internalPaths[] = $path;

        // O caminho mais específico vence: `/dados/apps` é mais informativo
        // que `/dados`, e é o que descreve melhor o que foi redigido.
        usort(self::$internalPaths, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
    }

    /**
     * Esquece os caminhos registrados.
     *
     * Existe para os testes: cada caso começa com um estado limpo.
     */
    public static function resetPaths(): void
    {
        self::$internalPaths = [];
    }

    /**
     * O texto para exibir: sem caminho interno, sem controle de escape e
     * sem tamanho demais.
     */
    public static function display(string $text): string
    {
        return self::truncate(self::scrub($text));
    }

    /**
     * A saída de um comando, higienizada.
     *
     * O segredo e o caminho interno saem; o tamanho não é cortado, porque a
     * saída inteira é o que o administrador precisa ler quando o comando
     * falha.
     *
     * @param list<string> $secrets
     */
    public static function scrub(string $text, array $secrets = []): string
    {
        $text = self::maskSecrets($text, $secrets);
        $text = self::stripControlCharacters($text);

        return self::redactPaths($text);
    }

    /**
     * O texto para o log do servidor.
     *
     * O detalhe da falha fica no log — é de onde o administrador vai
     * entender o que aconteceu. O que sai daqui é só um texto: sem
     * sequência de escape, sem controle de byte e com a quebra de linha
     * normalizada, para que a linha do log não possa ser forjada.
     */
    public static function log(string $text): string
    {
        return self::stripControlCharacters($text);
    }

    /**
     * Troca um valor secreto pelo texto de máscara.
     *
     * O valor também é procurado na forma base64, porque é assim que ele
     * viaja entre o painel e o wrapper.
     *
     * @param list<string> $secrets
     */
    public static function maskSecrets(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            if (!is_string($secret) || $secret === '') {
                continue;
            }

            $text = str_replace($secret, self::SECRET_PLACEHOLDER, $text);
            $text = str_replace(base64_encode($secret), self::SECRET_PLACEHOLDER, $text);
        }

        return $text;
    }

    /**
     * O texto ainda contém um caminho interno?
     *
     * Existe para o verificador e para os testes: é o critério objetivo de
     * "a mensagem não expõe caminho interno".
     */
    public static function containsPath(string $text): bool
    {
        return self::display($text) !== self::stripControlCharacters($text);
    }

    /**
     * Remove sequências de escape e controles de byte.
     *
     * O filtro é byte a byte: uma sequência UTF-8 válida nunca tem byte
     * abaixo de 0x80, então nenhum caractere multibyte é cortado.
     */
    private static function stripControlCharacters(string $text): string
    {
        $text = preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $text) ?? $text;
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? $text;

        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * Troca os caminhos absolutos pelo texto de máscara.
     */
    private static function redactPaths(string $text): string
    {
        // Os caminhos que o painel conhece: eles são redigidos inteiros,
        // com o que estiver embaixo deles.
        $text = self::redactKnownPaths($text);

        // Caminho absoluto de Windows: C:\dir\arquivo. A segunda barra é
        // negada para que o esquema de uma URL (`https://…`) não vire
        // caminho.
        $text = self::redact($text, '/[A-Za-z]:[\\\\\/](?!\/)[^\s"\'<>|]*/');

        // Caminho absoluto POSIX sob uma raiz de sistema conhecida.
        $text = self::redact(
            $text,
            '/(?<![A-Za-z0-9_\-.~])\/(?:' . self::SYSTEM_ROOTS . ')(?:\/[^\s"\'<>|]*)?/'
        );

        return $text;
    }

    /**
     * Redige os caminhos registrados pelo painel.
     */
    private static function redactKnownPaths(string $text): string
    {
        foreach (self::$internalPaths as $path) {
            $text = self::redact($text, '/' . preg_quote($path, '/') . '(?:\/[^\s"\'<>|]*)?/');
        }

        return $text;
    }

    /**
     * Normaliza um caminho para a comparação: sem barra final e com a
     * mesma barra nos dois sistemas.
     */
    private static function normalize(string $path): string
    {
        return rtrim(str_replace('\\', '/', trim($path)), '/');
    }

    /**
     * Aplica a máscara do padrão, preservando a pontuação que fecha o
     * caminho.
     *
     * @param non-empty-string $pattern
     */
    private static function redact(string $text, string $pattern): string
    {
        $result = preg_replace_callback($pattern, static function (array $matches): string {
            $path = $matches[0];
            $trailing = '';

            while ($path !== '' && str_contains(self::TRAILING, $path[strlen($path) - 1])) {
                $trailing = $path[strlen($path) - 1] . $trailing;
                $path = substr($path, 0, -1);
            }

            return self::PATH_PLACEHOLDER . $trailing;
        }, $text);

        return $result ?? $text;
    }

    /**
     * Corta o texto no limite de tamanho.
     */
    private static function truncate(string $text): string
    {
        if (mb_strlen($text) <= self::MAX_LENGTH) {
            return $text;
        }

        return mb_substr($text, 0, self::MAX_LENGTH) . '…';
    }
}

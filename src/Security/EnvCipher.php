<?php

declare(strict_types=1);

namespace Panel\Security;

use RuntimeException;

/**
 * Cifra simétrica das variáveis de ambiente (AES-256-GCM).
 *
 * As variáveis de ambiente das aplicações hospedadas guardam credenciais de
 * banco, tokens de API e senhas. Elas ficam cifradas em repouso: o valor
 * guardado é o resultado de um AES-256-GCM com IV aleatório por operação, e o
 * texto claro nunca é gravado em disco, registrado ou devolvido por engano.
 *
 * A chave vive fora do webroot, com permissão `0600`, e nunca é guardada junto
 * do que ela protege. O GCM autentica a cifra: a tag é verificada na
 * decifragem, de modo que um dado adulterado ou uma chave errada falham em vez
 * de devolver lixo — e o contexto (o nome da variável) entra como dado
 * adicional autenticado, impedindo que um valor cifrado seja trocado de
 * variável por outro.
 *
 * O payload é auto-descritivo e versionado:
 *
 *     v1:<base64 do IV>:<base64 da tag>:<base64 do texto cifrado>
 */
final class EnvCipher
{
    public const ALGORITHM = 'aes-256-gcm';

    /** AES-256: 32 bytes de chave. */
    public const KEY_BYTES = 32;

    /** Tamanho do IV do GCM. */
    public const IV_BYTES = 12;

    /** Tamanho da tag de autenticação do GCM. */
    public const TAG_BYTES = 16;

    /** Versão do formato do payload. */
    public const VERSION = 'v1';

    /** Permissão do arquivo de chave: somente o dono lê e escreve. */
    public const KEY_FILE_MODE = 0600;

    /** Máscara exibida no lugar do valor. */
    public const MASK = '••••••••';

    private const SEPARATOR = ':';

    private string $key;

    public function __construct(string $key)
    {
        if (strlen($key) !== self::KEY_BYTES) {
            throw new RuntimeException(
                'A chave do EnvCipher precisa ter ' . self::KEY_BYTES . ' bytes (AES-256).'
            );
        }

        $this->key = $key;
    }

    /**
     * Gera uma chave nova a partir de um CSPRNG.
     */
    public static function generateKey(): string
    {
        return random_bytes(self::KEY_BYTES);
    }

    /**
     * Devolve a cifra com a chave do arquivo, criando a chave se ainda não
     * existir.
     *
     * A chave precisa estar fora do webroot: servida pelo servidor, ela viraria
     * um arquivo público e a cifra não protegeria nada.
     */
    public static function ensureKeyFile(string $path, ?string $publicDir = null): self
    {
        if ($publicDir !== null && self::isInsideWebroot($path, $publicDir)) {
            throw new RuntimeException('A chave do EnvCipher precisa ficar fora do webroot: ' . $path);
        }

        if (!is_file($path)) {
            self::writeKeyFile($path);
        }

        return new self(self::loadKeyFile($path));
    }

    /**
     * Cria o arquivo de chave com permissão `0600`.
     *
     * O arquivo é criado vazio, recebe a permissão restritiva e só então recebe
     * a chave: o segredo nunca existe em disco como arquivo legível por
     * terceiros, nem por um instante.
     */
    public static function writeKeyFile(string $path): void
    {
        $dir = dirname($path);

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Não foi possível criar o diretório da chave: ' . $dir);
        }

        $previousUmask = umask(0077);

        try {
            $handle = @fopen($path, 'xb');
        } finally {
            umask($previousUmask);
        }

        if ($handle === false) {
            throw new RuntimeException('Não foi possível criar o arquivo de chave: ' . $path);
        }

        try {
            @chmod($path, self::KEY_FILE_MODE);

            if (@fwrite($handle, self::generateKey()) === false) {
                throw new RuntimeException('Não foi possível gravar a chave.');
            }
        } finally {
            fclose($handle);
        }

        @chmod($path, self::KEY_FILE_MODE);
    }

    /**
     * Lê a chave do arquivo, recusando um arquivo legível por outros.
     */
    public static function loadKeyFile(string $path): string
    {
        if (!is_file($path)) {
            throw new RuntimeException('Arquivo de chave não encontrado: ' . $path);
        }

        self::assertKeyFilePermissions($path);

        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException('Não foi possível ler o arquivo de chave: ' . $path);
        }

        $key = $contents;

        // A chave é usada byte a byte: um trim() cortaria uma chave que
        // comece ou termine com um byte de espaço — o que acontece em cerca
        // de 7% das chaves sorteadas. Só a quebra de linha de um arquivo
        // escrito com `echo` é tolerada.
        if (strlen($key) === self::KEY_BYTES + 1 && str_ends_with($key, "\n")) {
            $key = substr($key, 0, self::KEY_BYTES);
        } elseif (strlen($key) === self::KEY_BYTES + 2 && str_ends_with($key, "\r\n")) {
            $key = substr($key, 0, self::KEY_BYTES);
        }

        if (strlen($key) !== self::KEY_BYTES) {
            throw new RuntimeException(
                'O arquivo de chave não tem ' . self::KEY_BYTES . ' bytes válidos: ' . $path
            );
        }

        return $key;
    }

    /**
     * A chave só pode ser lida pelo dono.
     */
    public static function assertKeyFilePermissions(string $path): void
    {
        if (!self::supportsPosixModes()) {
            // O modo POSIX não existe no Windows, onde a proteção real fica
            // no ACL do arquivo. O painel tem como alvo apenas Linux.
            return;
        }

        $permissions = @fileperms($path);

        if ($permissions === false) {
            throw new RuntimeException('Não foi possível ler as permissões da chave: ' . $path);
        }

        $mode = $permissions & 0777;

        if (($mode & 0077) !== 0) {
            throw new RuntimeException(sprintf(
                'A chave em %s está com permissão %04o. Use 0600 (chmod 600 %s).',
                $path,
                $mode,
                $path
            ));
        }
    }

    /**
     * A plataforma tem modo POSIX de arquivo?
     */
    public static function supportsPosixModes(): bool
    {
        return PHP_OS_FAMILY !== 'Windows';
    }

    /**
     * O caminho está dentro do webroot?
     */
    public static function isInsideWebroot(string $path, string $publicDir): bool
    {
        $target = self::canonicalPath($path);
        $root = self::canonicalPath($publicDir);

        if ($root === '') {
            return false;
        }

        return $target === $root || str_starts_with($target, $root . '/');
    }

    /**
     * Cifra um valor.
     *
     * O IV é sorteado a cada operação: dois valores iguais produzem cifras
     * diferentes, e o texto cifrado não revela repetição.
     *
     * @param string $context Dado adicional autenticado (o nome da variável)
     */
    public function encrypt(string $plaintext, string $context = ''): string
    {
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::ALGORITHM,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $context,
            self::TAG_BYTES
        );

        if ($ciphertext === false) {
            throw new RuntimeException('Falha ao cifrar o valor.');
        }

        return self::VERSION
            . self::SEPARATOR . base64_encode($iv)
            . self::SEPARATOR . base64_encode($tag)
            . self::SEPARATOR . base64_encode($ciphertext);
    }

    /**
     * Decifra um valor.
     *
     * A tag do GCM é verificada: chave errada, dado adulterado ou contexto
     * diferente fazem a operação falhar, sem devolver texto parcial.
     */
    public function decrypt(string $payload, string $context = ''): string
    {
        $parts = explode(self::SEPARATOR, $payload);

        if (count($parts) !== 4 || $parts[0] !== self::VERSION) {
            throw new RuntimeException('Valor cifrado em formato desconhecido.');
        }

        $iv = base64_decode($parts[1], true);
        $tag = base64_decode($parts[2], true);
        $ciphertext = base64_decode($parts[3], true);

        if ($iv === false || $tag === false || $ciphertext === false) {
            throw new RuntimeException('Valor cifrado corrompido.');
        }

        if (strlen($iv) !== self::IV_BYTES || strlen($tag) !== self::TAG_BYTES) {
            throw new RuntimeException('Valor cifrado com tamanho inesperado.');
        }

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::ALGORITHM,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $context
        );

        if ($plaintext === false) {
            throw new RuntimeException(
                'Não foi possível decifrar o valor: chave errada, dado adulterado ou contexto divergente.'
            );
        }

        return $plaintext;
    }

    /**
     * O texto parece um payload cifrado por este painel?
     */
    public static function isEncrypted(string $payload): bool
    {
        return str_starts_with($payload, self::VERSION . self::SEPARATOR);
    }

    /**
     * Texto exibido no lugar do valor.
     */
    public static function mask(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return self::MASK;
    }

    /**
     * Normaliza um caminho, resolvendo links simbólicos quando possível.
     */
    private static function canonicalPath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $resolved = realpath($path);

        if ($resolved !== false) {
            return rtrim(str_replace('\\', '/', $resolved), '/');
        }

        $parent = realpath(dirname($path));

        if ($parent === false) {
            return rtrim($path, '/');
        }

        return rtrim(str_replace('\\', '/', $parent) . '/' . basename($path), '/');
    }
}

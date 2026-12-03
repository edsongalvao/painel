<?php

declare(strict_types=1);

namespace Panel\Security;

use RuntimeException;

final class EnvCipher
{
    private string $key;

    public function __construct(?string $keyPath = null)
    {
        $keyPath ??= getenv('PANEL_ENV_KEY') ?: '/etc/vps-panel/env.key';
        $directory = dirname($keyPath);
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Não foi possível criar o diretório da chave.');
        }
        if (is_link($directory) || is_link($keyPath)) {
            throw new RuntimeException('Caminho da chave de ambiente inválido.');
        }

        if (!is_file($keyPath)) {
            $key = random_bytes(32);
            $handle = fopen($keyPath, 'x+b');
            if ($handle === false) {
                throw new RuntimeException('Não foi possível criar a chave AES-256-GCM.');
            }
            if (!chmod($keyPath, 0600)) {
                fclose($handle);
                unlink($keyPath);
                throw new RuntimeException('Não foi possível proteger a chave AES-256-GCM.');
            }
            $written = fwrite($handle, $key);
            fclose($handle);
            if ($written !== 32) {
                throw new RuntimeException('Não foi possível criar a chave AES-256-GCM.');
            }
        } else {
            if (!is_file($keyPath)) {
                throw new RuntimeException('Caminho da chave de ambiente inválido.');
            }
            if (!chmod($keyPath, 0600)) {
                throw new RuntimeException('Não foi possível proteger a chave AES-256-GCM.');
            }
            $key = file_get_contents($keyPath);
            if (!is_string($key) || strlen($key) !== 32) {
                throw new RuntimeException('Chave de ambiente inválida.');
            }
        }

        if (!chmod($keyPath, 0600)) {
            throw new RuntimeException('Não foi possível proteger a chave AES-256-GCM.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && (fileperms($keyPath) & 0777) !== 0600) {
            throw new RuntimeException('Permissões inseguras na chave AES-256-GCM.');
        }
        $this->key = $key;
    }

    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $this->key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag
        );
        if (!is_string($ciphertext)) {
            throw new RuntimeException('Falha ao criptografar o arquivo de ambiente.');
        }
        return base64_encode($nonce) . '.' . base64_encode($tag) . '.' . base64_encode($ciphertext);
    }

    public function decrypt(string $payload): string
    {
        $parts = explode('.', $payload);
        if (count($parts) !== 3) {
            throw new RuntimeException('Payload criptografado inválido.');
        }
        $nonce = base64_decode($parts[0], true);
        $tag = base64_decode($parts[1], true);
        $ciphertext = base64_decode($parts[2], true);
        if ($nonce === false || $tag === false || $ciphertext === false) {
            throw new RuntimeException('Payload criptografado inválido.');
        }

        $plaintext = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            $this->key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag
        );
        if (!is_string($plaintext)) {
            throw new RuntimeException('Falha ao descriptografar o arquivo de ambiente.');
        }
        return $plaintext;
    }
}

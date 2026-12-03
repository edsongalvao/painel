<?php

declare(strict_types=1);

namespace Panel\Ssh;

use Panel\Database\Database;
use Panel\System\WrapperClient;
use InvalidArgumentException;
use RuntimeException;

final class SshKeyService
{
    public function __construct(
        private readonly Database $database,
        private readonly WrapperClient $wrapper
    ) {
    }

    public function keys(): array
    {
        return $this->database->pdo()->query(
            'SELECT id, fingerprint, label, key_type, created_at
             FROM ssh_keys WHERE is_active = 1 ORDER BY id DESC'
        )->fetchAll();
    }

    public function add(string $publicKey, string $label): string
    {
        $publicKey = trim($publicKey);
        if ($publicKey === '' || strlen($publicKey) > 16384 || preg_match('/[\r\n]/', $publicKey)) {
            throw new InvalidArgumentException('Informe uma única chave pública válida.');
        }
        $parts = preg_split('/\s+/', $publicKey, 3);
        if (!is_array($parts) || count($parts) < 2) {
            throw new InvalidArgumentException('Formato de chave pública inválido.');
        }
        $keyType = $parts[0];
        if (!in_array($keyType, [
            'ssh-ed25519',
            'ecdsa-sha2-nistp256',
            'ecdsa-sha2-nistp384',
            'ecdsa-sha2-nistp521',
            'ssh-rsa',
        ], true)) {
            throw new InvalidArgumentException('Tipo de chave pública não suportado.');
        }
        $label = trim($label);
        if ($label === '' || strlen($label) > 100) {
            throw new InvalidArgumentException('O rótulo deve ter entre 1 e 100 caracteres.');
        }

        $fingerprint = $this->wrapper->run(['ssh-key-add', $publicKey]);
        if (!preg_match('/^SHA256:[A-Za-z0-9+\/]+$/', $fingerprint)) {
            throw new RuntimeException('O wrapper não retornou um fingerprint válido.');
        }

        $stmt = $this->database->pdo()->prepare(
            'INSERT INTO ssh_keys (fingerprint, label, key_type, is_active, created_at)
             VALUES (:fingerprint, :label, :key_type, 1, :created_at)
             ON CONFLICT(fingerprint) DO UPDATE SET
                label = excluded.label, key_type = excluded.key_type,
                is_active = 1, revoked_at = NULL'
        );
        $stmt->execute([
            'fingerprint' => $fingerprint,
            'label' => $label,
            'key_type' => $keyType,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
        return $fingerprint;
    }

    public function revoke(string $fingerprint): void
    {
        if (!preg_match('/^SHA256:[A-Za-z0-9+\/]+$/', $fingerprint)) {
            throw new InvalidArgumentException('Fingerprint inválido.');
        }
        $this->wrapper->run(['ssh-key-revoke', $fingerprint]);
        $stmt = $this->database->pdo()->prepare(
            'UPDATE ssh_keys SET is_active = 0, revoked_at = :revoked_at
             WHERE fingerprint = :fingerprint AND is_active = 1'
        );
        $stmt->execute([
            'revoked_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'fingerprint' => $fingerprint,
        ]);
    }
}

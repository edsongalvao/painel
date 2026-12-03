<?php

declare(strict_types=1);

namespace Panel\Proxy;

use RuntimeException;

final class PortGuard
{
    public function isListening(int $port): bool
    {
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('Porta inválida.');
        }

        $command = '/proc/net/tcp';
        if (is_file($command)) {
            $content = @file_get_contents($command);
            if (is_string($content)) {
                $hexPort = strtoupper(str_pad(dechex($port), 4, '0', STR_PAD_LEFT));
                foreach (preg_split('/\R/', $content) ?: [] as $line) {
                    if (preg_match('/:\s*([0-9A-F]{4})\s+([0-9A-F]{8}):([0-9A-F]{4})/', $line, $match)) {
                        if ($match[1] === $hexPort && $match[3] === '0A') {
                            return true;
                        }
                    }
                }
            }
        }

        if (function_exists('stream_socket_server')) {
            $server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errorCode, $errorMessage);
            if ($server === false) {
                return true;
            }
            fclose($server);
        }
        return false;
    }

    public function assertApplicationPortAvailable(int $port): void
    {
        if ($this->isListening($port)) {
            throw new RuntimeException('Porta ' . $port . ' já está ocupada.');
        }
    }

    public function detectIngress(): array
    {
        return [
            '80' => $this->isListening(80),
            '443' => $this->isListening(443),
        ];
    }
}

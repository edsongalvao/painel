<?php

declare(strict_types=1);

namespace Panel\Deploy;

/**
 * Presets de aplicação.
 *
 * Um preset define a imagem, o comando e a porta interna do container. O
 * `php-frankenphp` roda a aplicação do usuário no **próprio** FrankenPHP, com
 * a configuração dele — nunca no runtime do painel.
 */
final class Preset
{
    public const PHP_FRANKENPHP = 'php-frankenphp';

    public const NODE_API = 'node-api';

    public const PYTHON_ASGI = 'python-asgi';

    public const QUEUE_WORKER = 'queue-worker';

    /** Rede interna que liga o painel às aplicações. */
    public const NETWORK = 'panel_internal_net';

    /**
     * @return list<array{id: string, label: string, image: string, command: list<string>, port: int|null, description: string}>
     */
    public static function all(): array
    {
        return [
            [
                'id' => self::PHP_FRANKENPHP,
                'label' => 'PHP com FrankenPHP',
                'image' => 'dunglas/frankenphp:1.14.1-php8.6-bookworm',
                'command' => ['frankenphp', 'run', '--config', '/app/Caddyfile'],
                'port' => 8000,
                'description' => 'Aplicação PHP servida pelo FrankenPHP, isolada do runtime do painel.',
            ],
            [
                'id' => self::NODE_API,
                'label' => 'Node API',
                'image' => 'node:20-slim',
                'command' => ['node', 'server.js'],
                'port' => 3000,
                'description' => 'API HTTP em Node.js, com porta interna exposta na rede interna.',
            ],
            [
                'id' => self::PYTHON_ASGI,
                'label' => 'Python ASGI',
                'image' => 'python:3.12-slim',
                'command' => ['uvicorn', 'app:app', '--host', '0.0.0.0', '--port', '8000'],
                'port' => 8000,
                'description' => 'Aplicação ASGI com Uvicorn, com porta interna exposta na rede interna.',
            ],
            [
                'id' => self::QUEUE_WORKER,
                'label' => 'Worker de fila',
                'image' => 'node:20-slim',
                'command' => ['node', 'worker.js'],
                'port' => null,
                'description' => 'Processo de consumo de fila, sem porta: roda até ser interrompido.',
            ],
        ];
    }

    /**
     * @return array{id: string, label: string, image: string, command: list<string>, port: int|null, description: string}|null
     */
    public static function find(string $id): ?array
    {
        foreach (self::all() as $preset) {
            if ($preset['id'] === $id) {
                return $preset;
            }
        }

        return null;
    }

    public static function exists(string $id): bool
    {
        return self::find($id) !== null;
    }
}

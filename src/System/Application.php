<?php

declare(strict_types=1);

namespace Panel\System;

use Panel\Http\Request;
use Panel\Http\Response;
use Panel\Http\Router;

/**
 * Núcleo da aplicação.
 *
 * Uma instância é criada por processo. No modo Worker do FrankenPHP ela
 * permanece viva entre requisições, portanto todo estado dependente da
 * requisição precisa ser descartado em terminate().
 */
final class Application
{
    /** Definido uma única vez, na inicialização do worker. */
    private static bool $workerMode = false;

    private Router $router;

    private Config $config;

    private string $version;

    private float $startedAt;

    private ?Request $currentRequest = null;

    private function __construct(Config $config, Router $router, string $version)
    {
        $this->config = $config;
        $this->router = $router;
        $this->version = $version;
        $this->startedAt = microtime(true);
    }

    public static function create(string $panelDir): self
    {
        $application = new self(
            Config::fromEnvironment($panelDir),
            new Router(),
            self::readVersion($panelDir),
        );

        $application->registerRoutes();

        return $application;
    }

    /**
     * Marca o processo como Worker do FrankenPHP.
     *
     * Deve ser chamado uma única vez, antes do loop de requisições.
     */
    public static function useWorkerMode(): void
    {
        self::$workerMode = true;
    }

    public static function isWorkerMode(): bool
    {
        return self::$workerMode;
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function version(): string
    {
        return $this->version;
    }

    public function handle(Request $request): Response
    {
        $this->currentRequest = $request;

        return $this->router->dispatch($request);
    }

    /**
     * Descarta o estado que pertence à requisição.
     *
     * Chamado ao final de cada requisição no modo Worker. FrankenPHP já
     * reinicializa superglobals (exceto $_ENV), corpo da requisição, cabeçalhos
     * de resposta e sessão; o que resta é descartado aqui.
     */
    public function terminate(): void
    {
        $this->currentRequest = null;
    }

    private function registerRoutes(): void
    {
        $this->router->get('/health', function (): Response {
            return Response::json([
                'status' => 'ok',
                'panel' => 'tinypanel',
                'version' => $this->version,
                'php' => PHP_VERSION,
                'runtime' => self::isWorkerMode() ? 'frankenphp-worker' : 'frankenphp-classic',
                'uptime_seconds' => (int) (microtime(true) - $this->startedAt),
            ]);
        });

        $this->router->get('/', fn (): Response => Response::html($this->renderLandingPage()));
    }

    private function renderLandingPage(): string
    {
        $version = htmlspecialchars($this->version, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $runtime = self::isWorkerMode() ? 'Worker mode' : 'modo clássico';
        $phpVersion = htmlspecialchars(PHP_VERSION, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $port = (string) $this->config->port;

        return <<<HTML
        <!DOCTYPE html>
        <html lang="pt-BR" class="dark">
        <head>
            <meta charset="UTF-8" />
            <meta name="viewport" content="width=device-width, initial-scale=1.0" />
            <title>TinyPanel</title>
            <style>
                :root { color-scheme: dark; }
                * { box-sizing: border-box; }
                body {
                    margin: 0;
                    min-height: 100vh;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    background: #0A0D12;
                    color: #F1F5F9;
                    font-family: Inter, system-ui, -apple-system, "Segoe UI", sans-serif;
                }
                .card {
                    width: min(560px, calc(100vw - 32px));
                    background: #111620;
                    border: 1px solid #1F293A;
                    border-radius: 12px;
                    padding: 32px;
                }
                h1 { margin: 0 0 4px; font-size: 20px; letter-spacing: -0.01em; }
                p { margin: 0 0 24px; color: #94A3B8; font-size: 14px; }
                dl { display: grid; grid-template-columns: 140px 1fr; gap: 12px 16px; margin: 0; font-size: 13px; }
                dt { color: #94A3B8; }
                dd { margin: 0; font-family: "JetBrains Mono", ui-monospace, monospace; color: #F1F5F9; }
                .pill {
                    display: inline-flex; align-items: center; gap: 8px;
                    padding: 6px 12px; border-radius: 9999px;
                    background: rgba(34, 197, 94, 0.10); border: 1px solid rgba(34, 197, 94, 0.20);
                    color: #34D399; font-size: 12px; font-weight: 500; margin-bottom: 20px;
                }
                .dot { width: 8px; height: 8px; border-radius: 9999px; background: #22C55E; }
                code { color: #3B82F6; }
            </style>
        </head>
        <body>
            <main class="card">
                <span class="pill"><span class="dot"></span> Painel operacional</span>
                <h1>TinyPanel</h1>
                <p>Base do runtime instalada. A interface administrativa entra na Fase 3.</p>
                <dl>
                    <dt>Versão</dt><dd>{$version}</dd>
                    <dt>Runtime</dt><dd>FrankenPHP · {$runtime}</dd>
                    <dt>PHP</dt><dd>{$phpVersion}</dd>
                    <dt>Porta</dt><dd>{$port}</dd>
                    <dt>Saúde</dt><dd><code>/health</code></dd>
                </dl>
            </main>
        </body>
        </html>
        HTML;
    }

    private static function readVersion(string $panelDir): string
    {
        $file = rtrim($panelDir, '/') . '/VERSION';

        if (!is_file($file)) {
            return 'dev';
        }

        $version = trim((string) file_get_contents($file));

        return $version === '' ? 'dev' : $version;
    }
}

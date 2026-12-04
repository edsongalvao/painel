<?php

declare(strict_types=1);

/**
 * Gera uma previa estatica da tela de Variaveis, com o CSS embutido.
 *
 * A previa nao e versionada (prints/ fica fora do repositorio) e serve para
 * conferir o layout sem depender de navegador autenticado.
 */

namespace Panel;

use Panel\Database\Database;
use Panel\Http\Request;
use Panel\Security\GateService;
use Panel\System\Application;

$panelDir = dirname(__DIR__);

require_once $panelDir . '/src/autoload.php';

$preview = sys_get_temp_dir() . '/tinypanel-preview-' . bin2hex(random_bytes(6));

@mkdir($preview . '/config', 0750, true);
@mkdir($preview . '/data', 0750, true);
@mkdir($preview . '/public', 0750, true);

putenv('PANEL_CONFIG_DIR=' . $preview . '/config');
putenv('PANEL_DATA_DIR=' . $preview . '/data');
putenv('PANEL_PUBLIC_DIR=' . $preview . '/public');

$database = Database::inMemory();
$application = Application::createWithDatabase($panelDir, $database);
$application->auth()->createUser('admin@preview.test', 'Administrador', 'senha-super-segura-1', GateService::ROLE_ADMIN);

$store = $application->envStore();
$store->set('NODE_ENV', 'production');
$store->set('PORT', '3000');
$store->set('DATABASE_URL', 'postgres://panel:segredo@localhost:5432/painel');

$cookies = [];
$send = static function (string $method, string $path, array $fields = []) use ($application, &$cookies): string {
    $header = [];

    foreach ($cookies as $name => $value) {
        $header[] = $name . '=' . $value;
    }

    $response = $application->handle(Request::fromArray(
        $method,
        $path,
        [],
        [
            'cookie' => implode('; ', $header),
            'content-type' => 'application/x-www-form-urlencoded',
        ],
        $method === 'POST' ? http_build_query($fields) : ''
    ));

    foreach ($response->headerLines() as [$name, $value]) {
        if (strcasecmp($name, 'Set-Cookie') !== 0) {
            continue;
        }

        $pair = explode(';', $value)[0];

        if (!str_contains($pair, '=')) {
            continue;
        }

        [$cookieName, $cookieValue] = explode('=', $pair, 2);

        if (trim($cookieValue) !== '') {
            $cookies[trim($cookieName)] = urldecode(trim($cookieValue));
        }
    }

    return $response->body();
};

$send('GET', '/login');
$send('POST', '/login', [
    '_token' => $cookies['tinypanel_csrf'] ?? '',
    'email' => 'admin@preview.test',
    'password' => 'senha-super-segura-1',
]);

$html = $send('GET', '/host/variaveis');
$css = (string) file_get_contents($panelDir . '/public/assets/app.css');

$html = str_replace(
    '<link rel="stylesheet" href="/assets/app.css" />',
    '<style>' . $css . '</style>',
    $html
);

// O preview nao carrega os scripts: o Alpine e o HTMX ficam de fora.
$html = preg_replace('#<script[^>]*></script>#', '', $html) ?? $html;

$target = $panelDir . '/prints/variaveis.html';

if (!is_dir(dirname($target))) {
    @mkdir(dirname($target), 0750, true);
}

file_put_contents($target, $html);

echo 'gerado: ', $target, ' (', strlen($html), " bytes)\n";
echo 'tem o contador: ', (str_contains($html, 'data-env-counter') ? 'sim' : 'nao'), "\n";
echo 'tem a mascara: ', (str_contains($html, '••••••••') ? 'sim' : 'nao'), "\n";
echo 'tem texto claro: ', (str_contains($html, 'segredo') ? 'SIM (problema)' : 'nao'), "\n";

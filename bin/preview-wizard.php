<?php

declare(strict_types=1);

/**
 * Gera uma previa estatica do wizard de deploy, com o CSS embutido.
 *
 * A previa nao e versionada (prints/ fica fora do repositorio) e serve para
 * conferir o layout das quatro etapas sem depender de navegador autenticado.
 * As etapas sao mostradas todas de uma vez e a revisao recebe um plano de
 * exemplo, para que o desenho completo possa ser conferido de uma vez.
 */

namespace Panel;

use Panel\Database\Database;
use Panel\Deploy\DeployPlan;
use Panel\Deploy\Preset;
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
$store->set('DATABASE_URL', 'postgres://panel:segredo@localhost:5432/painel');
$store->set('API_TOKEN', 'tok_de_exemplo');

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

$html = $send('GET', '/apps/nova');
$css = (string) file_get_contents($panelDir . '/public/assets/app.css');

// Um plano de exemplo preenche a etapa de revisao.
$plan = DeployPlan::fromInput([
    'name' => 'Loja Virtual',
    'preset' => Preset::NODE_API,
    'domain' => 'loja.exemplo.com',
    'public_port' => '8099',
    'memory' => '512M',
    'variables' => ['NODE_ENV', 'DATABASE_URL'],
]);

$rows = [
    'Nome' => $plan->name,
    'Identificador' => $plan->slug,
    'Preset' => $plan->preset['label'],
    'Imagem' => $plan->preset['image'],
    'Porta pública' => (string) $plan->publicPort,
    'Memória' => $plan->memory,
    'Variáveis' => implode(', ', $plan->variables),
];

$summary = '';

foreach ($rows as $label => $value) {
    $summary .= '<div class="tp-detail-row"><span class="tp-detail-label">'
        . htmlspecialchars($label, ENT_QUOTES) . '</span><span class="tp-code">'
        . htmlspecialchars($value, ENT_QUOTES) . '</span></div>';
}

$html = str_replace(
    '<div class="tp-detail" data-wizard-summary></div>',
    '<div class="tp-detail" data-wizard-summary>' . $summary . '</div>',
    $html
);

$html = str_replace(
    '<pre class="tp-code-block mt-2" data-wizard-compose></pre>',
    '<pre class="tp-code-block mt-2" data-wizard-compose>'
        . htmlspecialchars($plan->composeYaml(), ENT_QUOTES) . '</pre>',
    $html
);

// A previa mostra as quatro etapas de uma vez. O atributo hidden é removido
// do HTML: o preflight do Tailwind aplica display:none nele com !important,
// e a previa não precisa da disputa de cascata.
$html = preg_replace(
    '/(<section class="tp-wizard-panel" data-wizard-step="[0-9]") hidden>/',
    '$1>',
    $html
) ?? $html;

$previewCss = $css . '
    [data-wizard-step] + [data-wizard-step] { margin-top: 2rem; padding-top: 2rem; border-top: 1px dashed rgb(148 163 184 / 0.25); }
';

$html = str_replace(
    '<link rel="stylesheet" href="/assets/app.css" />',
    '<style>' . $previewCss . '</style>',
    $html
);

// O preview nao carrega os scripts: o Alpine e o HTMX ficam de fora.
$html = preg_replace('#<script[^>]*></script>#', '', $html) ?? $html;

$target = $panelDir . '/prints/wizard-deploy.html';

if (!is_dir(dirname($target))) {
    @mkdir(dirname($target), 0750, true);
}

file_put_contents($target, $html);

echo 'gerado: ', $target, ' (', strlen($html), " bytes)\n";
echo 'tem as quatro etapas: ', (substr_count($html, 'data-wizard-step=') === 4 ? 'sim' : 'nao'), "\n";
echo 'tem o compose.yaml: ', (str_contains($html, 'image: node:20-slim') ? 'sim' : 'nao'), "\n";
echo 'tem texto claro: ', (str_contains($html, 'segredo') ? 'SIM (problema)' : 'nao'), "\n";

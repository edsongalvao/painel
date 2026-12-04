<?php

declare(strict_types=1);

/**
 * Testes da Fase 4: drill-down de recursos e telemetria em tempo real.
 *
 * A fase é medida, então os testes verificam o que dá para verificar de
 * forma determinística: a leitura do /proc, o cálculo das métricas, a
 * retenção do histórico, o stream SSE, o padrão de drill-down e as rotas.
 *
 * Uso:
 *   php tests/phase4.php
 */

namespace Panel;

use Panel\Database\Database;
use Panel\Http\Pages;
use Panel\Http\Request;
use Panel\Http\Response;
use Panel\Security\GateService;
use Panel\Security\SessionManager;
use Panel\System\Application;
use Panel\System\Navigation;
use Panel\Telemetry\MetricStore;
use Panel\Telemetry\MetricsSource;
use Panel\Telemetry\MetricsStream;
use Panel\Telemetry\ProcMetricsSource;
use Panel\Telemetry\ServiceStatus;
use Panel\Telemetry\SystemMetrics;

$panelDir = dirname(__DIR__);

require_once $panelDir . '/src/autoload.php';

$failures = [];
$checks = 0;

$assert = static function (string $name, bool $passed, string $detail = '') use (&$failures, &$checks): void {
    $checks++;

    if ($passed) {
        printf("  ok    %s\n", $name);

        return;
    }

    $failures[] = $name;
    printf("  FALHA %s%s\n", $name, $detail === '' ? '' : " — {$detail}");
};

/**
 * Navegador de teste: mantém cookies entre requisições.
 */
final class TelemetryTestClient
{
    /** @var array<string, string> */
    private array $cookies = [];

    public function __construct(private readonly Application $application)
    {
    }

    public function get(string $path, array $headers = [], array $server = []): Response
    {
        return $this->send(Request::fromArray(
            'GET',
            $path,
            [],
            $headers + ['cookie' => $this->cookieHeader()],
            '',
            $server
        ));
    }

    /**
     * @param array<string, string> $fields
     */
    public function post(string $path, array $fields = [], array $headers = [], array $server = []): Response
    {
        return $this->send(Request::fromArray(
            'POST',
            $path,
            [],
            $headers + [
                'cookie' => $this->cookieHeader(),
                'content-type' => 'application/x-www-form-urlencoded',
            ],
            http_build_query($fields),
            $server
        ));
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    private function send(Request $request): Response
    {
        $response = $this->application->handle($request);

        foreach ($response->headerLines() as [$name, $value]) {
            if (strcasecmp($name, 'Set-Cookie') !== 0) {
                continue;
            }

            $pair = explode(';', $value)[0];

            if (!str_contains($pair, '=')) {
                continue;
            }

            [$cookieName, $cookieValue] = explode('=', $pair, 2);
            $cookieName = trim($cookieName);

            if (trim($cookieValue) === '' || str_contains($value, 'Max-Age=0')) {
                unset($this->cookies[$cookieName]);

                continue;
            }

            $this->cookies[$cookieName] = urldecode(trim($cookieValue));
        }

        $this->application->terminate();

        return $response;
    }

    private function cookieHeader(): string
    {
        $pairs = [];

        foreach ($this->cookies as $name => $value) {
            $pairs[] = $name . '=' . $value;
        }

        return implode('; ', $pairs);
    }
}

/**
 * Fonte de métricas com valores controlados.
 */
final class FakeMetricsSource implements MetricsSource
{
    /** @var array{idle: int, total: int}|null */
    public ?array $ticks = null;

    /** @var array<string, float>|null */
    public ?array $memory = null;

    /** @var array<string, float>|null */
    public ?array $load = null;

    /** @var array<string, float>|null */
    public ?array $disk = null;

    public ?int $uptime = null;

    public function cpuTicks(): ?array
    {
        return $this->ticks;
    }

    public function memory(): ?array
    {
        if ($this->memory === null) {
            return null;
        }

        return [
            'total_mb' => $this->memory['total_mb'],
            'used_mb' => $this->memory['used_mb'],
            'percent' => $this->memory['percent'],
            'swap_total_mb' => $this->memory['swap_total_mb'],
            'swap_used_mb' => $this->memory['swap_used_mb'],
            'swap_percent' => $this->memory['swap_percent'],
        ];
    }

    public function load(): ?array
    {
        if ($this->load === null) {
            return null;
        }

        return [
            'load1' => $this->load['load1'],
            'load5' => $this->load['load5'],
            'load15' => $this->load['load15'],
        ];
    }

    public function disk(string $path): ?array
    {
        if ($this->disk === null) {
            return null;
        }

        return [
            'total_gb' => $this->disk['total_gb'],
            'used_gb' => $this->disk['used_gb'],
            'percent' => $this->disk['percent'],
        ];
    }

    public function uptimeSeconds(): ?int
    {
        return $this->uptime;
    }
}

echo "Fase 4 — drill-down de recursos e telemetria\n\n";

echo "Leitura do /proc\n";

$fixture = sys_get_temp_dir() . '/tinypanel-proc-' . bin2hex(random_bytes(6));
@mkdir($fixture, 0750, true);

file_put_contents($fixture . '/stat', "cpu  1000 200 300 8000 100 0 0 0 0 0\ncpu0 100 20 30 800 10 0 0 0 0 0\nintr 12345\n");
file_put_contents($fixture . '/meminfo', "MemTotal:        2097152 kB\nMemFree:          524288 kB\nMemAvailable:    1048576 kB\nSwapTotal:        524288 kB\nSwapFree:         524288 kB\nBuffers:           1024 kB\n");
file_put_contents($fixture . '/loadavg', "0.52 0.31 0.17 2/345 6789\n");
file_put_contents($fixture . '/uptime', "123456.78 987654.32\n");

$proc = new ProcMetricsSource($fixture);

$ticks = $proc->cpuTicks();
$assert('cpu lê os contadores acumulados', $ticks !== null, 'null');
$assert('cpu soma os jiffies totais', ($ticks['total'] ?? 0) === 9600, 'total ' . ($ticks['total'] ?? 0));
$assert('cpu considera iowait como ocioso', ($ticks['idle'] ?? 0) === 8100, 'idle ' . ($ticks['idle'] ?? 0));

$memory = $proc->memory();
$assert('memória lê o total', ($memory['total_mb'] ?? 0) === 2048.0, 'total ' . ($memory['total_mb'] ?? 0));
$assert('memória usa MemAvailable', ($memory['used_mb'] ?? 0) === 1024.0, 'usado ' . ($memory['used_mb'] ?? 0));
$assert('memória calcula o percentual', ($memory['percent'] ?? 0) === 50.0, 'percentual ' . ($memory['percent'] ?? 0));
$assert('swap sem uso fica em zero', ($memory['swap_used_mb'] ?? -1) === 0.0, 'swap ' . ($memory['swap_used_mb'] ?? -1));

$load = $proc->load();
$assert('load average lê os três janelas', ($load['load1'] ?? 0) === 0.52 && ($load['load15'] ?? 0) === 0.17);

$assert('uptime é lido do host', $proc->uptimeSeconds() === 123456);

$empty = new ProcMetricsSource($fixture . '/nao-existe');
$assert('proc ausente devolve null em cpu', $empty->cpuTicks() === null);
$assert('proc ausente devolve null em memória', $empty->memory() === null);
$assert('proc ausente devolve null em load', $empty->load() === null);
$assert('proc ausente devolve null em uptime', $empty->uptimeSeconds() === null);

echo "\nColetor de métricas\n";

$database = Database::inMemory();
$database->migrate();
$store = new MetricStore($database);
$source = new FakeMetricsSource();
$metrics = new SystemMetrics($source, $store, $panelDir);

$source->ticks = ['idle' => 800, 'total' => 1000];
$first = $metrics->snapshot();
$assert('primeira leitura ainda não tem janela de CPU', $first['cpu_percent'] === 0.0, 'cpu ' . $first['cpu_percent']);

$source->ticks = ['idle' => 850, 'total' => 1100];
$second = $metrics->snapshot();
$assert('cpu é a diferença entre as leituras', $second['cpu_percent'] === 50.0, 'cpu ' . $second['cpu_percent']);

$source->memory = [
    'total_mb' => 4096.0,
    'used_mb' => 3600.0,
    'percent' => 87.9,
    'swap_total_mb' => 1024.0,
    'swap_used_mb' => 128.0,
    'swap_percent' => 12.5,
];
$source->load = ['load1' => 1.5, 'load5' => 1.2, 'load15' => 0.9];
$source->disk = ['total_gb' => 40.0, 'used_gb' => 33.0, 'percent' => 82.5];
$source->uptime = 864000;
$source->ticks = ['idle' => 900, 'total' => 1200];

$full = $metrics->snapshot();
$assert('memória é lida do coletor', $full['ram_used_mb'] === 3600.0);
$assert('swap é lido do coletor', $full['swap_used_mb'] === 128.0);
$assert('disco é lido do coletor', $full['disk_used_gb'] === 33.0);
$assert('load average é lido do coletor', $full['load1'] === 1.5);
$assert('uptime é lido do coletor', $full['uptime_seconds'] === 864000);
$assert('coleta completa não está degradada', $full['available'] === true, 'degradado: ' . implode(',', $full['degraded']));

$alerts = $full['alerts'];
$assert('alerta de memória acima de 80%', count(array_filter($alerts, static fn (array $a): bool => $a['metric'] === 'ram')) === 1);
$assert('alerta de disco acima de 80%', count(array_filter($alerts, static fn (array $a): bool => $a['metric'] === 'disk')) === 1);

$source->memory['percent'] = 79.9;
$source->disk['percent'] = 79.9;
$under = $metrics->snapshot();
$assert('sem alerta abaixo de 80%', $under['alerts'] === []);

$source->memory = null;
$source->disk = null;
$source->load = null;
$degraded = $metrics->snapshot();
$assert('métricas indisponíveis marcam degradação', $degraded['available'] === false);
$assert('degradação lista as métricas', in_array('ram', $degraded['degraded'], true) && in_array('disco', $degraded['degraded'], true));

echo "\nHistórico e retenção\n";

$historyDatabase = Database::inMemory();
$historyDatabase->migrate();
$history = new MetricStore($historyDatabase);
$history->saveCpuState(['idle' => 10, 'total' => 20]);
$assert('estado da CPU é gravado', ($history->loadCpuState() ?? []) === ['idle' => 10, 'total' => 20, 'percent' => 0.0]);

$sample = [
    'cpu_percent' => 12.5,
    'ram_used_mb' => 512.0,
    'ram_percent' => 25.0,
    'swap_used_mb' => 0.0,
    'swap_percent' => 0.0,
    'disk_used_gb' => 18.0,
    'disk_percent' => 45.0,
    'load1' => 0.5,
    'load5' => 0.4,
    'load15' => 0.3,
];

$assert('primeira amostra é gravada', $history->record($sample) === true);
$assert('segunda amostra é bloqueada pela janela de um minuto', $history->record($sample) === false);
$assert('histórico guarda uma amostra', $history->sampleCount() === 1);

$recent = $history->recent(1440);
$assert('histórico devolve a amostra', count($recent) === 1);
$assert('histórico preserva o percentual de CPU', (float) $recent[0]['cpu_percent'] === 12.5);

$historyDatabase->execute(
    'INSERT INTO metric_samples (cpu_percent, created_at) VALUES (1.0, :created_at)',
    ['created_at' => gmdate('Y-m-d H:i:s', time() - (48 * 3600))]
);
$assert('amostra antiga existe antes da poda', $history->sampleCount() === 2);
$history->prune();
$assert('retenção de 24 horas remove a amostra antiga', $history->sampleCount() === 1);

echo "\nEstado dos serviços\n";

$serviceFixture = sys_get_temp_dir() . '/tinypanel-services-' . bin2hex(random_bytes(6));
@mkdir($serviceFixture, 0750, true);
file_put_contents($serviceFixture . '/Caddyfile', "{\n}\n");
file_put_contents($serviceFixture . '/ufw.conf', "ENABLED=yes\n");
file_put_contents($serviceFixture . '/caddy', "#!/bin/sh\n");

$services = new ServiceStatus($serviceFixture, [
    'docker_socket' => $serviceFixture . '/docker.sock',
    'docker_bin' => $serviceFixture . '/docker',
    'caddy_bin' => $serviceFixture . '/caddy',
    'caddyfile' => $serviceFixture . '/Caddyfile',
    'ufw_bin' => $serviceFixture . '/ufw',
    'ufw_conf' => $serviceFixture . '/ufw.conf',
]);

$all = $services->all();
$assert('quatro serviços são verificados', count($all) === 4);

$byName = [];

foreach ($all as $service) {
    $byName[$service['name']] = $service;
}

$assert('docker ausente é inativo', $byName['docker']['status'] === ServiceStatus::STATUS_OFF);
$assert('proxy com arquivo e binário é operacional', $byName['proxy']['status'] === ServiceStatus::STATUS_OK);
$assert('ufw presente é operacional', $byName['firewall']['status'] === ServiceStatus::STATUS_OK);

file_put_contents($serviceFixture . '/docker', "#!/bin/sh\n");
$withBinary = new ServiceStatus($serviceFixture, [
    'docker_socket' => $serviceFixture . '/docker.sock',
    'docker_bin' => $serviceFixture . '/docker',
]);
$dockerState = null;

foreach ($withBinary->all() as $service) {
    if ($service['name'] === 'docker') {
        $dockerState = $service;
    }
}

$assert('docker com binário e sem socket fica em atenção', ($dockerState['status'] ?? '') === ServiceStatus::STATUS_WARN);

// Proxy embutido: o FrankenPHP traz o Caddy dentro do próprio binário, então
// um host sem `/usr/bin/caddy` tem o proxy no ar mesmo assim.
$embedded = new ServiceStatus($serviceFixture, [
    'caddy_bin' => $serviceFixture . '/caddy-independente',
    'caddyfile' => $serviceFixture . '/Caddyfile',
], true, true);

$embeddedProxy = null;

foreach ($embedded->all() as $service) {
    if ($service['name'] === 'proxy') {
        $embeddedProxy = $service;
    }
}

$assert('proxy embutido sem binário independente é operacional', ($embeddedProxy['status'] ?? '') === ServiceStatus::STATUS_OK);
$assert('proxy embutido cita o Caddy do FrankenPHP', str_contains((string) ($embeddedProxy['detail'] ?? ''), 'embutido no FrankenPHP'));

$embeddedWithoutFile = new ServiceStatus($serviceFixture, [
    'caddy_bin' => $serviceFixture . '/caddy-independente',
    'caddyfile' => $serviceFixture . '/Caddyfile-ausente',
], true, true);
$missingFileProxy = null;

foreach ($embeddedWithoutFile->all() as $service) {
    if ($service['name'] === 'proxy') {
        $missingFileProxy = $service;
    }
}

$assert('proxy embutido sem configuração gerenciada fica em atenção', ($missingFileProxy['status'] ?? '') === ServiceStatus::STATUS_WARN);

$embeddedWithBinary = new ServiceStatus($serviceFixture, [
    'caddy_bin' => $serviceFixture . '/caddy',
    'caddyfile' => $serviceFixture . '/Caddyfile',
], true, true);
$bothProxy = null;

foreach ($embeddedWithBinary->all() as $service) {
    if ($service['name'] === 'proxy') {
        $bothProxy = $service;
    }
}

$assert('proxy embutido com Caddy independente continua operacional', ($bothProxy['status'] ?? '') === ServiceStatus::STATUS_OK);
$assert('proxy embutido registra o Caddy independente', str_contains((string) ($bothProxy['detail'] ?? ''), 'independente'));

// O painel em si: com o FrankenPHP, o detalhe traz o modo correto.
$panelState = null;

foreach ($embedded->all() as $service) {
    if ($service['name'] === 'panel') {
        $panelState = $service;
    }
}

$assert('painel no FrankenPHP é operacional', ($panelState['status'] ?? '') === ServiceStatus::STATUS_OK);
$assert('painel no modo Worker cita o modo', str_contains((string) ($panelState['detail'] ?? ''), 'modo Worker'));

echo "\nStream SSE\n";

// O estado do contador é compartilhado em disco: cada execução usa um
// diretório próprio para não herdar a contagem da execução anterior.
$streamState = sys_get_temp_dir() . '/tinypanel-stream-test-' . bin2hex(random_bytes(6));
$stream = new MetricsStream(60, 0, 5, $streamState);
$frames = iterator_to_array($stream->frames(static fn (): array => ['cards' => []], 2));
$assert('o stream emite o número de eventos pedido', count($frames) === 2);
$assert('frame usa o evento metrics', str_starts_with($frames[0] ?? '', 'event: metrics'));
$assert('frame carrega dados em JSON', str_contains($frames[0] ?? '', 'data: {'));

$assert('primeiro assinante entra', $stream->acquire(42) === true);
$assert('segundo assinante entra', $stream->acquire(42) === true);
$assert('terceiro assinante é recusado', $stream->acquire(42) === false);
$assert('outro usuário não é afetado', $stream->acquire(43) === true);
$stream->release(42);
$assert('liberar vaga abre espaço', $stream->acquire(42) === true);

// O modo Worker do FrankenPHP usa threads: cada thread tem o próprio estado
// estático do PHP. O contador precisa ser compartilhado entre instâncias.
$otherWorker = new MetricsStream(60, 0, 5, $stream->stateDirectory());
$assert('contador é compartilhado entre instâncias', $otherWorker->activeFor(42) === 2, 'ativos ' . $otherWorker->activeFor(42));
$assert('instância nova respeita o limite global', $otherWorker->acquire(42) === false);

echo "\nDrill-down de recursos\n";

$navigation = new Navigation(new GateService(), GateService::ROLE_ADMIN);
$tabs = $navigation->resourceTabs(Navigation::RESOURCE_HOST);
$assert('o recurso host tem oito abas', count($tabs) === 8, 'abas: ' . count($tabs));
$assert('a primeira aba é a visão geral', ($tabs[0]['id'] ?? '') === 'host-overview');
$assert('as abas implementadas apontam para rotas reais', ($tabs[1]['href'] ?? '') === '/host/metricas' && ($tabs[2]['href'] ?? '') === '/host/servicos');
$assert('abas futuras ficam desabilitadas', ($tabs[3]['enabled'] ?? true) === false);
$assert('aba é encontrada pelo id', ($navigation->findTab(Navigation::RESOURCE_HOST, 'host-metrics')['href'] ?? '') === '/host/metricas');
$assert('aba inexistente devolve null', $navigation->findTab(Navigation::RESOURCE_HOST, 'inexistente') === null);
$assert('admin vê a aba de variáveis', $navigation->findTab(Navigation::RESOURCE_HOST, 'host-variables') !== null);

$operatorNavigation = new Navigation(new GateService(), GateService::ROLE_OPERATOR);
$operatorTabs = $operatorNavigation->resourceTabs(Navigation::RESOURCE_HOST);
$assert('operator mantém as abas de leitura do host', count($operatorTabs) === 7, 'abas: ' . count($operatorTabs));
$assert('operator não vê a aba de variáveis', $operatorNavigation->findTab(Navigation::RESOURCE_HOST, 'host-variables') === null);

echo "\nTelas e rotas\n";

$appDatabase = Database::inMemory();
$application = Application::createWithDatabase($panelDir, $appDatabase);
$application->auth()->createUser('admin@exemplo.test', 'Administrador', 'senha-super-segura-1', GateService::ROLE_ADMIN);
$application->auth()->createUser('operador@exemplo.test', 'Maria Operadora', 'senha-super-segura-2', GateService::ROLE_OPERATOR);

$client = new TelemetryTestClient($application);
$client->get('/login');
$client->post('/login', [
    '_token' => (string) $client->cookie('tinypanel_csrf'),
    'email' => 'admin@exemplo.test',
    'password' => 'senha-super-segura-1',
]);

$host = $client->get('/host');
$hostHtml = $host->body();

$assert('tela do host responde 200', $host->status() === 200, 'status ' . $host->status());
$assert('drill-down mostra o link de volta', str_contains($hostHtml, 'tp-drilldown-back') && str_contains($hostHtml, 'Voltar para Principal'));
$assert('drill-down mostra o card-seletor do recurso', str_contains($hostHtml, 'tp-resource-selector'));
$expectedStatus = 'Online';

foreach ($application->serviceStatus()->all() as $service) {
    if ($service['status'] === ServiceStatus::STATUS_OFF) {
        $expectedStatus = 'Atenção';

        break;
    }
}

$assert('drill-down mostra o status do recurso', str_contains($hostHtml, $expectedStatus), 'esperado ' . $expectedStatus);
$assert('drill-down mostra as abas do recurso', str_contains($hostHtml, 'tp-nav-tabs') && str_contains($hostHtml, 'Métricas'));
$assert('aba ativa é marcada', str_contains($hostHtml, 'tp-nav-link is-active'));
$assert('abas futuras ficam desabilitadas', str_contains($hostHtml, 'is-disabled') && str_contains($hostHtml, 'EM BREVE'));
$assert('cabeçalho de recurso com avatar e metadados', str_contains($hostHtml, 'tp-resource-header') && str_contains($hostHtml, 'tp-avatar'));
$assert('cartões de métrica do host', str_contains($hostHtml, 'CPU') && str_contains($hostHtml, 'Memória') && str_contains($hostHtml, 'Disco'));
$assert('barra de abas no rodapé da tela', str_contains($hostHtml, 'tp-tabbar'));
$assert('indicador de transmissão ao vivo', str_contains($hostHtml, 'data-live-indicator'));

$metricsPage = $client->get('/host/metricas');
$metricsHtml = $metricsPage->body();
$assert('tela de métricas responde 200', $metricsPage->status() === 200, 'status ' . $metricsPage->status());
$assert('métricas traz o histórico em SVG', str_contains($metricsHtml, 'tp-chart-canvas'));
$assert('métricas marca a aba ativa', str_contains($metricsHtml, 'tp-tab is-active'));

$servicesPage = $client->get('/host/servicos');
$servicesHtml = $servicesPage->body();
$assert('tela de serviços responde 200', $servicesPage->status() === 200, 'status ' . $servicesPage->status());
$assert('serviços listam os quatro componentes', str_contains($servicesHtml, 'Painel (FrankenPHP)')
    && str_contains($servicesHtml, 'Docker Engine')
    && str_contains($servicesHtml, 'Proxy (Caddy)')
    && str_contains($servicesHtml, 'Firewall (UFW)'));

$api = $client->get('/api/metrics');
$payload = json_decode($api->body(), true);
$assert('endpoint de métricas responde 200', $api->status() === 200, 'status ' . $api->status());
$assert('payload traz as métricas', is_array($payload['metrics'] ?? null) && isset($payload['metrics']['cpu_percent']));
$assert('payload traz os contadores', isset($payload['counters']['sessions'], $payload['counters']['users']));
$assert('payload traz os cards formatados', is_array($payload['cards'] ?? null) && count($payload['cards']) > 0);

$diagnostics = $client->get('/api/diagnostics');
$diagnosticsPayload = json_decode($diagnostics->body(), true);
$assert('diagnóstico responde 200', $diagnostics->status() === 200, 'status ' . $diagnostics->status());
$assert('diagnóstico traz painel, host e serviços', isset($diagnosticsPayload['panel'], $diagnosticsPayload['host'], $diagnosticsPayload['services']));
$assert('diagnóstico não expõe caminhos internos', !str_contains($diagnostics->body(), $panelDir));

$streamResponse = $client->get('/api/metrics/stream');
$assert('stream responde 200', $streamResponse->status() === 200, 'status ' . $streamResponse->status());
$assert('stream usa o tipo text/event-stream', str_contains((string) $streamResponse->header('content-type'), 'text/event-stream'));
$assert('stream desliga o cache do proxy', str_contains((string) $streamResponse->header('cache-control'), 'no-cache'));

$adminId = (int) $appDatabase->fetchValue('SELECT id FROM users WHERE email = :email', ['email' => 'admin@exemplo.test']);
$streamer = $application->metricsStream();
$streamer->acquire($adminId);
$streamer->acquire($adminId);
$refused = $client->get('/api/metrics/stream');
$assert('vaga excedida recusa o stream com 429', $refused->status() === 429, 'status ' . $refused->status());
$streamer->release($adminId);
$streamer->release($adminId);
$assert('vaga liberada depois da recusa', $application->metricsStream()->activeFor($adminId) === 0);

echo "\nPermissões\n";

$operator = new TelemetryTestClient($application);
$operator->get('/login');
$operator->post('/login', [
    '_token' => (string) $operator->cookie('tinypanel_csrf'),
    'email' => 'operador@exemplo.test',
    'password' => 'senha-super-segura-2',
]);

$assert('operator acessa a tela do host', $operator->get('/host')->status() === 200);
$assert('operator acessa as métricas', $operator->get('/host/metricas')->status() === 200);
$assert('operator não acessa o diagnóstico', $operator->get('/api/diagnostics')->status() === 403);
$assert('rota de métricas exige sessão', (new TelemetryTestClient($application))->get('/api/metrics')->status() === 401);

echo "\nAusência de polling\n";

$dashboard = $client->get('/');
$dashboardHtml = $dashboard->body();
$assert('painel não faz polling periódico de métricas', !str_contains($dashboardHtml, 'every 15s'));
$assert('painel atualiza o parcial sob demanda com HTMX', str_contains($dashboardHtml, 'hx-get="/partials/status"'));
$assert('cards do painel têm seletor de métrica', str_contains($dashboardHtml, 'data-metric-card="sessions"'));

$appJs = (string) file_get_contents($panelDir . '/public/assets/app.js');
$assert('cliente SSE usa EventSource', str_contains($appJs, 'new EventSource'));
$assert('cliente SSE reconecta com recuo', str_contains($appJs, 'Math.pow(2, attempt)'));
$assert('cliente SSE ouve o evento metrics', str_contains($appJs, "addEventListener('metrics'"));
$assert('cliente SSE limita o recuo', str_contains($appJs, '30000'));

echo "\nComponentes\n";

$header = Pages::resourceHeader([
    'name' => 'vps-01',
    'kind' => 'Servidor',
    'avatar' => 'VP',
    'status' => 'Online',
    'statusTone' => 'success',
    'uptime' => 'ativo há 3 dias e 4 h',
    'meta' => [['label' => 'Runtime', 'value' => 'FrankenPHP Worker']],
    'actions' => [['label' => 'Atualizar', 'icon' => 'refresh', 'href' => '/host']],
]);
$assert('cabeçalho mostra o nome do recurso', str_contains($header, 'vps-01'));
$assert('cabeçalho mostra a pill de status', str_contains($header, 'tp-pill-success') && str_contains($header, 'Online'));
$assert('cabeçalho mostra o tempo ativo', str_contains($header, 'ativo há 3 dias'));
$assert('cabeçalho mostra os metadados', str_contains($header, 'FrankenPHP Worker'));
$assert('cabeçalho mostra as ações', str_contains($header, 'href="/host"'));

$serviceList = Pages::serviceList([
    ['name' => 'docker', 'label' => 'Docker Engine', 'status' => 'off', 'detail' => 'Docker não encontrado.'],
]);
$assert('lista de serviços mostra o rótulo', str_contains($serviceList, 'Docker Engine'));
$assert('lista de serviços traduz o estado', str_contains($serviceList, 'Inativo'));

$chart = Pages::historyChart('cpu_percent', [
    ['cpu_percent' => 10.0],
    ['cpu_percent' => 40.0],
    ['cpu_percent' => 90.0],
], 'CPU');
$assert('gráfico devolve um SVG', str_contains($chart, '<svg') && str_contains($chart, 'tp-chart-line'));
$assert('gráfico mostra a última leitura', str_contains($chart, '90,0%'));
$assert('gráfico conta as amostras', str_contains($chart, '3 amostras'));

$emptyChart = Pages::historyChart('cpu_percent', [], 'CPU');
$assert('gráfico sem amostras mostra estado vazio', str_contains($emptyChart, 'Sem amostras ainda'));

$alerts = Pages::alertList([
    ['metric' => 'ram', 'level' => 'warning', 'message' => 'Memória acima de 80%.'],
]);
$assert('lista de alertas mostra a faixa', str_contains($alerts, 'tp-alert-warning') && str_contains($alerts, 'Memória acima de 80%'));
$assert('lista vazia de alertas não renderiza nada', Pages::alertList([]) === '');

$tabs = Pages::tabBar([
    ['id' => 'a', 'label' => 'Ativa', 'href' => '/a', 'enabled' => true],
    ['id' => 'b', 'label' => 'Futura', 'href' => '/b', 'enabled' => false],
], 'a');
$assert('barra de abas marca a ativa', str_contains($tabs, 'tp-tab is-active'));
$assert('barra de abas desabilita a futura', str_contains($tabs, 'tp-tab is-disabled'));

echo "\n";

printf("%d verificações, %d falhas\n", $checks, count($failures));

if ($failures !== []) {
    echo 'Falhas: ' . implode(', ', $failures) . "\n";
    exit(1);
}

echo "Fase 4 aprovada.\n";
exit(0);

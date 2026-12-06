<?php

declare(strict_types=1);

/**
 * Testes do proxy gerenciado.
 *
 * O que estes testes travam são as propriedades do proxy:
 *
 * 1. **O painel escreve só no próprio Caddyfile.** Um Caddy ou Nginx já
 *    instalado no host nunca é lido, reescrito nem reiniciado.
 *
 * 2. **Uma porta ocupada bloqueia a publicação.** O painel não disputa as
 *    portas 80 e 443 com outro serviço.
 *
 * 3. **A configuração recusa deixa o proxy como estava.** Se o proxy não
 *    aceita o arquivo novo, o anterior volta.
 *
 * 4. **O certificado é preservado.** Remover um domínio não apaga o
 *    certificado dele.
 *
 * Uso:
 *   php tests/proxy.php
 */

namespace Panel;

use Panel\Database\Database;
use Panel\Http\Request;
use Panel\Http\Response;
use Panel\Proxy\CertificateReader;
use Panel\Proxy\DnsSource;
use Panel\Proxy\DomainName;
use Panel\Proxy\HostState;
use Panel\Proxy\ManagedCaddyfile;
use Panel\Proxy\ProxyPlan;
use Panel\Proxy\ProxyRunner;
use Panel\Proxy\ProxyService;
use Panel\Proxy\ProxySite;
use Panel\Proxy\PublicIp;
use Panel\Proxy\PublicIpSource;
use Panel\Proxy\RenewalStore;
use Panel\Security\GateService;
use Panel\System\Application;

$panelDir = dirname(__DIR__);

require_once $panelDir . '/src/autoload.php';

/**
 * Proxy de mentira: o estado do host e a recarga são controlados pelo teste.
 */
final class ProxyFakeRunner implements ProxyRunner
{
    public HostState $state;

    public int $reloadStatus = 0;

    public string $reloadStdout = '';

    public string $reloadStderr = '';

    public int $renewStatus = 0;

    public string $renewStdout = '';

    public string $renewStderr = '';

    /** @var list<string> */
    public array $reloads = [];

    /** @var list<string> */
    public array $renewals = [];

    public function __construct(?HostState $state = null)
    {
        $this->state = $state ?? HostState::unknown();
    }

    public function state(): HostState
    {
        return $this->state;
    }

    public function reload(): array
    {
        $this->reloads[] = 'reload';

        return [
            'status' => $this->reloadStatus,
            'stdout' => $this->reloadStdout,
            'stderr' => $this->reloadStderr,
        ];
    }

    public function renew(string $domain): array
    {
        $this->renewals[] = $domain;

        return [
            'status' => $this->renewStatus,
            'stdout' => $this->renewStdout,
            'stderr' => $this->renewStderr,
        ];
    }
}

/**
 * DNS de mentira: nenhuma consulta sai para a rede.
 */
final class ProxyFakeDns implements DnsSource
{
    /** @var array<string, array{a: list<string>, aaaa: list<string>}> */
    public array $records = [];

    public function resolve(string $domain): array
    {
        return $this->records[$domain] ?? ['a' => [], 'aaaa' => []];
    }

    public function resolves(array $addresses): bool
    {
        return $addresses['a'] !== [] || $addresses['aaaa'] !== [];
    }

    public function pointsTo(array $addresses, string $ip): bool
    {
        return in_array($ip, $addresses['a'], true) || in_array($ip, $addresses['aaaa'], true);
    }

    public function flatten(array $addresses): array
    {
        return array_values(array_unique(array_merge($addresses['a'], $addresses['aaaa'])));
    }
}

/**
 * IP público de mentira: o teste não sai para a rede.
 */
final class ProxyFakeIp implements PublicIpSource
{
    public function __construct(private readonly ?string $ip = '203.0.113.10')
    {
    }

    public function resolve(?string $observedIp = null): PublicIp
    {
        return new PublicIp($this->ip, 'externo');
    }
}

/**
 * Cliente de teste: mantém cookies entre requisições.
 */
final class ProxyTestClient
{
    /** @var array<string, string> */
    private array $cookies = [];

    public function __construct(private readonly Application $application)
    {
    }

    public function get(string $path, array $query = []): Response
    {
        // O navegador separa a consulta do caminho; o teste pode escrever
        // os dois juntos.
        if (str_contains($path, '?')) {
            [$path, $raw] = explode('?', $path, 2);
            parse_str($raw, $parsed);
            $query = array_merge($parsed, $query);
        }

        return $this->send(Request::fromArray(
            'GET',
            $path,
            $query,
            ['cookie' => $this->cookieHeader()],
            ''
        ));
    }

    /**
     * @param array<string, string> $fields
     */
    public function post(string $path, array $fields = []): Response
    {
        return $this->send(Request::fromArray(
            'POST',
            $path,
            [],
            [
                'cookie' => $this->cookieHeader(),
                'content-type' => 'application/x-www-form-urlencoded',
            ],
            http_build_query($fields)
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

$fails = static function (callable $operation): bool {
    try {
        $operation();
    } catch (\Throwable) {
        return true;
    }

    return false;
};

$fixture = sys_get_temp_dir() . '/tinypanel-proxy-' . bin2hex(random_bytes(6));

@mkdir($fixture . '/config', 0750, true);
@mkdir($fixture . '/public', 0750, true);
@mkdir($fixture . '/data/env', 0750, true);
@mkdir($fixture . '/proxy', 0750, true);

echo "Domínio\n";

$domain = DomainName::parse('App.Exemplo.COM');

$assert('o domínio é normalizado em minúsculas', $domain->value === 'app.exemplo.com', $domain->value);
$assert('o domínio é aceito', DomainName::isValid('app.exemplo.com'));
$assert('o domínio com esquema é recusado', !DomainName::isValid('https://app.exemplo.com'));
$assert('o domínio com porta é recusado', !DomainName::isValid('app.exemplo.com:8080'));
$assert('o domínio curinga é recusado', !DomainName::isValid('*.exemplo.com'));
$assert('o endereço IP é recusado', !DomainName::isValid('203.0.113.10'));
$assert('o nome de uma parte só é recusado', !DomainName::isValid('exemplo'));
$assert('o localhost é recusado', !DomainName::isValid('localhost'));
$assert('o domínio com caminho é recusado', !DomainName::isValid('app.exemplo.com/admin'));
$assert('o domínio terminado em número é recusado', !DomainName::isValid('exemplo.123'));

echo "\nPlano de publicação\n";

$plan = ProxyPlan::fromInput(
    ['domain' => 'app.exemplo.com', 'target' => 'app', 'app' => 'loja'],
    ['panel_port' => 8080, 'apps' => ['loja' => ['name' => 'Loja', 'port' => 8081]]]
);

$assert('o plano carrega o domínio', $plan->domain->value === 'app.exemplo.com');
$assert('o destino é a aplicação', $plan->target === ProxySite::TARGET_APP);
$assert('o upstream vem da porta da aplicação', $plan->upstream() === '127.0.0.1:8081', $plan->upstream());

$panelPlan = ProxyPlan::fromInput(
    ['domain' => 'painel.exemplo.com', 'target' => 'panel'],
    ['panel_port' => 8080, 'apps' => []]
);

$assert('o destino é o painel', $panelPlan->upstream() === '127.0.0.1:8080', $panelPlan->upstream());

$manualPlan = ProxyPlan::fromInput(
    ['domain' => 'manual.exemplo.com', 'target' => 'manual', 'upstream_host' => '10.0.0.5', 'upstream_port' => '3000'],
    ['panel_port' => 8080, 'apps' => []]
);

$assert('o destino manual é aceito', $manualPlan->upstream() === '10.0.0.5:3000', $manualPlan->upstream());

$assert(
    'a aplicação inexistente é recusada',
    $fails(static fn () => ProxyPlan::fromInput(
        ['domain' => 'a.exemplo.com', 'target' => 'app', 'app' => 'inexistente'],
        ['panel_port' => 8080, 'apps' => []]
    ))
);

$assert(
    'a aplicação sem porta publicada é recusada',
    $fails(static fn () => ProxyPlan::fromInput(
        ['domain' => 'a.exemplo.com', 'target' => 'app', 'app' => 'loja'],
        ['panel_port' => 8080, 'apps' => ['loja' => ['name' => 'Loja', 'port' => null]]]
    ))
);

$assert(
    'a porta 80 no destino é recusada',
    $fails(static fn () => ProxyPlan::fromInput(
        ['domain' => 'a.exemplo.com', 'target' => 'manual', 'upstream_host' => '10.0.0.5', 'upstream_port' => '80'],
        ['panel_port' => 8080, 'apps' => []]
    ))
);

$assert(
    'a porta 443 no destino é recusada',
    $fails(static fn () => ProxyPlan::fromInput(
        ['domain' => 'a.exemplo.com', 'target' => 'manual', 'upstream_host' => '10.0.0.5', 'upstream_port' => '443'],
        ['panel_port' => 8080, 'apps' => []]
    ))
);

$assert(
    'o destino manual sem porta é recusado',
    $fails(static fn () => ProxyPlan::fromInput(
        ['domain' => 'a.exemplo.com', 'target' => 'manual', 'upstream_host' => '10.0.0.5'],
        ['panel_port' => 8080, 'apps' => []]
    ))
);

$assert(
    'o modo de TLS desconhecido é recusado',
    $fails(static fn () => ProxyPlan::fromInput(
        ['domain' => 'a.exemplo.com', 'target' => 'panel', 'ssl_mode' => 'inventado'],
        ['panel_port' => 8080, 'apps' => []]
    ))
);

$assert(
    'o alvo manual com endereço inválido é recusado',
    $fails(static fn () => ProxyPlan::fromInput(
        ['domain' => 'a.exemplo.com', 'target' => 'manual', 'upstream_host' => 'host inválido', 'upstream_port' => '3000'],
        ['panel_port' => 8080, 'apps' => []]
    ))
);

echo "\nArquivo do proxy\n";

$caddyfile = new ManagedCaddyfile($fixture . '/proxy/Caddyfile', $fixture . '/proxy/storage', '127.0.0.1:2020');

$site = new ProxySite('app.exemplo.com', ProxySite::TARGET_APP, '127.0.0.1:8081', 'loja', ProxySite::SSL_AUTO);
$rendered = $caddyfile->render([$site]);

$assert('o arquivo traz o domínio', str_contains($rendered, 'app.exemplo.com'));
$assert('o arquivo traz o upstream', str_contains($rendered, 'reverse_proxy 127.0.0.1:8081'));
$assert('o arquivo traz os marcadores da região', str_contains($rendered, ManagedCaddyfile::MARKER_BEGIN));
$assert('o arquivo traz o armazenamento', str_contains($rendered, $fixture . '/proxy/storage'));
$assert('o arquivo não traz o upstream em aspas', !str_contains($rendered, '"127.0.0.1:8081"'));

$internal = new ProxySite('teste.exemplo.com', ProxySite::TARGET_MANUAL, '127.0.0.1:3000', null, ProxySite::SSL_INTERNAL);
$none = new ProxySite('simples.exemplo.com', ProxySite::TARGET_MANUAL, '127.0.0.1:3000', null, ProxySite::SSL_NONE);

$assert(
    'o certificado interno aparece no arquivo',
    str_contains($caddyfile->render([$internal]), 'tls internal')
);

$assert(
    'o site sem TLS usa o esquema http',
    str_contains($caddyfile->render([$none]), 'http://simples.exemplo.com')
);

$caddyfile->write([$site]);

$assert('o arquivo foi gravado', is_file($fixture . '/proxy/Caddyfile'));

// O modo do arquivo só é verificável em um host POSIX.
if (PHP_OS_FAMILY !== 'Windows') {
    $assert('o arquivo tem permissão restrita', (fileperms($fixture . '/proxy/Caddyfile') & 0777) === 0640);
}

$read = $caddyfile->readSites();

$assert('o site é lido de volta', count($read) === 1, json_encode($read));
$assert('o upstream é lido de volta', ($read[0]['upstream'] ?? '') === '127.0.0.1:8081', json_encode($read));

// Uma ajuste manual fora da região administrada sobrevive à publicação.
file_put_contents(
    $fixture . '/proxy/Caddyfile',
    (string) file_get_contents($fixture . '/proxy/Caddyfile') . "\n# ajuste manual do administrador\n"
);

$caddyfile->write([$site, $internal]);

$afterWrite = (string) file_get_contents($fixture . '/proxy/Caddyfile');

$assert('o ajuste manual fora da região é preservado', str_contains($afterWrite, '# ajuste manual do administrador'));
$assert('a região traz os dois sites', str_contains($afterWrite, 'teste.exemplo.com'));

echo "\nEstado do host lido do wrapper\n";

$state = HostState::fromWrapperOutput(implode("\n", [
    'managed=active',
    'port80=gerenciado',
    'port443=livre',
    'hostproxy=nginx',
]));

$assert('o proxy gerenciado está ativo', $state->managedRunning());
$assert('a porta 80 é do painel', $state->port80 === HostState::PORT_MANAGED);
$assert('a porta 443 está livre', $state->port443 === HostState::PORT_FREE);
$assert('o proxy externo é detectado', $state->hasForeignProxy());
$assert('o proxy externo é listado', $state->hostProxies === ['nginx'], json_encode($state->hostProxies));
$assert('as portas estão disponíveis para o painel', $state->portsAvailable());

$foreign = HostState::fromWrapperOutput(implode("\n", [
    'managed=inactive',
    'port80=externo:nginx:1234',
    'port443=externo:nginx:1234',
    'hostproxy=nginx',
]));

$assert('a porta externa é detectada', $foreign->hasForeignPort());
$assert('as portas não estão disponíveis', !$foreign->portsAvailable());
$assert('a porta bloqueada é identificada', ($foreign->blockedPort()['port'] ?? 0) === 80, json_encode($foreign->blockedPort()));
$assert('o processo da porta bloqueada é informado', ($foreign->blockedPort()['name'] ?? '') === 'nginx');

echo "\nPublicação pelo serviço\n";

$database = Database::inMemory();
$database->migrate();

$runner = new ProxyFakeRunner(HostState::fromWrapperOutput("managed=active\nport80=livre\nport443=livre\nhostproxy="));
$dns = new ProxyFakeDns();
$dns->records['app.exemplo.com'] = ['a' => ['203.0.113.10'], 'aaaa' => []];

$caddyfile = new ManagedCaddyfile($fixture . '/proxy/Caddyfile', $fixture . '/proxy/storage', '127.0.0.1:2020');

$service = new ProxyService(
    $database,
    $caddyfile,
    $runner,
    new CertificateReader($caddyfile),
    $dns,
    new ProxyFakeIp(),
    8080,
    new RenewalStore($fixture . '/proxy/storage')
);

$database->execute(
    'INSERT INTO apps (name, slug, type, status, compose_path, created_at, updated_at)
     VALUES (:name, :slug, :type, :status, :compose_path, :created_at, :updated_at)',
    ['name' => 'Loja', 'slug' => 'loja', 'type' => 'node-api', 'status' => 'online',
        'compose_path' => $fixture . '/data/apps/loja/compose.yaml',
        'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]
);

// A porta publicada vem do compose.yaml que o próprio painel escreveu no deploy.
@mkdir($fixture . '/data/apps/loja', 0750, true);
file_put_contents($fixture . '/data/apps/loja/compose.yaml', implode("\n", [
    'name: loja',
    '',
    'services:',
    '  app:',
    '    image: node:20-slim',
    '    ports:',
    '      - "8081:3000"',
    '',
]));

$plan = $service->plan(['domain' => 'app.exemplo.com', 'target' => 'app', 'app' => 'loja']);

$result = $service->publish($plan);

$assert('a publicação devolve o domínio', ($result['site']['domain'] ?? '') === 'app.exemplo.com');
$assert('o proxy foi recarregado', count($runner->reloads) === 1);

$row = $database->fetchOne('SELECT * FROM proxy_sites WHERE domain = ?', ['app.exemplo.com']);

$assert('o domínio foi registrado', $row !== null);
$assert('o destino foi registrado', ($row['target'] ?? '') === 'app');
$assert('o upstream foi registrado', ($row['upstream'] ?? '') === '127.0.0.1:8081');
$assert('a linha não guarda segredo', !str_contains(json_encode($row) ?: '', 'secret'));

$written = (string) file_get_contents($fixture . '/proxy/Caddyfile');

$assert('o arquivo traz o site publicado', str_contains($written, 'app.exemplo.com'));
$assert('o arquivo traz o upstream', str_contains($written, 'reverse_proxy 127.0.0.1:8081'));

$assert(
    'publicar o mesmo domínio de novo é recusado',
    $fails(static fn () => $service->publish($plan))
);

// A reexecução do instalador reescreve o arquivo do proxy a partir do que
// o painel administrou: o domínio publicado precisa continuar no ar.
$rewritten = new ManagedCaddyfile($fixture . '/proxy/Caddyfile', $fixture . '/proxy/storage', '127.0.0.1:2020');
$rewritten->write($service->sites());

$assert(
    'reescrever o arquivo do proxy preserva o domínio publicado',
    str_contains((string) file_get_contents($fixture . '/proxy/Caddyfile'), 'app.exemplo.com')
);

echo "\nAlerta de certificado perto do vencimento\n";

// O OpenSSL do PHP precisa de um arquivo de configuração: em alguns hosts —
// o Windows de desenvolvimento, por exemplo — ele não encontra nenhum e a
// assinatura do certificado falha. O teste escreve um mínimo no diretório
// temporário e o informa nas três chamadas.
$opensslConfig = $fixture . '/openssl.cnf';

file_put_contents($opensslConfig, implode("\n", [
    '[ req ]',
    'default_bits = 2048',
    'distinguished_name = req_distinguished_name',
    'prompt = no',
    '',
    '[ req_distinguished_name ]',
    'CN = certificado.de.teste',
    '',
]));

/**
 * Um certificado autoassinado, com um prazo controlado.
 */
$makeCertificate = static function (string $commonName, int $days) use ($opensslConfig): string {
    $key = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
        'config' => $opensslConfig,
    ]);

    if ($key === false) {
        throw new RuntimeException('não foi possível criar a chave do certificado de teste');
    }

    $csr = openssl_csr_new(
        ['commonName' => $commonName],
        $key,
        ['config' => $opensslConfig]
    );

    if ($csr === false) {
        throw new RuntimeException('não foi possível pedir o certificado de teste');
    }

    $certificate = openssl_csr_sign($csr, null, $key, $days, ['config' => $opensslConfig]);

    if ($certificate === false) {
        throw new RuntimeException('não foi possível assinar o certificado de teste');
    }

    $pem = '';

    if (!openssl_x509_export($certificate, $pem)) {
        throw new RuntimeException('não foi possível exportar o certificado de teste');
    }

    return $pem;
};

// Um certificado que vence em 5 dias: o painel precisa avisar que a
// renovação automática parou de acontecer.
$expiringDirectory = $fixture
    . '/proxy/storage/certificates/acme-v02.api.letsencrypt.org-directory/perto.exemplo.com';

@mkdir($expiringDirectory, 0750, true);
file_put_contents(
    $expiringDirectory . '/perto.exemplo.com.crt',
    $makeCertificate('perto.exemplo.com', 5)
);

$expiringPlan = $service->plan(['domain' => 'perto.exemplo.com', 'target' => 'panel']);
$service->publish($expiringPlan);

$status = $service->status();
$expiring = $status['expiring'] ?? [];

$assert('o certificado perto do vencimento é listado', count($expiring) === 1, (string) count($expiring));
$assert('o alerta traz o domínio', ($expiring[0]['domain'] ?? '') === 'perto.exemplo.com');
$assert('o alerta traz os dias restantes', ($expiring[0]['days'] ?? 0) <= 5 && ($expiring[0]['days'] ?? 0) >= 4);
$assert('o certificado perto do vencimento é crítico', ($expiring[0]['severity'] ?? '') === 'danger');

$assert(
    'um certificado distante não entra no alerta',
    !in_array('app.exemplo.com', array_column($expiring, 'domain'), true)
);

// Os limites do alerta: dentro de 30 dias avisa, dentro de 7 dias é crítico,
// e um certificado já vencido é o pior caso.
$alerts = $service->expiringCertificates([
    [
        'domain' => 'vence.em.breve.com',
        'target' => 'app',
        'certificate' => ['expiresIn' => 20 * 86400, 'expiresAt' => '2026-01-21 00:00:00', 'issuer' => 'teste'],
    ],
    [
        'domain' => 'vence.em.breve.com',
        'target' => 'app',
        'certificate' => ['expiresIn' => 3 * 86400, 'expiresAt' => '2026-01-04 00:00:00', 'issuer' => 'teste'],
    ],
    [
        'domain' => 'ja.venceu.com',
        'target' => 'app',
        'certificate' => ['expiresIn' => -2 * 86400, 'expiresAt' => '2025-12-30 00:00:00', 'issuer' => 'teste'],
    ],
    [
        'domain' => 'longe.com',
        'target' => 'app',
        'certificate' => ['expiresIn' => 90 * 86400, 'expiresAt' => '2026-06-20 00:00:00', 'issuer' => 'teste'],
    ],
    [
        'domain' => 'sem.certificado.com',
        'target' => 'app',
        'certificate' => null,
    ],
]);

$assert('os certificados dentro do prazo são listados', count($alerts) === 3, (string) count($alerts));
$assert('um certificado com 20 dias é um aviso', ($alerts[0]['severity'] ?? '') === 'warning', json_encode($alerts[0] ?? null));
$assert('um certificado com 3 dias é crítico', ($alerts[1]['severity'] ?? '') === 'danger', json_encode($alerts[1] ?? null));
$assert('um certificado vencido é crítico', ($alerts[2]['severity'] ?? '') === 'danger', json_encode($alerts[2] ?? null));
$assert('um certificado vencido tem dias negativos', ($alerts[2]['days'] ?? 0) < 0, json_encode($alerts[2] ?? null));

$assert(
    'um site sem certificado não entra no alerta',
    !in_array('sem.certificado.com', array_column($alerts, 'domain'), true)
);

// O certificado interno do proxy vive poucas horas e é reemitido a cada
// reinício: ele não está vencendo, e o alerta sobre ele seria ruído.
$internalAlerts = $service->expiringCertificates([
    [
        'domain' => 'interno.exemplo.com',
        'target' => 'app',
        'ssl_mode' => 'internal',
        'certificate' => ['expiresIn' => 38145, 'expiresAt' => '2026-12-07 06:23:43', 'issuer' => 'Caddy Local Authority'],
    ],
]);

$assert('o certificado interno do proxy não gera alerta', $internalAlerts === [], (string) json_encode($internalAlerts));

echo "\nRenovação manual do certificado\n";

// Quem pediu a renovação fica registrado: a auditoria da conclusão é
// escrita em nome de quem disparou.
$database->execute(
    'INSERT INTO users (email, name, password_hash, role, created_at, updated_at)
     VALUES (:email, :name, :password_hash, :role, :created_at, :updated_at)',
    [
        'email' => 'renovacao@proxy.test',
        'name' => 'Renovação',
        'password_hash' => 'nao-e-uma-senha-real',
        'role' => GateService::ROLE_ADMIN,
        'created_at' => gmdate('Y-m-d H:i:s'),
        'updated_at' => gmdate('Y-m-d H:i:s'),
    ]
);

$renewalUser = $database->fetchOne('SELECT id FROM users WHERE email = ?', ['renovacao@proxy.test']);
$renewalUserId = (int) ($renewalUser['id'] ?? 0);

$renewal = $service->renew('perto.exemplo.com', $renewalUserId, '203.0.113.10');

$assert('a renovação devolve o domínio', ($renewal['domain'] ?? '') === 'perto.exemplo.com');
$assert('a renovação começa em andamento', ($renewal['status'] ?? '') === 'running');
$assert('a renovação foi pedida ao proxy', $runner->renewals === ['perto.exemplo.com'], (string) json_encode($runner->renewals));

$renewalRow = $database->fetchOne(
    'SELECT * FROM proxy_renewals WHERE domain = ? ORDER BY id DESC',
    ['perto.exemplo.com']
);

$assert('a renovação foi registrada', $renewalRow !== null);
$assert('a renovação começa em andamento', ($renewalRow['status'] ?? '') === 'running');
$assert('a renovação guarda quem pediu', (int) ($renewalRow['requested_by'] ?? 0) === $renewalUserId);
$assert('a renovação guarda o IP de quem pediu', ($renewalRow['ip_address'] ?? '') === '203.0.113.10');

$assert(
    'uma segunda renovação do mesmo domínio é recusada',
    $fails(static fn () => $service->renew('perto.exemplo.com'))
);

$assert(
    'renovar um domínio que não está publicado é recusado',
    $fails(static fn () => $service->renew('nao.existe.com'))
);

// Sem o arquivo de estado do host, a renovação continua em andamento: o
// processo em segundo plano pode ainda estar escrevendo.
$assert('a renovação em andamento não é fechada', $service->reconcileRenewals() === []);

// O host devolve o resultado: o arquivo de estado é o que o wrapper escreve.
$stateDirectory = $fixture . '/proxy/storage/state';

@mkdir($stateDirectory, 0750, true);
file_put_contents($stateDirectory . '/renew-perto.exemplo.com.state', implode("\n", [
    'domain=perto.exemplo.com',
    'status=done',
    'started_at=2026-01-01 10:00:00',
    'finished_at=2026-01-01 10:00:04',
    'expires_at=Mar  6 12:00:00 2027 GMT',
    'message=',
]));

$events = $service->reconcileRenewals();

$assert('a renovação terminada vira evento', count($events) === 1, (string) count($events));
$assert('o evento é de sucesso', ($events[0]['status'] ?? '') === 'done', json_encode($events[0] ?? null));
$assert('o evento guarda o domínio', ($events[0]['domain'] ?? '') === 'perto.exemplo.com');
$assert('o evento guarda quem pediu', ($events[0]['user_id'] ?? null) === $renewalUserId);
$assert('o evento guarda o prazo novo', ($events[0]['expires_at'] ?? '') === 'Mar  6 12:00:00 2027 GMT');

$closed = $database->fetchOne(
    'SELECT * FROM proxy_renewals WHERE domain = ? ORDER BY id DESC',
    ['perto.exemplo.com']
);

$assert('a renovação foi fechada no banco', ($closed['status'] ?? '') === 'done');

$assert('uma renovação já fechada não é auditada de novo', $service->reconcileRenewals() === []);

// A renovação que o host recusou.
file_put_contents($stateDirectory . '/renew-perto.exemplo.com.state', implode("\n", [
    'domain=perto.exemplo.com',
    'status=failed',
    'started_at=2026-01-01 11:00:00',
    'finished_at=2026-01-01 11:02:00',
    'expires_at=',
    'message=o emissor não renovou o certificado',
]));

$service->renew('perto.exemplo.com', $renewalUserId, '203.0.113.10');

$failedEvents = $service->reconcileRenewals();

$assert('a renovação recusada vira evento', count($failedEvents) === 1, (string) count($failedEvents));
$assert('o evento é de falha', ($failedEvents[0]['status'] ?? '') === 'failed');
$assert('o evento guarda o motivo', ($failedEvents[0]['message'] ?? '') === 'o emissor não renovou o certificado');

// O wrapper recusou o pedido: a renovação não chega nem a ser registrada.
$refusingRunner = new ProxyFakeRunner();
$refusingRunner->renewStatus = 1;
$refusingRunner->renewStderr = 'o certificado não foi renovado';

$refusingService = new ProxyService(
    $database,
    $caddyfile,
    $refusingRunner,
    new CertificateReader($caddyfile),
    $dns,
    new ProxyFakeIp(),
    8080,
    new RenewalStore($fixture . '/proxy/storage')
);

$assert(
    'a renovação que o wrapper recusa é recusada',
    $fails(static fn () => $refusingService->renew('perto.exemplo.com'))
);

$refused = $database->fetchOne(
    'SELECT * FROM proxy_renewals WHERE domain = ? ORDER BY id DESC',
    ['perto.exemplo.com']
);

$assert('a renovação recusada fica marcada como falha', ($refused['status'] ?? '') === 'failed');
$assert('a renovação recusada guarda o motivo', str_contains((string) ($refused['message'] ?? ''), 'não foi renovado'));

echo "\nPorta ocupada bloqueia a publicação\n";

$blockedRunner = new ProxyFakeRunner(HostState::fromWrapperOutput(
    "managed=active\nport80=externo:nginx:1234\nport443=livre\nhostproxy=nginx"
));

$blockedService = new ProxyService(
    $database,
    $caddyfile,
    $blockedRunner,
    new CertificateReader($caddyfile),
    $dns,
    new ProxyFakeIp(),
    8080
);

$blockedPlan = $blockedService->plan(['domain' => 'ocupado.exemplo.com', 'target' => 'panel']);

$assert(
    'a publicação é bloqueada com a porta ocupada',
    $fails(static fn () => $blockedService->publish($blockedPlan))
);

$assert(
    'o domínio bloqueado não foi registrado',
    $database->fetchOne('SELECT id FROM proxy_sites WHERE domain = ?', ['ocupado.exemplo.com']) === null
);

$warnings = $blockedService->warnings($blockedPlan);
$joined = implode(' | ', $warnings);

$assert('o aviso cita a porta ocupada', str_contains($joined, '80'), $joined);
$assert('o aviso cita o processo externo', str_contains($joined, 'nginx'), $joined);

echo "\nConfiguração recusa pelo proxy\n";

$failingRunner = new ProxyFakeRunner(HostState::fromWrapperOutput("managed=active\nport80=livre\nport443=livre\nhostproxy="));
$failingRunner->reloadStatus = 1;
$failingRunner->reloadStderr = "failed to load configuration: caddyfile:3: unknown directive";

$failingService = new ProxyService(
    $database,
    $caddyfile,
    $failingRunner,
    new CertificateReader($caddyfile),
    $dns,
    new ProxyFakeIp(),
    8080
);

$before = (string) file_get_contents($fixture . '/proxy/Caddyfile');

$failingPlan = $failingService->plan(['domain' => 'quebrado.exemplo.com', 'target' => 'panel']);

$assert(
    'a publicação falha quando o proxy recusa o arquivo',
    $fails(static fn () => $failingService->publish($failingPlan))
);

$after = (string) file_get_contents($fixture . '/proxy/Caddyfile');

$assert('o arquivo anterior volta', $after === $before, 'arquivo diferente do original');
$assert(
    'o domínio recusado não foi registrado',
    $database->fetchOne('SELECT id FROM proxy_sites WHERE domain = ?', ['quebrado.exemplo.com']) === null
);

echo "\nRemoção do domínio\n";

// O certificado do domínio existe no armazenamento do proxy. O Caddy
// organiza os certificados por autoridade emissora.
$certificateDirectory = $fixture . '/proxy/storage/certificates/local/app.exemplo.com';

@mkdir($certificateDirectory, 0750, true);
file_put_contents($certificateDirectory . '/app.exemplo.com.crt', 'certificado');

$service->remove('app.exemplo.com');

$assert('o domínio saiu do banco', $database->fetchOne(
    'SELECT id FROM proxy_sites WHERE domain = ?',
    ['app.exemplo.com']
) === null);

$afterRemoval = (string) file_get_contents($fixture . '/proxy/Caddyfile');

$assert('o arquivo não traz mais o site', !str_contains($afterRemoval, 'app.exemplo.com'));
$assert('o certificado é preservado', is_file($certificateDirectory . '/app.exemplo.com.crt'));

$assert(
    'remover um domínio que não existe é recusado',
    $fails(static fn () => $service->remove('nao.existe.com'))
);

echo "\nAvisos do plano\n";

$dnsWarning = new ProxyFakeDns();
$dnsWarning->records['semdns.exemplo.com'] = ['a' => ['198.51.100.7'], 'aaaa' => []];

$warnService = new ProxyService(
    $database,
    $caddyfile,
    $runner,
    new CertificateReader($caddyfile),
    $dnsWarning,
    new ProxyFakeIp(),
    8080
);

$planWarnings = $warnService->warnings(
    $warnService->plan(['domain' => 'semdns.exemplo.com', 'target' => 'panel'])
);

$warningText = implode(' | ', $planWarnings);

$assert('avisa quando o domínio não aponta para a VPS', str_contains($warningText, 'não aponta'), $warningText);

$report = $warnService->dnsReport('semdns.exemplo.com');

$assert('o relatório lista os endereços', ($report['addresses'] ?? []) === ['198.51.100.7'], json_encode($report));
$assert('o relatório diz que não aponta', ($report['points_to_public_ip'] ?? true) === false);
$assert('o relatório traz o IP público', ($report['public_ip'] ?? '') === '203.0.113.10');

echo "\nTela e API do proxy\n";

$previousEnv = [
    'PANEL_CONFIG_DIR' => getenv('PANEL_CONFIG_DIR'),
    'PANEL_DATA_DIR' => getenv('PANEL_DATA_DIR'),
    'PANEL_PUBLIC_DIR' => getenv('PANEL_PUBLIC_DIR'),
];

putenv('PANEL_CONFIG_DIR=' . $fixture . '/config');
putenv('PANEL_DATA_DIR=' . $fixture . '/data');
putenv('PANEL_PUBLIC_DIR=' . $fixture . '/public');

$apiDatabase = Database::inMemory();
$apiRunner = new ProxyFakeRunner(HostState::fromWrapperOutput("managed=active\nport80=livre\nport443=livre\nhostproxy="));

$apiCaddyfile = new ManagedCaddyfile($fixture . '/proxy/Caddyfile', $fixture . '/proxy/storage', '127.0.0.1:2020');

$apiService = new ProxyService(
    $apiDatabase,
    $apiCaddyfile,
    $apiRunner,
    new CertificateReader($apiCaddyfile),
    $dns,
    new ProxyFakeIp(),
    8080,
    new RenewalStore($fixture . '/proxy/storage')
);

// A aplicação que o wizard pode publicar.
@mkdir($fixture . '/data/apps/loja', 0750, true);
file_put_contents($fixture . '/data/apps/loja/compose.yaml', implode("\n", [
    'name: loja',
    '',
    'services:',
    '  app:',
    '    image: node:20-slim',
    '    ports:',
    '      - "8081:3000"',
    '',
]));

$application = Application::createWithDatabase($panelDir, $apiDatabase, null, $apiRunner, $apiService);

$apiDatabase->execute(
    'INSERT INTO apps (name, slug, type, status, compose_path, created_at, updated_at)
     VALUES (:name, :slug, :type, :status, :compose_path, :created_at, :updated_at)',
    ['name' => 'Loja', 'slug' => 'loja', 'type' => 'node-api', 'status' => 'online',
        'compose_path' => $fixture . '/data/apps/loja/compose.yaml',
        'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]
);

$application->auth()->createUser('admin@proxy.test', 'Administrador', 'senha-super-segura-1', GateService::ROLE_ADMIN);
$application->auth()->createUser('operador@proxy.test', 'Operador', 'senha-super-segura-2', GateService::ROLE_OPERATOR);

$client = new ProxyTestClient($application);
$client->get('/login');
$client->post('/login', [
    '_token' => (string) $client->cookie('tinypanel_csrf'),
    'email' => 'admin@proxy.test',
    'password' => 'senha-super-segura-1',
]);

$screen = $client->get('/domains');

$assert('a tela responde 200', $screen->status() === 200, 'status ' . $screen->status());
$assert('a tela tem o painel do proxy', str_contains($screen->body(), 'data-proxy-panel'));
$assert('a tela tem o wizard', str_contains($screen->body(), 'data-proxy-wizard'));
$assert('a tela tem as quatro etapas', substr_count($screen->body(), 'data-proxy-step=') === 4);
$assert('a tela tem a trilha', str_contains($screen->body(), 'data-proxy-rail'));
$assert('a tela mostra o estado do proxy', str_contains($screen->body(), 'Proxy gerenciado'));
$assert('a tela mostra as portas', str_contains($screen->body(), 'Porta 80'));

// Cartão do perfil do painel, no perfil por IP.
$assert('a tela tem o cartão do domínio do painel', str_contains($screen->body(), 'data-panel-domain'));
$assert('o cartão avisa sobre o tráfego em texto claro', str_contains($screen->body(), 'trafega em texto claro'));
$assert('o cartão mostra a URL de acesso por IP', str_contains($screen->body(), 'http://203.0.113.10:8080'));
$assert('o cartão mostra o IP público', str_contains($screen->body(), '203.0.113.10'));
$assert('o cartão mostra a origem do IP público', str_contains($screen->body(), 'consulta externa'));
$assert('o cartão oferece adicionar domínio', str_contains($screen->body(), 'data-proxy-target="panel"'));
$assert('o cartão não oferece remover sem domínio', !str_contains($screen->body(), 'Remover domínio do painel'));

$exposure = $client->get('/exposicao');

$assert('a tela de exposição responde 200', $exposure->status() === 200, 'status ' . $exposure->status());
$assert('a tela de exposição mostra a URL de acesso', str_contains($exposure->body(), 'http://203.0.113.10:8080'));
$assert('a tela de exposição avisa sobre o texto claro', str_contains($exposure->body(), 'trafega em texto claro'));

$csrf = '';

if (preg_match('/<meta name="csrf-token" content="([^"]*)"/', $screen->body(), $matches) === 1) {
    $csrf = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

$assert('a página expõe o token CSRF', $csrf !== '');

$planResponse = $client->post('/api/proxy/plan', [
    '_token' => $csrf,
    'domain' => 'app.exemplo.com',
    'target' => 'app',
    'app' => 'loja',
    'ssl_mode' => 'auto',
]);

$assert('o plano responde 200', $planResponse->status() === 200, 'status ' . $planResponse->status());
$assert('o plano devolve o domínio', str_contains($planResponse->body(), 'app.exemplo.com'));
$assert('o plano devolve o upstream', str_contains($planResponse->body(), '127.0.0.1:8081'));
$assert('o plano devolve o estado do DNS', str_contains($planResponse->body(), 'points_to_public_ip'));

$invalid = $client->post('/api/proxy/plan', [
    '_token' => $csrf,
    'domain' => 'nao é domínio',
    'target' => 'panel',
]);

$assert('plano inválido responde 422', $invalid->status() === 422, 'status ' . $invalid->status());

$withoutCsrf = $client->post('/api/proxy/plan', [
    'domain' => 'app.exemplo.com',
    'target' => 'panel',
]);

$assert('plano sem token CSRF responde 419', $withoutCsrf->status() === 419, 'status ' . $withoutCsrf->status());

$withoutReauth = $client->post('/api/proxy/publish', [
    '_token' => $csrf,
    'domain' => 'app.exemplo.com',
    'target' => 'panel',
    'ssl_mode' => 'auto',
]);

$assert('a publicação sem reautenticação responde 403', $withoutReauth->status() === 403, 'status ' . $withoutReauth->status());
$assert('a resposta pede a confirmação da senha', str_contains($withoutReauth->body(), 'reauth_required'));

$blocked = $apiDatabase->fetchOne('SELECT id FROM proxy_sites WHERE domain = ?', ['app.exemplo.com']);

$assert('a publicação bloqueada não registra o domínio', $blocked === null);

$wrongPassword = $client->post('/reauth', [
    '_token' => $csrf,
    'password' => 'senha-errada',
]);

$assert('a reautenticação com senha errada responde 401', $wrongPassword->status() === 401, 'status ' . $wrongPassword->status());

$reauth = $client->post('/reauth', [
    '_token' => $csrf,
    'password' => 'senha-super-segura-1',
]);

$assert('a reautenticação responde 200', $reauth->status() === 200, 'status ' . $reauth->status());

$publishResponse = $client->post('/api/proxy/publish', [
    '_token' => $csrf,
    'domain' => 'app.exemplo.com',
    'target' => 'panel',
    'ssl_mode' => 'auto',
]);

$assert('a publicação responde 200', $publishResponse->status() === 200, 'status ' . $publishResponse->status());
$assert('a publicação devolve o domínio', str_contains($publishResponse->body(), 'app.exemplo.com'));

$published = $apiDatabase->fetchOne('SELECT * FROM proxy_sites WHERE domain = ?', ['app.exemplo.com']);

$assert('o domínio foi publicado pela API', $published !== null);
$assert('o destino do painel foi registrado', ($published['upstream'] ?? '') === '127.0.0.1:8080');

$registry = $apiDatabase->fetchOne('SELECT * FROM panel_domains WHERE domain = ?', ['app.exemplo.com']);

$assert('o domínio foi registrado na tabela de domínios', $registry !== null);
$assert('a finalidade do domínio foi registrada', ($registry['purpose'] ?? '') === 'panel');

$audit = $apiDatabase->fetchOne(
    'SELECT * FROM audit_logs WHERE action = ? ORDER BY id DESC',
    ['proxy.site.published']
);

$assert('a publicação foi auditada', $audit !== null);
$assert('a auditoria guarda o domínio', ($audit['target'] ?? '') === 'app.exemplo.com');

// Com o domínio do painel publicado, o cartão muda para o perfil por
// domínio: URL em HTTPS, certificado e ação de remoção.
$screenWithDomain = $client->get('/domains');

$assert('o cartão mostra o domínio do painel', str_contains($screenWithDomain->body(), 'app.exemplo.com'));
$assert('o cartão mostra a URL em HTTPS', str_contains($screenWithDomain->body(), 'https://app.exemplo.com'));
$assert('o cartão avisa que o certificado está em emissão', str_contains($screenWithDomain->body(), 'certificado ainda está sendo emitido'));
$assert('o cartão oferece remover o domínio', str_contains($screenWithDomain->body(), 'Remover domínio do painel'));
$assert('o cartão não repete o aviso de texto claro', !str_contains($screenWithDomain->body(), 'trafega em texto claro'));

$exposureWithDomain = $client->get('/exposicao');

$assert('a exposição mostra o perfil por domínio', str_contains($exposureWithDomain->body(), 'Domínio (TLS)'));
$assert('a exposição mostra a URL em HTTPS', str_contains($exposureWithDomain->body(), 'https://app.exemplo.com'));

$status = $client->get('/api/proxy/status');

$assert('o estado responde 200', $status->status() === 200, 'status ' . $status->status());
$assert('o estado traz o proxy gerenciado', str_contains($status->body(), 'managed'));
$assert('o estado traz os sites', str_contains($status->body(), 'app.exemplo.com'));

// Um certificado perto do vencimento vira aviso na tela, e a renovação
// manual fica disponível na linha do domínio.
$shortDirectory = $fixture
    . '/proxy/storage/certificates/acme-v02.api.letsencrypt.org-directory/app.exemplo.com';

@mkdir($shortDirectory, 0750, true);
file_put_contents($shortDirectory . '/app.exemplo.com.crt', $makeCertificate('app.exemplo.com', 5));

$screenWithWarning = $client->get('/domains');

$assert(
    'a tela avisa sobre o certificado perto do vencimento',
    str_contains($screenWithWarning->body(), 'vence em 5 dias')
);
$assert(
    'a tela oferece renovar o certificado do domínio',
    str_contains($screenWithWarning->body(), 'data-proxy-renew="app.exemplo.com"')
);
$assert('a tela tem o aviso no nível da página', str_contains($screenWithWarning->body(), 'data-page-notice'));

// A renovação manual: o pedido termina na hora, e o resultado chega depois.
$renewResponse = $client->post('/api/proxy/renew', [
    '_token' => $csrf,
    'domain' => 'app.exemplo.com',
]);

$assert('a renovação responde 202', $renewResponse->status() === 202, 'status ' . $renewResponse->status());
$assert('a renovação é aceita', str_contains($renewResponse->body(), 'accepted'));
$assert('a renovação foi pedida ao proxy', in_array('app.exemplo.com', $apiRunner->renewals, true));

$renewalRow = $apiDatabase->fetchOne(
    'SELECT * FROM proxy_renewals WHERE domain = ? ORDER BY id DESC',
    ['app.exemplo.com']
);

$assert('a renovação foi registrada', $renewalRow !== null);
$assert('a renovação começa em andamento', ($renewalRow['status'] ?? '') === 'running');

$renewAudit = $apiDatabase->fetchOne(
    'SELECT * FROM audit_logs WHERE action = ? ORDER BY id DESC',
    ['proxy.certificate.renew.requested']
);

$assert('o pedido de renovação foi auditado', $renewAudit !== null);
$assert('a auditoria guarda o domínio', ($renewAudit['target'] ?? '') === 'app.exemplo.com');

// Enquanto a renovação corre, a linha do domínio mostra que ela está em
// andamento — e não o botão, que poderia ser acionado de novo.
$screenWhileRunning = $client->get('/domains');

$assert('a tela mostra a renovação em andamento', str_contains($screenWhileRunning->body(), 'Renovando…'));

$renewalState = $client->get('/api/proxy/renewal?domain=app.exemplo.com');

$assert('o estado da renovação responde 200', $renewalState->status() === 200, 'status ' . $renewalState->status());
$assert('o estado da renovação está em andamento', str_contains($renewalState->body(), 'running'));

$secondRenew = $client->post('/api/proxy/renew', [
    '_token' => $csrf,
    'domain' => 'app.exemplo.com',
]);

$assert('a segunda renovação é recusada', $secondRenew->status() === 422, 'status ' . $secondRenew->status());

// O host devolve o resultado da renovação: o arquivo de estado é o que o
// wrapper escreve quando o processo em segundo plano termina.
@mkdir($fixture . '/proxy/storage/state', 0750, true);
file_put_contents($fixture . '/proxy/storage/state/renew-app.exemplo.com.state', implode("\n", [
    'domain=app.exemplo.com',
    'status=done',
    'started_at=2026-01-01 10:00:00',
    'finished_at=2026-01-01 10:00:04',
    'expires_at=Mar  6 12:00:00 2027 GMT',
    'message=',
]));

$finishedRenewal = $client->get('/api/proxy/renewal?domain=app.exemplo.com');

$assert('a renovação concluída é lida', str_contains($finishedRenewal->body(), 'done'));

$renewedAudit = $apiDatabase->fetchOne(
    'SELECT * FROM audit_logs WHERE action = ? ORDER BY id DESC',
    ['proxy.certificate.renewed']
);

$assert('a conclusão da renovação foi auditada', $renewedAudit !== null);
$assert('a auditoria da conclusão guarda o domínio', ($renewedAudit['target'] ?? '') === 'app.exemplo.com');

$renewedRow = $apiDatabase->fetchOne(
    'SELECT * FROM proxy_renewals WHERE domain = ? ORDER BY id DESC',
    ['app.exemplo.com']
);

$assert('a renovação foi fechada no banco', ($renewedRow['status'] ?? '') === 'done');

// Uma segunda renovação, que o host recusa: a linha mais recente passa a
// ser a que falhou, e é ela que a tela precisa mostrar.
$secondRenewRequest = $client->post('/api/proxy/renew', [
    '_token' => $csrf,
    'domain' => 'app.exemplo.com',
]);

$assert('a segunda renovação é aceita', $secondRenewRequest->status() === 202, 'status ' . $secondRenewRequest->status());

file_put_contents($fixture . '/proxy/storage/state/renew-app.exemplo.com.state', implode("\n", [
    'domain=app.exemplo.com',
    'status=failed',
    'started_at=2026-01-01 12:00:00',
    'finished_at=2026-01-01 12:02:00',
    'expires_at=',
    'message=o emissor não renovou o certificado',
]));

$failedRenewal = $client->get('/api/proxy/renewal?domain=app.exemplo.com');

$assert('a renovação recusada é lida', str_contains($failedRenewal->body(), 'failed'));

$failedAudit = $apiDatabase->fetchOne(
    'SELECT * FROM audit_logs WHERE action = ? ORDER BY id DESC',
    ['proxy.certificate.failed']
);

$assert('a falha da renovação foi auditada', $failedAudit !== null);

// A tela mostra a renovação mais recente, e não a anterior.
$screenAfterFailure = $client->get('/domains');

$assert('a tela mostra a falha da renovação', str_contains($screenAfterFailure->body(), 'Falhou'));

$removeResponse = $client->post('/api/proxy/remove', [
    '_token' => $csrf,
    'domain' => 'app.exemplo.com',
]);

$assert('a remoção responde 200', $removeResponse->status() === 200, 'status ' . $removeResponse->status());
$assert('o domínio saiu do banco pela API', $apiDatabase->fetchOne(
    'SELECT id FROM proxy_sites WHERE domain = ?',
    ['app.exemplo.com']
) === null);

$removeAudit = $apiDatabase->fetchOne(
    'SELECT * FROM audit_logs WHERE action = ? ORDER BY id DESC',
    ['proxy.site.removed']
);

$assert('a remoção foi auditada', $removeAudit !== null);

echo "\nPermissões\n";

$operator = new ProxyTestClient($application);
$operator->get('/login');
$operator->post('/login', [
    '_token' => (string) $operator->cookie('tinypanel_csrf'),
    'email' => 'operador@proxy.test',
    'password' => 'senha-super-segura-2',
]);

$operatorScreen = $operator->get('/domains');

$assert('o operador não vê a tela de domínios', $operatorScreen->status() === 403, 'status ' . $operatorScreen->status());

// O token CSRF é o da sessão do próprio operador: o painel confere o token
// antes da permissão.
$operatorCsrf = '';

if (preg_match('/<meta name="csrf-token" content="([^"]*)"/', $operator->get('/')->body(), $matches) === 1) {
    $operatorCsrf = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

$operatorPlan = $operator->post('/api/proxy/plan', [
    '_token' => $operatorCsrf,
    'domain' => 'app.exemplo.com',
    'target' => 'panel',
]);

$assert('o operador não publica domínios', $operatorPlan->status() === 403, 'status ' . $operatorPlan->status());

echo "\nContrato do wrapper privilegiado\n";

$wrapperSource = (string) file_get_contents($panelDir . '/bin/panel-wrapper.sh');

$assert('o wrapper tem o subcomando proxy-status', str_contains($wrapperSource, 'proxy-status'));
$assert('o wrapper tem o subcomando proxy-reload', str_contains($wrapperSource, 'proxy-reload'));
$assert('o wrapper valida a configuração antes da recarga', str_contains($wrapperSource, 'caddy validate'));
$assert('o wrapper não reinicia um proxy estranho', !str_contains($wrapperSource, 'systemctl restart nginx'));
$assert('o wrapper não usa eval', !str_contains($wrapperSource, 'eval '));

$installSource = (string) file_get_contents($panelDir . '/deploy/install.sh');

$assert('o instalador instala o proxy gerenciado', str_contains($installSource, 'tinypanel-proxy.service'));
$assert('o instalador aponta o proxy para o Caddyfile do painel', str_contains($installSource, 'proxy/Caddyfile'));

// O caminho de atualização: reexecutar o instalador precisa recarregar o
// código novo, e não só gravá-lo no disco.
$assert('o instalador reinicia o serviço do painel', str_contains($installSource, 'systemctl restart tinypanel.service'));
$assert('o instalador reinicia o proxy gerenciado', str_contains($installSource, 'systemctl restart tinypanel-proxy.service'));
$assert('o instalador não deixa o painel só habilitado', !str_contains($installSource, 'systemctl enable --now tinypanel.service'));

// O proxy:init não pode escrever uma lista vazia de sites: isso tiraria do
// ar os domínios que o painel já publicou.
$cliSource = (string) file_get_contents($panelDir . '/bin/panel-cli.php');

$assert('o proxy:init não apaga os sites publicados', !str_contains($cliSource, '$caddyfile->write([])'));
$assert('o proxy:init reescreve os sites do banco', str_contains($cliSource, 'proxyService()->sites()'));

$serviceSource = (string) file_get_contents($panelDir . '/config/systemd/tinypanel-proxy.service');

$assert('o proxy gerenciado tem unidade própria', str_contains($serviceSource, 'tinypanel/proxy/Caddyfile'));
$assert('o proxy gerenciado não reinicia o serviço do painel', !str_contains($serviceSource, 'tinypanel.service'));

echo "\nEsquema do banco\n";

$assert('a migração 4 foi aplicada', $database->schemaVersion() === 4, 'versão ' . $database->schemaVersion());

$tables = $database->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'proxy_sites'");

$assert('a tabela proxy_sites existe', count($tables) === 1);

$renewalTables = $database->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'proxy_renewals'");

$assert('a tabela proxy_renewals existe', count($renewalTables) === 1);

echo "\n";

printf("  %d verificações, %d falhas\n", $checks, count($failures));

if ($failures !== []) {
    echo "\n  Falhas:\n";

    foreach ($failures as $failure) {
        printf("   - %s\n", $failure);
    }

    exit(1);
}

exit(0);

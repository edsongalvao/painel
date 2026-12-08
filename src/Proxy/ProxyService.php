<?php

declare(strict_types=1);

namespace Panel\Proxy;

use Panel\Database\Database;
use Panel\Deploy\ComposeBuilder;
use Panel\Support\Sanitizer;

/**
 * Publicação de domínios pelo proxy gerenciado.
 *
 * O serviço é o único caminho para colocar um domínio no ar, e ele mantém
 * três coisas em acordo:
 *
 * 1. **O Caddyfile do proxy.** É o único arquivo que o painel escreve para
 *    configurar o proxy, e ele fica fora do webroot. Um Caddy ou Nginx já
 *    instalado no host nunca é lido, reescrito nem reiniciado: no máximo ele
 *    é detectado, para que o painel avise que a porta 80 está ocupada.
 *
 * 2. **O banco.** A tabela `proxy_sites` registra o que o painel administrou.
 *
 * 3. **O proxy em si.** A recarga passa pelo wrapper privilegiado e só
 *    acontece depois que o arquivo novo está no disco. Se a recarga falhar,
 *    o arquivo anterior volta — o proxy nunca fica com uma configuração que o
 *    painel não conseguiu aplicar.
 *
 * Nenhum serviço existente é derrubado: uma porta 80 ou 443 ocupada por um
 * processo estranho **bloqueia** a publicação.
 */
final class ProxyService
{
    /** Estado do site: publicado, esperando o certificado. */
    public const STATUS_PENDING = ProxySite::STATUS_PENDING;

    /** Estado do site: publicado e com TLS em vigor. */
    public const STATUS_ISSUED = ProxySite::STATUS_ISSUED;

    /** Validade do cache do IP público, em segundos. */
    public const PUBLIC_IP_TTL = 300;

    /** Chave do cache do IP público na tabela de configurações. */
    private const PUBLIC_IP_SETTING = 'proxy.public_ip';

    /** Dias restantes para o painel avisar que o certificado está perto de vencer. */
    public const EXPIRY_WARNING_DAYS = 30;

    /** Dias restantes para o painel tratar o certificado como crítico. */
    public const EXPIRY_CRITICAL_DAYS = 7;

    /**
     * Quanto tempo o painel espera pelo resultado da renovação antes de
     * concluir que o processo em segundo plano morreu.
     */
    public const RENEWAL_GRACE_SECONDS = 900;

    public function __construct(
        private readonly Database $database,
        private readonly ManagedCaddyfile $caddyfile,
        private readonly ProxyRunner $runner,
        private readonly CertificateReader $certificates,
        private readonly DnsSource $dns,
        private readonly PublicIpSource $ipResolver,
        private readonly int $panelPort,
        private readonly ?RenewalStore $renewals = null,
    ) {
    }

    /**
     * Os sites publicados, na ordem de criação.
     *
     * @return list<ProxySite>
     */
    public function sites(): array
    {
        $sites = [];

        foreach ($this->database->fetchAll('SELECT * FROM proxy_sites ORDER BY id') as $row) {
            $sites[] = ProxySite::fromRow($row);
        }

        return $sites;
    }

    /**
     * O site de um domínio, quando existe.
     */
    public function site(string $domain): ?ProxySite
    {
        $row = $this->database->fetchOne('SELECT * FROM proxy_sites WHERE domain = ?', [$domain]);

        return $row === null ? null : ProxySite::fromRow($row);
    }

    /**
     * Monta o plano a partir dos dados do formulário.
     *
     * O plano é reconstruído no servidor a cada requisição: o navegador nunca
     * manda um plano pronto.
     *
     * @param array<string, mixed> $input
     *
     * @throws ProxyException
     */
    public function plan(array $input): ProxyPlan
    {
        return ProxyPlan::fromInput($input, [
            'panel_port' => $this->panelPort,
            'apps' => $this->applications(),
        ]);
    }

    /**
     * As aplicações que podem ser publicadas, com a porta que cada uma
     * publica no host.
     *
     * A porta é lida do `compose.yaml` da aplicação — o arquivo que o próprio
     * painel escreveu no deploy.
     *
     * @return array<string, array{name: string, port: int|null}>
     */
    public function applications(): array
    {
        $apps = [];

        foreach ($this->database->fetchAll('SELECT name, slug, compose_path FROM apps ORDER BY id') as $row) {
            $apps[(string) $row['slug']] = [
                'name' => (string) $row['name'],
                'port' => $this->publishedPort((string) ($row['compose_path'] ?? '')),
            ];
        }

        return $apps;
    }

    /**
     * Os avisos do plano, antes de publicar.
     *
     * Os avisos informer do que ainda atrapalha; o que **bloqueia** a
     * publicação é decidido em {@see publish()}.
     *
     * @return list<string>
     */
    public function warnings(ProxyPlan $plan): array
    {
        $warnings = [];
        $state = $this->runner->state();

        if ($state->managed === HostState::MANAGED_MISSING) {
            $warnings[] = 'O proxy gerenciado não está instalado neste host: a publicação vai falhar.';
        } elseif ($state->managed === HostState::MANAGED_UNKNOWN) {
            $warnings[] = 'Não foi possível ler o estado do proxy gerenciado: a publicação será bloqueada.';
        } elseif (!$state->managedRunning()) {
            $warnings[] = 'O proxy gerenciado está instalado, mas parado: ele será iniciado na publicação.';
        }

        $blocked = $state->blockedPort();

        if ($blocked !== null) {
            $warnings[] = 'A porta ' . $blocked['port'] . ' está ocupada por ' . $blocked['name']
                . ': a publicação será bloqueada, porque o painel não altera serviços existentes.';
        }

        if ($state->hasForeignProxy()) {
            $warnings[] = 'O host tem um proxy que o painel não administra ('
                . implode(', ', $state->hostProxies) . '): ele não será lido nem alterado.';
        }

        $dns = $this->dnsReport($plan->domain->value);

        if (!$dns['resolves']) {
            $warnings[] = 'O domínio ainda não resolve: o certificado só será emitido depois da propagação do DNS.';
        } elseif (!$dns['points_to_public_ip']) {
            $warnings[] = 'O domínio não aponta para o IP público desta VPS'
                . ($dns['public_ip'] !== null ? ' (' . $dns['public_ip'] . ')' : '')
                . '.';
        }

        return $warnings;
    }

    /**
     * O IP público da VPS.
     *
     * A descoberta é consultada a cada página, e o resultado é guardado por
     * alguns minutos: o IP público de uma VPS não muda a cada requisição, e a
     * consulta externa tem latência que não faz sentido pagar em cada
     * carregamento de tela.
     */
    public function publicIp(?string $observedIp = null): PublicIp
    {
        $cached = $this->database->fetchOne(
            'SELECT value, updated_at FROM settings WHERE key = ?',
            [self::PUBLIC_IP_SETTING]
        );

        if ($cached !== null) {
            $updatedAt = strtotime((string) ($cached['updated_at'] ?? ''));

            if ($updatedAt !== false && (time() - $updatedAt) <= self::PUBLIC_IP_TTL) {
                $value = (string) ($cached['value'] ?? '');
                $ip = filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;

                return new PublicIp($ip, $ip === null ? 'desconhecido' : 'cache');
            }
        }

        $resolved = $this->ipResolver->resolve($observedIp);

        if ($resolved->known()) {
            $this->database->execute(
                'INSERT INTO settings (key, value, updated_at) VALUES (:key, :value, :updated_at)
                 ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
                [
                    'key' => self::PUBLIC_IP_SETTING,
                    'value' => (string) $resolved->ip,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ]
            );
        }

        return $resolved;
    }

    /**
     * O site publicado com destino "painel", quando existe.
     */
    public function panelSite(): ?ProxySite
    {
        foreach ($this->sites() as $site) {
            if ($site->target === ProxySite::TARGET_PANEL) {
                return $site;
            }
        }

        return null;
    }

    /**
     * O estado do DNS do domínio frente ao IP público da VPS.
     *
     * @return array{domain: string, addresses: list<string>, resolves: bool, public_ip: string|null, public_ip_source: string, points_to_public_ip: bool}
     */
    public function dnsReport(string $domain): array
    {
        $addresses = $this->dns->resolve($domain);
        $public = $this->publicIp();

        return [
            'domain' => $domain,
            'addresses' => $this->dns->flatten($addresses),
            'resolves' => $this->dns->resolves($addresses),
            'public_ip' => $public->ip,
            'public_ip_source' => $public->source,
            'points_to_public_ip' => $public->ip !== null && $this->dns->pointsTo($addresses, $public->ip),
        ];
    }

    /**
     * Publica o domínio.
     *
     * A ordem é deliberada: o arquivo novo é gravado, o proxy o carrega, e só
     * então o domínio entra no banco. Se o proxy recusar a configuração, o
     * arquivo anterior volta e o banco continua como estava.
     *
     * @return array{site: array<string, mixed>, certificate: array{expiresAt: string, expiresIn: int, issuer: string}|null}
     *
     * @throws ProxyException
     */
    public function publish(ProxyPlan $plan): array
    {
        $domain = $plan->domain->value;

        if ($this->site($domain) !== null) {
            throw new ProxyException('O domínio "' . $domain . '" já está publicado.');
        }

        $state = $this->runner->state();

        if ($state->managed === HostState::MANAGED_MISSING) {
            throw new ProxyException('O proxy gerenciado não está instalado neste host: nada foi alterado.');
        }

        if ($state->managed === HostState::MANAGED_UNKNOWN) {
            throw new ProxyException(
                'Não foi possível ler o estado das portas 80 e 443: a publicação foi cancelada para não '
                . 'disputar a porta com outro serviço.'
            );
        }

        $blocked = $state->blockedPort();

        if ($blocked !== null) {
            throw new ProxyException(
                'A porta ' . $blocked['port'] . ' está ocupada por ' . $blocked['name']
                . ' (pid ' . $blocked['pid'] . '). O painel não altera serviços existentes.'
            );
        }

        $site = new ProxySite(
            $domain,
            $plan->target,
            $plan->upstream(),
            $plan->appSlug,
            $plan->sslMode,
        );

        $previous = $this->caddyfile->read();

        $this->caddyfile->write(array_merge($this->sites(), [$site]));

        $result = $this->runner->reload();

        if ($result['status'] !== 0) {
            $this->restore($previous);

            throw new ProxyException(
                'O proxy gerenciado recusou a nova configuração: ' . $this->scrub(
                    $result['stderr'] !== '' ? $result['stderr'] : $result['stdout']
                )
            );
        }

        $now = gmdate('Y-m-d H:i:s');

        try {
            $this->database->execute(
                'INSERT INTO proxy_sites
                    (domain, target, app_slug, upstream, ssl_mode, status, created_at, updated_at)
                 VALUES
                    (:domain, :target, :app_slug, :upstream, :ssl_mode, :status, :created_at, :updated_at)',
                [
                    'domain' => $domain,
                    'target' => $plan->target,
                    'app_slug' => $plan->appSlug,
                    'upstream' => $plan->upstream(),
                    'ssl_mode' => $plan->sslMode,
                    'status' => ProxySite::STATUS_PENDING,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        } catch (\Throwable $exception) {
            $this->restore($previous);

            throw new ProxyException('Não foi possível registrar o domínio publicado.');
        }

        // O registro do domínio também vai para a tabela de domínios do
        // painel: é de lá que as telas leem a finalidade e o estado do
        // certificado.
        $this->database->execute(
            'INSERT INTO panel_domains (domain, purpose, status, cert_expires_at, created_at, updated_at)
             VALUES (:domain, :purpose, :status, :cert_expires_at, :created_at, :updated_at)
             ON CONFLICT(domain) DO UPDATE SET
                purpose = excluded.purpose,
                status = excluded.status,
                updated_at = excluded.updated_at',
            [
                'domain' => $domain,
                'purpose' => $plan->target === ProxySite::TARGET_PANEL ? 'panel' : 'proxy',
                'status' => ProxySite::STATUS_PENDING,
                'cert_expires_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        $certificate = $this->certificates->inspect($domain);
        $status = $this->statusFor($plan->sslMode, $certificate);

        $this->database->execute(
            'UPDATE proxy_sites SET status = :status, cert_expires_at = :cert_expires_at, updated_at = :updated_at
             WHERE domain = :domain',
            [
                'status' => $status,
                'cert_expires_at' => $certificate['expiresAt'] ?? null,
                'updated_at' => $now,
                'domain' => $domain,
            ]
        );

        $site = new ProxySite(
            $domain,
            $plan->target,
            $plan->upstream(),
            $plan->appSlug,
            $plan->sslMode,
            $status,
            $certificate['expiresAt'] ?? null,
        );

        return [
            'site' => $site->toArray(),
            'certificate' => $certificate,
        ];
    }

    /**
     * Remove o domínio publicado.
     *
     * O certificado em disco é preservado: ele pertence ao domínio, não ao
     * painel. Remover a entrada do Caddyfile basta para tirar o site do ar.
     *
     * @throws ProxyException
     */
    public function remove(string $domain): void
    {
        $site = $this->site($domain);

        if ($site === null) {
            throw new ProxyException('O domínio "' . $domain . '" não está publicado.');
        }

        $remaining = array_values(array_filter(
            $this->sites(),
            static fn (ProxySite $item): bool => $item->domain !== $domain
        ));

        $previous = $this->caddyfile->read();

        $this->caddyfile->write($remaining);

        $result = $this->runner->reload();

        if ($result['status'] !== 0) {
            $this->restore($previous);

            throw new ProxyException(
                'O proxy gerenciado recusou a nova configuração: ' . $this->scrub(
                    $result['stderr'] !== '' ? $result['stderr'] : $result['stdout']
                )
            );
        }

        $this->database->execute('DELETE FROM proxy_sites WHERE domain = ?', [$domain]);
        $this->database->execute('DELETE FROM panel_domains WHERE domain = ?', [$domain]);
    }

    /**
     * Pede a renovação do certificado de um domínio publicado.
     *
     * A renovação é uma emissão: ela passa pelo wrapper, que guarda o
     * certificado anterior e só o descarta quando o novo chega.
     *
     * A operação acontece em segundo plano. O motivo é concreto: a
     * renovação reinicia o proxy gerenciado, e o reinício derruba a conexão
     * de quem está acessando o painel pelo domínio publicado — a requisição
     * que disparou a renovação morreria no meio, e o administrador veria um
     * erro mesmo com a renovação feita. Por isso o pedido termina na hora,
     * e o resultado é lido depois.
     *
     * @return array{domain: string, status: string, started_at: string}
     *
     * @throws ProxyException
     */
    public function renew(string $domain, ?int $userId = null, ?string $ip = null): array
    {
        $site = $this->site($domain);

        if ($site === null) {
            throw new ProxyException('O domínio "' . $domain . '" não está publicado.');
        }

        if (!$site->secure()) {
            throw new ProxyException('O domínio "' . $domain . '" não usa TLS: não há certificado a renovar.');
        }

        if ($this->runningRenewal($domain) !== null) {
            throw new ProxyException('Já existe uma renovação em andamento para "' . $domain . '".');
        }

        $now = gmdate('Y-m-d H:i:s');

        $this->database->execute(
            'INSERT INTO proxy_renewals
                (domain, status, requested_by, ip_address, started_at, created_at, updated_at)
             VALUES
                (:domain, :status, :requested_by, :ip_address, :started_at, :created_at, :updated_at)',
            [
                'domain' => $domain,
                'status' => RenewalState::STATUS_RUNNING,
                'requested_by' => $userId,
                'ip_address' => $ip,
                'started_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        $result = $this->runner->renew($domain);

        if ($result['status'] !== 0) {
            $message = trim($result['stderr']) !== '' ? trim($result['stderr']) : trim($result['stdout']);
            $message = $this->scrub($message);

            $this->database->execute(
                'UPDATE proxy_renewals
                    SET status = :status, finished_at = :finished_at, message = :message, updated_at = :updated_at
                  WHERE domain = :domain AND status = :running',
                [
                    'status' => RenewalState::STATUS_FAILED,
                    'finished_at' => gmdate('Y-m-d H:i:s'),
                    'message' => $message,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                    'domain' => $domain,
                    'running' => RenewalState::STATUS_RUNNING,
                ]
            );

            throw new ProxyException(
                $message === ''
                    ? 'Não foi possível renovar o certificado de "' . $domain . '".'
                    : 'Não foi possível renovar o certificado: ' . $message
            );
        }

        return [
            'domain' => $domain,
            'status' => RenewalState::STATUS_RUNNING,
            'started_at' => $now,
        ];
    }

    /**
     * A renovação em andamento de um domínio, quando existe.
     */
    public function runningRenewal(string $domain): ?array
    {
        $row = $this->database->fetchOne(
            'SELECT * FROM proxy_renewals WHERE domain = ? AND status = ? ORDER BY id DESC LIMIT 1',
            [$domain, RenewalState::STATUS_RUNNING]
        );

        return $row === null ? null : $row;
    }

    /**
     * A última renovação de um domínio.
     */
    public function renewalFor(string $domain): ?array
    {
        $row = $this->database->fetchOne(
            'SELECT * FROM proxy_renewals WHERE domain = ? ORDER BY id DESC LIMIT 1',
            [$domain]
        );

        return $row === null ? null : $row;
    }

    /**
     * As renovações conhecidas, das mais recentes para as mais antigas.
     *
     * @return list<array<string, mixed>>
     */
    public function renewals(): array
    {
        return $this->database->fetchAll('SELECT * FROM proxy_renewals ORDER BY id DESC LIMIT 50');
    }

    /**
     * O estado da renovação no host, lido do arquivo que o wrapper escreve.
     */
    public function renewalState(string $domain): ?RenewalState
    {
        if ($this->renewals === null) {
            return null;
        }

        return $this->renewals->state($domain);
    }

    /**
     * Confere as renovações em andamento e fecha as que terminaram.
     *
     * O resultado da renovação chega pelo host: o wrapper escreve um arquivo
     * de estado e o painel o lê. Esta função compara o que está no arquivo
     * com o que o painel registrou e fecha a renovação no banco.
     *
     * Ela devolve os eventos para que a auditoria seja escrita — e só uma
     * vez, porque a renovação passa de "running" para um estado final aqui.
     *
     * @return list<array{domain: string, status: string, user_id: int|null, ip_address: string|null, expires_at: string|null, message: string|null}>
     */
    public function reconcileRenewals(): array
    {
        $events = [];

        foreach ($this->database->fetchAll(
            'SELECT * FROM proxy_renewals WHERE status = ? ORDER BY id',
            [RenewalState::STATUS_RUNNING]
        ) as $row) {
            $domain = (string) $row['domain'];
            $state = $this->renewalState($domain);

            if ($state !== null && $state->running()) {
                continue;
            }

            $expiresAt = null;
            $message = null;

            if ($state === null) {
                $started = strtotime((string) $row['started_at']);

                // O processo em segundo plano pode ainda estar escrevendo o
                // arquivo: só a ausência prolongada indica que ele morreu.
                if ($started !== false && (time() - $started) < self::RENEWAL_GRACE_SECONDS) {
                    continue;
                }

                $status = RenewalState::STATUS_FAILED;
                $message = 'O proxy não devolveu o resultado da renovação.';
            } elseif ($state->succeeded()) {
                $status = RenewalState::STATUS_DONE;
                $expiresAt = $state->expiresAt;
            } else {
                $status = RenewalState::STATUS_FAILED;
                // A mensagem vem do host: ela é higienizada antes de ser
                // guardada, porque volta para a tela e para a auditoria.
                $message = $state->message !== null
                    ? Sanitizer::display($state->message)
                    : 'Não foi possível renovar o certificado.';
            }

            $now = gmdate('Y-m-d H:i:s');

            $this->database->execute(
                'UPDATE proxy_renewals
                    SET status = :status, finished_at = :finished_at, expires_at = :expires_at,
                        message = :message, updated_at = :updated_at
                  WHERE id = :id',
                [
                    'status' => $status,
                    'finished_at' => $now,
                    'expires_at' => $expiresAt,
                    'message' => $message,
                    'updated_at' => $now,
                    'id' => (int) $row['id'],
                ]
            );

            if ($status === RenewalState::STATUS_DONE) {
                $this->refreshCertificate($domain);
            }

            $events[] = [
                'domain' => $domain,
                'status' => $status,
                'user_id' => isset($row['requested_by']) && $row['requested_by'] !== null
                    ? (int) $row['requested_by']
                    : null,
                'ip_address' => isset($row['ip_address']) && $row['ip_address'] !== null
                    ? (string) $row['ip_address']
                    : null,
                'expires_at' => $expiresAt,
                'message' => $message,
            ];
        }

        return $events;
    }

    /**
     * Os certificados que estão perto de vencer.
     *
     * O Caddy renova sozinho, e continua renovando: o alerta aqui é para o
     * administrador ver que a renovação automática não está adcascando — por
     * exemplo, quando o DNS do domínio deixou de apontar para a VPS.
     *
     * @param list<array<string, mixed>> $sites
     *
     * @return list<array{domain: string, days: int, expires_at: string, severity: string}>
     */
    public function expiringCertificates(array $sites): array
    {
        $expiring = [];

        foreach ($sites as $site) {
            if ((string) ($site['target'] ?? '') === '') {
                continue;
            }

            // O certificado interno do proxy vive algumas horas e é reemitido
            // a cada reinício: ele não está vencendo, e um alerta sobre ele
            // seria ruído em cima de um alarme verdadeiro.
            if ((string) ($site['ssl_mode'] ?? '') === ProxySite::SSL_INTERNAL) {
                continue;
            }

            $certificate = $site['certificate'] ?? null;

            if (!is_array($certificate)) {
                continue;
            }

            $expiresIn = (int) ($certificate['expiresIn'] ?? 0);
            $days = (int) floor($expiresIn / 86400);

            if ($days > self::EXPIRY_WARNING_DAYS) {
                continue;
            }

            $expiring[] = [
                'domain' => (string) $site['domain'],
                'days' => $days,
                'expires_at' => (string) ($certificate['expiresAt'] ?? ''),
                'severity' => $days <= self::EXPIRY_CRITICAL_DAYS ? 'danger' : 'warning',
            ];
        }

        return $expiring;
    }
    /**
     * O retrato do proxy para a tela e para a API.
     *
     * O estado de cada site é conferido contra o certificado em disco: o Caddy
     * emite em segundo plano, e o site só passa a "publicado" quando o
     * certificado aparece. O banco é atualizado quando o estado muda.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $state = $this->runner->state();
        $sites = [];

        foreach ($this->sites() as $site) {
            $certificate = $this->certificates->inspect($site->domain);
            $current = $this->statusFor($site->sslMode, $certificate);

            if ($current !== $site->status || ($certificate['expiresAt'] ?? null) !== $site->certExpiresAt) {
                $this->storeCertificateState($site->domain, $current, $certificate['expiresAt'] ?? null);

                $site = new ProxySite(
                    $site->domain,
                    $site->target,
                    $site->upstream,
                    $site->appSlug,
                    $site->sslMode,
                    $current,
                    $certificate['expiresAt'] ?? null,
                    $site->lastError,
                );
            }

            $sites[] = $site->toArray() + [
                'certificate' => $certificate,
            ];
        }

        return [
            'managed' => $state->managed,
            'port80' => $state->port80,
            'port443' => $state->port443,
            'blocked_port' => $state->blockedPort(),
            'host_proxies' => $state->hostProxies,
            'sites' => $sites,
            'expiring' => $this->expiringCertificates($sites),
            'renewals' => $this->renewals(),
        ];
    }

    /**
     * Grava o estado do certificado de um domínio nas tabelas do painel.
     *
     * As duas tabelas guardam o mesmo dado por lados diferentes: `proxy_sites`
     * é o registro do que o painel administra, e `panel_domains` é o que as
     * telas leem.
     */
    private function storeCertificateState(string $domain, string $status, ?string $expiresAt): void
    {
        $now = gmdate('Y-m-d H:i:s');

        $this->database->execute(
            'UPDATE proxy_sites SET status = :status, cert_expires_at = :cert_expires_at, updated_at = :updated_at
             WHERE domain = :domain',
            [
                'status' => $status,
                'cert_expires_at' => $expiresAt,
                'updated_at' => $now,
                'domain' => $domain,
            ]
        );

        $this->database->execute(
            'UPDATE panel_domains SET status = :status, cert_expires_at = :cert_expires_at, updated_at = :updated_at
             WHERE domain = :domain',
            [
                'status' => $status,
                'cert_expires_at' => $expiresAt,
                'updated_at' => $now,
                'domain' => $domain,
            ]
        );
    }

    /**
     * Rele o certificado do domínio em disco e grava o prazo novo.
     *
     * É o que a página faz quando o certificado muda fora do painel — por
     * exemplo, quando a renovação em segundo plano termina.
     */
    private function refreshCertificate(string $domain): void
    {
        $site = $this->site($domain);

        if ($site === null) {
            return;
        }

        $certificate = $this->certificates->inspect($domain);

        $this->storeCertificateState($domain, $this->statusFor($site->sslMode, $certificate), $certificate['expiresAt'] ?? null);
    }

    /**
     * A porta que a aplicação publica no host.
     *
     * O `compose.yaml` é lido do caminho registrado no deploy — o arquivo que
     * o próprio painel escreveu.
     */
    private function publishedPort(string $composePath): ?int
    {        if ($composePath === '' || !is_file($composePath)) {
            return null;
        }

        $yaml = @file_get_contents($composePath);

        if ($yaml === false) {
            return null;
        }

        return ComposeBuilder::publishedPort($yaml);
    }

    /**
     * O estado do site depois da publicação.
     *
     * @param array{expiresAt: string, expiresIn: int, issuer: string}|null $certificate
     */
    private function statusFor(string $sslMode, ?array $certificate): string
    {
        if ($sslMode === ProxySite::SSL_NONE) {
            // Sem TLS não há certificado a esperar: o site já está no ar.
            return ProxySite::STATUS_ISSUED;
        }

        return $certificate === null ? ProxySite::STATUS_PENDING : ProxySite::STATUS_ISSUED;
    }

    /**
     * Devolve o Caddyfile ao estado anterior.
     *
     * O arquivo do painel é o único que o painel restaura: ele não toca em
     * nada de host.
     */
    private function restore(string $contents): void
    {
        if ($contents === '') {
            // O arquivo ainda não existia: a restauração o remove.
            @unlink($this->caddyfile->path());

            return;
        }

        $this->caddyfile->writeContents($contents);
    }

    /**
     * Reduz a saída do wrapper a uma linha que o administrador possa ler.
     *
     * A saída do proxy não tem segredo, mas cita caminho do host: o que
     * sobra é o texto sem caminho, sem escape e sem tamanho demais.
     */
    private function scrub(string $text): string
    {
        $last = '';

        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            if (trim($line) !== '') {
                $last = trim($line);
            }
        }

        if ($last === '') {
            return 'o proxy encerrou com erro.';
        }

        return mb_substr(Sanitizer::scrub($last), 0, 200);
    }
}

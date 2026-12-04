<?php

declare(strict_types=1);

namespace Panel\System;

use Panel\Security\GateService;

/**
 * Navegação do painel.
 *
 * A lista de itens é única: o mesmo conjunto alimenta a sidebar, os títulos de
 * página e o cabeçalho. Itens sem permissão para o papel atual não aparecem;
 * itens de fases futuras aparecem desabilitados com o selo correspondente.
 *
 * Quando um recurso é aberto, a sidebar troca a lista de seções pelo padrão de
 * drill-down: link de volta, card-seletor do recurso e as abas dele.
 */
final class Navigation
{
    public const RESOURCE_HOST = 'host';

    /**
     * @param list<array{id: string, label: string, href: string, icon: string, permission: ?string, badge: ?string, enabled: bool}> $items
     */
    private const GROUPS = [
        [
            'title' => 'Principal',
            'items' => [
                ['id' => 'overview', 'label' => 'Visão geral', 'href' => '/', 'icon' => 'grid', 'permission' => GateService::PERMISSION_TELEMETRY_VIEW, 'badge' => null, 'enabled' => true],
                ['id' => 'apps', 'label' => 'Aplicações', 'href' => '/apps', 'icon' => 'box', 'permission' => GateService::PERMISSION_APP_SAVE, 'badge' => null, 'enabled' => true],
                ['id' => 'databases', 'label' => 'Banco de dados', 'href' => '/databases', 'icon' => 'database', 'permission' => GateService::PERMISSION_DATABASE_MANAGE, 'badge' => null, 'enabled' => false],
                ['id' => 'domains', 'label' => 'Domínios', 'href' => '/domains', 'icon' => 'globe', 'permission' => GateService::PERMISSION_EXPOSURE_MANAGE, 'badge' => null, 'enabled' => true],
            ],
        ],
        [
            'title' => 'Infraestrutura',
            'items' => [
                ['id' => 'host', 'label' => 'Servidor', 'href' => '/host', 'icon' => 'cpu', 'permission' => GateService::PERMISSION_TELEMETRY_VIEW, 'badge' => null, 'enabled' => true],
                ['id' => 'logs', 'label' => 'Logs', 'href' => '/host/logs', 'icon' => 'terminal', 'permission' => GateService::PERMISSION_LOGS_VIEW, 'badge' => null, 'enabled' => false],
                ['id' => 'console', 'label' => 'Console', 'href' => '/host/console', 'icon' => 'command', 'permission' => GateService::PERMISSION_CONSOLE_ACCESS, 'badge' => null, 'enabled' => false],
                ['id' => 'backups', 'label' => 'Backups', 'href' => '/host/backups', 'icon' => 'archive', 'permission' => GateService::PERMISSION_MAINTENANCE_RUN, 'badge' => null, 'enabled' => false],
                ['id' => 'firewall', 'label' => 'Firewall', 'href' => '/firewall', 'icon' => 'shield', 'permission' => GateService::PERMISSION_FIREWALL_MANAGE, 'badge' => null, 'enabled' => false],
                ['id' => 'ssh', 'label' => 'Chaves SSH', 'href' => '/ssh', 'icon' => 'key', 'permission' => GateService::PERMISSION_SSH_MANAGE, 'badge' => null, 'enabled' => false],
            ],
        ],
        [
            'title' => 'Configurações',
            'items' => [
                ['id' => 'users', 'label' => 'Usuários', 'href' => '/usuarios', 'icon' => 'users', 'permission' => GateService::PERMISSION_USERS_MANAGE, 'badge' => null, 'enabled' => true],
                ['id' => 'sessions', 'label' => 'Sessões', 'href' => '/sessoes', 'icon' => 'monitor', 'permission' => GateService::PERMISSION_USERS_MANAGE, 'badge' => null, 'enabled' => true],
                ['id' => 'audit', 'label' => 'Auditoria', 'href' => '/auditoria', 'icon' => 'list', 'permission' => GateService::PERMISSION_DIAGNOSTICS_EXPORT, 'badge' => null, 'enabled' => true],
                ['id' => 'exposure', 'label' => 'Exposição', 'href' => '/exposicao', 'icon' => 'server', 'permission' => GateService::PERMISSION_EXPOSURE_MANAGE, 'badge' => null, 'enabled' => true],
            ],
        ],
    ];

    /**
     * Abas do recurso host.
     *
     * A aba de variáveis carrega a permissão de configuração: as demais são
     * de leitura e cabem ao operador.
     *
     * @var list<array{id: string, label: string, href: string, enabled: bool, permission: ?string}>
     */
    private const HOST_TABS = [
        ['id' => 'host-overview', 'label' => 'Visão geral', 'href' => '/host', 'enabled' => true, 'permission' => null],
        ['id' => 'host-metrics', 'label' => 'Métricas', 'href' => '/host/metricas', 'enabled' => true, 'permission' => null],
        ['id' => 'host-services', 'label' => 'Serviços', 'href' => '/host/servicos', 'enabled' => true, 'permission' => null],
        ['id' => 'host-logs', 'label' => 'Logs', 'href' => '/host/logs', 'enabled' => false, 'permission' => null],
        ['id' => 'host-backups', 'label' => 'Backup', 'href' => '/host/backups', 'enabled' => false, 'permission' => null],
        ['id' => 'host-variables', 'label' => 'Variáveis', 'href' => '/host/variaveis', 'enabled' => true, 'permission' => GateService::PERMISSION_SETTINGS_MANAGE],
        ['id' => 'host-files', 'label' => 'Arquivos', 'href' => '/host/arquivos', 'enabled' => false, 'permission' => null],
        ['id' => 'host-settings', 'label' => 'Configurações', 'href' => '/host/configuracoes', 'enabled' => false, 'permission' => null],
    ];

    public function __construct(
        private readonly GateService $gate,
        private readonly ?string $role,
    ) {
    }

    /**
     * @return list<array{title: string, items: list<array{id: string, label: string, href: string, icon: string, permission: ?string, badge: ?string, enabled: bool}>}>
     */
    public function groups(): array
    {
        $groups = [];

        foreach (self::GROUPS as $group) {
            $items = [];

            foreach ($group['items'] as $item) {
                if ($item['permission'] !== null && !$this->gate->allows($this->role, $item['permission'])) {
                    continue;
                }

                $items[] = $item;
            }

            if ($items !== []) {
                $groups[] = ['title' => $group['title'], 'items' => $items];
            }
        }

        return $groups;
    }

    /**
     * Abas do recurso, filtradas pela permissão do papel.
     *
     * @return list<array{id: string, label: string, href: string, enabled: bool, permission: ?string}>
     */
    public function resourceTabs(string $resource): array
    {
        if ($resource !== self::RESOURCE_HOST) {
            return [];
        }

        if (!$this->gate->allows($this->role, GateService::PERMISSION_TELEMETRY_VIEW)) {
            return [];
        }

        $tabs = [];

        foreach (self::HOST_TABS as $tab) {
            $permission = $tab['permission'] ?? null;

            if ($permission !== null && !$this->gate->allows($this->role, $permission)) {
                continue;
            }

            $tabs[] = $tab;
        }

        return $tabs;
    }

    /**
     * @return array{id: string, label: string, href: string, enabled: bool, permission: ?string}|null
     */
    public function findTab(string $resource, string $id): ?array
    {
        foreach ($this->resourceTabs($resource) as $tab) {
            if ($tab['id'] === $id) {
                return $tab;
            }
        }

        return null;
    }

    /**
     * @return array{id: string, label: string, href: string, icon: string, permission: ?string, badge: ?string, enabled: bool}|null
     */
    public function find(string $id): ?array
    {
        foreach (self::GROUPS as $group) {
            foreach ($group['items'] as $item) {
                if ($item['id'] === $id) {
                    return $item;
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        $ids = [];

        foreach (self::GROUPS as $group) {
            foreach ($group['items'] as $item) {
                $ids[] = $item['id'];
            }
        }

        return $ids;
    }
}

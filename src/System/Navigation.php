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
 */
final class Navigation
{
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
                ['id' => 'logs', 'label' => 'Logs', 'href' => '/logs', 'icon' => 'terminal', 'permission' => GateService::PERMISSION_LOGS_VIEW, 'badge' => null, 'enabled' => false],
                ['id' => 'console', 'label' => 'Console', 'href' => '/console', 'icon' => 'command', 'permission' => GateService::PERMISSION_CONSOLE_ACCESS, 'badge' => null, 'enabled' => false],
                ['id' => 'metrics', 'label' => 'Métricas', 'href' => '/metrics', 'icon' => 'activity', 'permission' => GateService::PERMISSION_TELEMETRY_VIEW, 'badge' => null, 'enabled' => false],
                ['id' => 'backups', 'label' => 'Backups', 'href' => '/backups', 'icon' => 'archive', 'permission' => GateService::PERMISSION_MAINTENANCE_RUN, 'badge' => null, 'enabled' => false],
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

<?php

declare(strict_types=1);

namespace Panel\Http;

use Panel\Auth\User;

/**
 * Telas autenticadas do painel.
 *
 * Cada tela compõe os mesmos componentes — toolbar, tabela, estado vazio,
 * painel de detalhe — described em docs/ui-reference.md.
 */
final class Pages
{
    /**
     * @param list<array{label: string, value: string, hint?: string, progress?: int}> $cards
     * @param list<array{label: string, value: string, copyable?: bool}> $details
     * @param list<array{label: string, value: string, time?: string}> $activity
     */
    public static function dashboard(User $user, array $cards, array $details, array $activity): string
    {
        // A interpolação complexa do heredoc não executa chamadas de método;
        // por isso o HTML é montado antes e apenas interpolado.
        $statusCardsHtml = self::statusCards($cards);
        $activityHtml = self::activityList($activity);
        $detailsHtml = self::detailPanel($details);

        // Atualização sob demanda: o HTMX recarrega o parcial e o SSE mantém os
        // valores ao vivo — não há polling de métricas.
        $refreshButton = '<button type="button" class="tp-icon-button" hx-get="/partials/status"'
            . ' hx-target="#tp-status-cards" hx-swap="innerHTML" hx-indicator="#tp-status-loading"'
            . ' title="Atualizar" aria-label="Atualizar">' . self::refreshIcon() . '</button>';

        return self::pageHeader(
            'Visão geral',
            'Estado do host e do painel em um só lugar.',
            [
                '<span class="tp-pill tp-pill-success"><span class="tp-status-dot"></span> Painel operacional</span>',
                '<span class="tp-code text-[11px] text-base-content/40">' . View::escape($user->email) . '</span>',
                $refreshButton,
            ]
        ) . <<<HTML
        <div class="mt-6" id="tp-status-panel">
            <span id="tp-status-loading" class="htmx-indicator loading loading-xs text-primary" aria-hidden="true"></span>
            <div class="grid gap-4 lg:grid-cols-3" id="tp-status-cards">
                {$statusCardsHtml}
            </div>
        </div>

        <div class="mt-4 grid gap-4 lg:grid-cols-5">
            <section class="tp-card lg:col-span-3">
                <header class="tp-card-header">
                    <div>
                        <h2 class="tp-card-title">Atividade recente</h2>
                        <p class="tp-card-subtitle">Últimos eventos registrados na auditoria.</p>
                    </div>
                    <a class="btn btn-ghost btn-sm" href="/auditoria">Ver tudo</a>
                </header>
                <div class="tp-card-body">
                    {$activityHtml}
                </div>
            </section>

            <section class="tp-card lg:col-span-2">
                <header class="tp-card-header">
                    <div>
                        <h2 class="tp-card-title">Detalhes</h2>
                        <p class="tp-card-subtitle">Ambiente em execução.</p>
                    </div>
                </header>
                <div class="tp-card-body">
                    {$detailsHtml}
                </div>
            </section>
        </div>
        HTML;
    }

    /**
     * Cards de status.
     *
     * Quando o card informa a métrica que representa, ele recebe seletores
     * estáveis para que o stream SSE atualize o valor sem recarregar a página.
     *
     * @param list<array{label: string, value: string, hint?: string, progress?: int, metric?: string}> $cards
     */
    public static function statusCards(array $cards): string
    {
        $html = '';

        foreach ($cards as $card) {
            $progress = '';

            if (isset($card['progress'])) {
                $progress = '<progress class="tp-progress mt-3" value="' . (int) $card['progress']
                    . '" max="100" aria-label="' . View::escape($card['label']) . '" data-metric-progress></progress>';
            }

            $hint = isset($card['hint'])
                ? '<p class="mt-1 text-[12px] text-base-content/50" data-metric-hint>' . View::escape($card['hint']) . '</p>'
                : '';

            $attributes = isset($card['metric'])
                ? ' data-metric-card="' . View::escape($card['metric']) . '"'
                : '';

            $html .= '<div class="tp-card tp-card-body"' . $attributes . '>'
                . '<p class="text-[11px] font-semibold uppercase tracking-wider text-base-content/50">'
                . View::escape($card['label']) . '</p>'
                . '<p class="tp-metric-value mt-1" data-metric-value>' . View::escape($card['value']) . '</p>'
                . $hint
                . $progress
                . '</div>';
        }

        return $html;
    }

    /**
     * @param list<array{label: string, value: string, copyable?: bool}> $details
     */
    public static function detailPanel(array $details): string
    {
        $html = '<div class="tp-detail">';

        foreach ($details as $detail) {
            $value = View::escape($detail['value']);

            if (($detail['copyable'] ?? false) === true) {
                $value = '<span class="inline-flex items-center gap-1.5">' . $value
                    . '<button type="button" class="tp-icon-button" data-copy="' . View::escape($detail['value'])
                    . '" data-copy-label="Copiado" title="Copiar" aria-label="Copiar">'
                    . View::icon('copy', 'size-4') . '</button></span>';
            }

            $html .= '<div class="tp-detail-row"><span class="tp-detail-label">'
                . View::escape($detail['label']) . '</span><span class="tp-code">' . $value . '</span></div>';
        }

        return $html . '</div>';
    }

    /**
     * @param list<array{label: string, value: string, time?: string}> $activity
     */
    public static function activityList(array $activity): string
    {
        if ($activity === []) {
            return self::emptyState(
                'list',
                'Nenhuma atividade registrada',
                'Os eventos de auditoria aparecem aqui assim que o painel começar a ser usado.',
                []
            );
        }

        $html = '<ul class="divide-y divide-base-300">';

        foreach ($activity as $entry) {
            $time = isset($entry['time'])
                ? '<span class="tp-code text-[11px] text-base-content/40">' . View::escape($entry['time']) . '</span>'
                : '';

            $html .= '<li class="flex items-center justify-between gap-3 py-2.5 text-[13px]">'
                . '<span class="flex min-w-0 items-center gap-2">'
                . '<span class="tp-status-dot shrink-0"></span>'
                . '<span class="truncate">' . View::escape($entry['label']) . '</span></span>'
                . $time . '</li>';
        }

        return $html . '</ul>';
    }

    /**
     * @param list<string> $filters
     */
    public static function toolbar(string $searchPlaceholder, array $filters = [], string $primaryAction = ''): string
    {
        $chips = '';

        foreach ($filters as $filter) {
            $chips .= '<button type="button" class="tp-chip" data-filter="' . View::escape($filter) . '">'
                . View::escape($filter) . '</button>';
        }

        $action = $primaryAction === ''
            ? ''
            : '<button type="button" class="btn btn-sm bg-base-content text-base-100 hover:bg-base-content/90">'
                . View::icon('plus', 'size-4') . View::escape($primaryAction) . '</button>';

        $searchIcon = self::searchIcon();
        $refreshIcon = self::refreshIcon();

        return <<<HTML
        <div class="tp-toolbar">
            <div class="flex min-w-0 flex-1 flex-wrap items-center gap-2">
                <label class="relative min-w-0 flex-1 sm:max-w-sm">
                    <span class="sr-only">Buscar</span>
                    <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center opacity-50">{$searchIcon}</span>
                    <input type="search" class="tp-search pl-9" placeholder="{$searchPlaceholder}" data-search />
                </label>
                {$chips}
            </div>
            <div class="flex items-center gap-2">
                <button type="button" class="tp-icon-button" title="Atualizar" aria-label="Atualizar">{$refreshIcon}</button>
                {$action}
            </div>
        </div>
        HTML;
    }

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    public static function table(array $headers, array $rows): string
    {
        if ($rows === []) {
            return '';
        }

        $html = '<div class="overflow-x-auto"><table class="tp-table"><thead><tr>';

        foreach ($headers as $header) {
            $html .= '<th>' . View::escape($header) . '</th>';
        }

        $html .= '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $html .= '<tr>';

            foreach ($row as $cell) {
                $html .= '<td>' . $cell . '</td>';
            }

            $html .= '</tr>';
        }

        return $html . '</tbody></table></div>';
    }

    /**
     * @param list<string> $tags
     */
    public static function emptyState(string $icon, string $title, string $description, array $tags = [], string $cta = ''): string
    {
        $tagsHtml = '';

        foreach ($tags as $tag) {
            $tagsHtml .= '<span class="rounded-full border border-base-300 bg-base-200 px-2.5 py-1 text-[12px] text-base-content/70">'
                . View::escape($tag) . '</span>';
        }

        $ctaHtml = $cta === '' ? '' : '<p class="mt-1 text-[13px] text-base-content/60">' . View::escape($cta) . '</p>';

        $iconHtml = self::iconMarkup($icon);
        $safeTitle = self::escapeText($title);
        $safeDescription = self::escapeText($description);

        return <<<HTML
        <div class="tp-empty">
            <span class="tp-empty-icon">{$iconHtml}</span>
            <p class="text-sm font-semibold">{$safeTitle}</p>
            <p class="max-w-md text-[13px] text-base-content/60">{$safeDescription}</p>
            <div class="flex flex-wrap justify-center gap-2">{$tagsHtml}</div>
            {$ctaHtml}
        </div>
        HTML;
    }

    /**
     * @param list<string> $rows
     */
    public static function alert(string $message, string $kind = 'info'): string
    {
        $icon = $kind === 'danger' ? 'warning' : 'info';
        $class = $kind === 'danger' ? 'tp-alert tp-alert-danger' : 'tp-alert';

        return '<div class="' . $class . '" role="alert">' . self::iconMarkup($icon)
            . '<span>' . View::escape($message) . '</span></div>';
    }

    public static function dangerZone(string $title, string $description, string $action): string
    {
        $safeTitle = self::escapeText($title);
        $safeDescription = self::escapeText($description);
        $safeAction = self::escapeText($action);

        return <<<HTML
        <section class="tp-danger-zone">
            <header class="tp-card-header border-red-500/30">
                <div>
                    <h2 class="tp-card-title text-red-600 dark:text-red-400">{$safeTitle}</h2>
                    <p class="tp-card-subtitle">{$safeDescription}</p>
                </div>
            </header>
            <div class="tp-card-body flex justify-end">
                <button type="button" class="btn btn-outline btn-sm btn-error">{$safeAction}</button>
            </div>
        </section>
        HTML;
    }

    /**
     * @param list<string> $labels
     */
    public static function pageHeader(string $title, string $subtitle = '', array $labels = []): string
    {
        $tags = '';

        foreach ($labels as $label) {
            $tags .= '<span class="mr-2 inline-block">' . $label . '</span>';
        }

        $subtitleHtml = $subtitle === ''
            ? ''
            : '<p class="tp-card-subtitle">' . View::escape($subtitle) . '</p>';

        return '<header class="flex flex-wrap items-start justify-between gap-3">'
            . '<div><h1 class="text-xl font-semibold tracking-tight">' . View::escape($title) . '</h1>'
            . $subtitleHtml . '</div><div>' . $tags . '</div></header>';
    }

    /**
     * Cabeçalho de recurso: avatar, nome, status, metadados e ações.
     *
     * @param array{name: string, kind: string, avatar: string, status: string, statusTone: string, uptime: string, meta: list<array{label: string, value: string}>, actions: list<array{label: string, href?: string, icon?: string, primary?: bool}>} $resource
     */
    public static function resourceHeader(array $resource): string
    {
        $name = self::escapeText($resource['name']);
        $kind = self::escapeText($resource['kind']);
        $avatar = self::escapeText($resource['avatar']);
        $status = self::escapeText($resource['status']);
        $uptime = self::escapeText($resource['uptime']);
        $tone = self::escapeText($resource['statusTone']);

        $html = '<header class="tp-resource-header">';
        $html .= '<span class="tp-avatar size-12 rounded-xl text-sm">' . $avatar . '</span>';
        $html .= '<div class="min-w-0 flex-1">';
        $html .= '<div class="flex flex-wrap items-center gap-2">';
        $html .= '<h1 class="truncate text-xl font-semibold tracking-tight">' . $name . '</h1>';
        $html .= '<span class="tp-pill tp-pill-' . $tone . '"><span class="tp-status-dot"></span> ' . $status . '</span>';
        $html .= '</div>';
        $html .= '<p class="tp-card-subtitle">' . $kind . ' · ' . $uptime . '</p>';
        $html .= '</div>';

        $actions = '';

        foreach ($resource['actions'] as $action) {
            $classes = 'btn btn-sm ' . (($action['primary'] ?? false) === true
                ? 'bg-base-content text-base-100 hover:bg-base-content/90'
                : 'btn-outline');

            $icon = isset($action['icon']) ? View::icon((string) $action['icon'], 'size-4') : '';
            $label = self::escapeText($action['label']);

            if (isset($action['href'])) {
                $actions .= '<a class="' . $classes . '" href="' . self::escapeText($action['href']) . '">'
                    . $icon . $label . '</a>';

                continue;
            }

            $actions .= '<button type="button" class="' . $classes . '">' . $icon . $label . '</button>';
        }

        if ($actions !== '') {
            $html .= '<div class="flex flex-wrap items-center gap-2">' . $actions . '</div>';
        }

        $html .= '</header>';

        $meta = '';

        foreach ($resource['meta'] as $entry) {
            $meta .= '<div class="tp-detail-row"><span class="tp-detail-label">'
                . self::escapeText($entry['label']) . '</span><span class="tp-code">'
                . self::escapeText($entry['value']) . '</span></div>';
        }

        if ($meta !== '') {
            $html .= '<div class="tp-detail mt-4">' . $meta . '</div>';
        }

        return $html;
    }

    /**
     * Barra de abas do recurso, no rodapé da tela de detalhe.
     *
     * @param list<array{id: string, label: string, href: string, enabled: bool}> $tabs
     */
    public static function tabBar(array $tabs, string $activeId): string
    {
        $html = '<nav class="tp-tabbar" aria-label="Abas do recurso">';

        foreach ($tabs as $tab) {
            $isActive = $tab['id'] === $activeId;

            if (($tab['enabled'] ?? false) !== true) {
                $html .= '<span class="tp-tab is-disabled" aria-disabled="true">'
                    . self::escapeText($tab['label'])
                    . '<span class="tp-nav-badge">EM BREVE</span>'
                    . '</span>';

                continue;
            }

            $html .= '<a class="tp-tab' . ($isActive ? ' is-active' : '') . '" href="'
                . self::escapeText($tab['href']) . '"'
                . ($isActive ? ' aria-current="page"' : '') . '>'
                . self::escapeText($tab['label']) . '</a>';
        }

        return $html . '</nav>';
    }

    /**
     * Lista de serviços monitorados com o estado de cada um.
     *
     * @param list<array{name: string, label: string, status: string, detail: string}> $services
     */
    public static function serviceList(array $services): string
    {
        $html = '<div class="divide-y divide-base-300">';

        foreach ($services as $service) {
            $html .= '<div class="flex flex-wrap items-center justify-between gap-3 py-3">';
            $html .= '<div class="min-w-0">';
            $html .= '<p class="text-[13px] font-medium">' . self::escapeText($service['label']) . '</p>';
            $html .= '<p class="tp-card-subtitle">' . self::escapeText($service['detail']) . '</p>';
            $html .= '</div>';
            $html .= self::servicePill($service['status']);
            $html .= '</div>';
        }

        return $html . '</div>';
    }

    /**
     * Gráfico compacto do histórico, desenhado em SVG.
     *
     * @param list<array<string, mixed>> $samples
     */
    public static function historyChart(string $metric, array $samples, string $label): string
    {
        if ($samples === []) {
            return '<div class="tp-empty"><span class="tp-empty-icon">' . self::iconMarkup('activity') . '</span>'
                . '<p class="text-sm font-semibold">Sem amostras ainda</p>'
                . '<p class="max-w-md text-[13px] text-base-content/60">O histórico começa a ser registrado assim que o painel coleta a primeira métrica.</p>'
                . '</div>';
        }

        $width = 600;
        $height = 120;
        $padding = 4;
        $count = count($samples);
        $step = $count > 1 ? ($width - ($padding * 2)) / ($count - 1) : 0;

        $points = [];
        $last = 0.0;

        foreach ($samples as $index => $sample) {
            $value = max(0.0, min(100.0, (float) ($sample[$metric] ?? 0)));
            $last = $value;
            $x = $padding + ($step * $index);
            $y = $height - $padding - (($value / 100) * ($height - ($padding * 2)));
            $points[] = round($x, 2) . ',' . round($y, 2);
        }

        $polyline = implode(' ', $points);
        $area = $padding . ',' . ($height - $padding) . ' ' . $polyline . ' ' . round($padding + ($step * ($count - 1)), 2) . ',' . ($height - $padding);

        $html = '<figure class="tp-chart">';
        $html .= '<figcaption class="flex items-baseline justify-between gap-3">';
        $html .= '<span class="text-[13px] font-medium">' . self::escapeText($label) . '</span>';
        $html .= '<span class="tp-code text-base-content/60">' . number_format($last, 1, ',', '.') . '% · '
            . $count . ' amostras</span>';
        $html .= '</figcaption>';
        $html .= '<svg class="tp-chart-canvas" viewBox="0 0 ' . $width . ' ' . $height . '" preserveAspectRatio="none" role="img" aria-label="Histórico de ' . self::escapeText($label) . '">';
        $html .= '<polygon class="tp-chart-area" points="' . $area . '" />';
        $html .= '<polyline class="tp-chart-line" points="' . $polyline . '" />';
        $html .= '</svg>';
        $html .= '</figure>';

        return $html;
    }

    /**
     * Faixas de alerta do host, com o threshold já aplicado.
     *
     * @param list<array{metric: string, level: string, message: string}> $alerts
     */
    public static function alertList(array $alerts): string
    {
        if ($alerts === []) {
            return '';
        }

        $html = '<div class="space-y-2">';

        foreach ($alerts as $alert) {
            $class = ($alert['level'] ?? 'warning') === 'danger' ? 'tp-alert tp-alert-danger' : 'tp-alert tp-alert-warning';

            $html .= '<div class="' . $class . '" role="alert">' . View::icon('warning', 'size-4')
                . '<span>' . self::escapeText($alert['message']) . '</span></div>';
        }

        return $html . '</div>';
    }

    private static function servicePill(string $status): string
    {
        $tone = match ($status) {
            'ok' => 'tp-pill-success',
            'warn' => 'tp-pill-warning',
            'off' => 'tp-pill-danger',
            default => 'tp-pill-muted',
        };

        $label = match ($status) {
            'ok' => 'Operacional',
            'warn' => 'Atenção',
            'off' => 'Inativo',
            default => 'Desconhecido',
        };

        return '<span class="tp-pill ' . $tone . '">' . $label . '</span>';
    }

    private static function searchIcon(): string
    {
        return '<svg class="size-4" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true">'
            . '<path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z" /></svg>';
    }

    private static function refreshIcon(): string
    {
        return '<svg class="size-4" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true">'
            . '<path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99" /></svg>';
    }

    private static function iconMarkup(string $icon): string
    {
        return View::icon($icon, 'size-7');
    }

    private static function escapeText(string $value): string
    {
        return View::escape($value);
    }
}

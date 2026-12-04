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

        return self::pageHeader(
            'Visão geral',
            'Estado do host e do painel em um só lugar.',
            [
                '<span class="tp-pill tp-pill-success"><span class="tp-status-dot"></span> Painel operacional</span>',
                '<span class="tp-code text-[11px] text-base-content/40">' . View::escape($user->email) . '</span>',
            ]
        ) . <<<HTML
        <div class="mt-6" id="tp-status-panel">
            <span id="tp-status-loading" class="htmx-indicator loading loading-xs text-primary" aria-hidden="true"></span>
            <div class="grid gap-4 lg:grid-cols-3" id="tp-status-cards" hx-get="/partials/status" hx-trigger="load, every 15s" hx-swap="innerHTML" hx-indicator="#tp-status-loading">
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
     * @param list<array{label: string, value: string, hint?: string, progress?: int}> $cards
     */
    public static function statusCards(array $cards): string
    {
        $html = '';

        foreach ($cards as $card) {
            $progress = '';

            if (isset($card['progress'])) {
                $progress = '<div class="tp-progress mt-3" role="progressbar" aria-valuenow="' . (int) $card['progress']
                    . '" aria-valuemin="0" aria-valuemax="100"></div>';
            }

            $hint = isset($card['hint'])
                ? '<p class="mt-1 text-[12px] text-base-content/50">' . View::escape($card['hint']) . '</p>'
                : '';

            $html .= '<div class="tp-card tp-card-body">'
                . '<p class="text-[11px] font-semibold uppercase tracking-wider text-base-content/50">'
                . View::escape($card['label']) . '</p>'
                . '<p class="tp-metric-value mt-1">' . View::escape($card['value']) . '</p>'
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

<?php

declare(strict_types=1);

namespace Panel\Http;

use Panel\Auth\User;

/**
 * Renderização das telas do painel.
 *
 * Tokens, anatomia do shell e padrões de tela seguem docs/ui-reference.md.
 * A navegação parcial usa HTMX e os estados locais usam Alpine.js; ambos são
 * servidos localmente, sem CDN.
 */
final class View
{
    /** @var array<string, string> */
    private const ICONS = [
        'grid' => 'M3.75 6A2.25 2.25 0 016 3.75h2.25A2.25 2.25 0 0110.5 6v2.25a2.25 2.25 0 01-2.25 2.25H6a2.25 2.25 0 01-2.25-2.25V6zM3.75 15.75A2.25 2.25 0 016 13.5h2.25a2.25 2.25 0 012.25 2.25V18a2.25 2.25 0 01-2.25 2.25H6A2.25 2.25 0 013.75 18v-2.25zM13.5 6a2.25 2.25 0 012.25-2.25H18A2.25 2.25 0 0120.25 6v2.25A2.25 2.25 0 0118 10.5h-2.25a2.25 2.25 0 01-2.25-2.25V6zM13.5 15.75a2.25 2.25 0 012.25-2.25H18a2.25 2.25 0 012.25 2.25V18A2.25 2.25 0 0118 20.25h-2.25A2.25 2.25 0 0113.5 18v-2.25z',
        'box' => 'M20.25 7.5l-.625 10.632a2.25 2.25 0 01-2.247 2.118H6.622a2.25 2.25 0 01-2.247-2.118L3.75 7.5m8.25 3v6.75m0 0l-3-3m3 3l3-3M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125z',
        'database' => 'M20.25 6.375c0 2.278-3.694 4.125-8.25 4.125S3.75 8.653 3.75 6.375m16.5 0c0-2.278-3.694-4.125-8.25-4.125S3.75 4.097 3.75 6.375m16.5 0v11.25c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125V6.375m16.5 0v3.75m-16.5-3.75v3.75m16.5 0v3.75C20.25 16.153 16.556 18 12 18s-8.25-1.847-8.25-4.125v-3.75',
        'globe' => 'M12 21a9 9 0 100-18 9 9 0 000 18zm0 0a8.949 8.949 0 004.951-1.488A3.987 3.987 0 0013 16h-2a3.987 3.987 0 00-3.951 3.512A8.949 8.949 0 0012 21zm3-11a3 3 0 11-6 0 3 3 0 016 0z',
        'terminal' => 'M9.75 17L16.5 12 9.75 7m4.5-2.25L21 12l-6.75 7.25',
        'command' => 'M6 12L3.269 3.125A59.769 59.769 0 0121.485 12 59.77 59.77 0 013.27 20.875L5.999 12zm0 0h7.5',
        'activity' => 'M3.75 12h4.5l2.25-6 3 12 2.25-6h4.5',
        'archive' => 'M20.25 7.5l-.625 10.632a2.25 2.25 0 01-2.247 2.118H6.622a2.25 2.25 0 01-2.247-2.118L3.75 7.5M10 11.25h4M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125z',
        'shield' => 'M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z',
        'key' => 'M15.75 5.25a3 3 0 013 3m3 0a6 6 0 01-7.029 5.912c-.563-.097-1.159.026-1.563.43L10.5 17.25H8.25v2.25H6v2.25H2.25v-2.818c0-.597.237-1.17.659-1.591l6.499-6.499c.404-.404.527-1 .43-1.563A6 6 0 1121.75 8.25z',
        'users' => 'M15 19.128a9.38 9.38 0 002.625.372 9.337 9.337 0 004.121-.952 4.125 4.125 0 00-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 018.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0111.964-3.07M12 6.375a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zm8.25 2.25a2.625 2.625 0 11-5.25 0 2.625 2.625 0 015.25 0z',
        'monitor' => 'M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0118 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25M9 7.25h6',
        'list' => 'M8.25 6.75h12M8.25 12h12m-12 5.25h12M3.75 6.75h.007v.008H3.75V6.75zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM3.75 12h.007v.008H3.75V12zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm-.375 5.25h.007v.008H3.75v-.008zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z',
        'server' => 'M21.75 17.25v-.228a4.5 4.5 0 00-.12-1.03l-2.268-9.64a3.375 3.375 0 00-3.285-2.602H7.923a3.375 3.375 0 00-3.285 2.602l-2.268 9.64a4.5 4.5 0 00-.12 1.03v.228m19.5 0a3 3 0 01-3 3H5.25a3 3 0 01-3-3m19.5 0a3 3 0 00-3 3H5.25a3 3 0 00-3-3m16.5 0h.008v.008h-.008v-.008zm-3 0h.008v.008h-.008v-.008z',
        'menu' => 'M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5',
        'cpu' => 'M9 3.75v-.75m6 0v.75M9 20.25v.75m6 0v-.75M3.75 9H3m18 0h-.75M3.75 15H3m18 0h-.75M6.75 3.75h10.5A2.25 2.25 0 0119.5 6v10.5a2.25 2.25 0 01-2.25 2.25H6.75A2.25 2.25 0 014.5 16.5V6A2.25 2.25 0 016.75 3.75zm3 6h4.5v4.5h-4.5z',
        'sun' => 'M12 3v2.25m6.364.386l-1.591 1.591M21 12h-2.25m-.386 6.364l-1.591-1.591M12 18.75V21m-4.773-4.227l-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0z',
        'moon' => 'M21.752 15.002A9.72 9.72 0 0118 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 003 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 009.002-5.998z',
        'search' => 'M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z',
        'plus' => 'M12 4.5v15m7.5-7.5h-15',
        'refresh' => 'M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99',
        'copy' => 'M15.75 17.25v3.375c0 .621-.504 1.125-1.125 1.125h-9.75a1.125 1.125 0 01-1.125-1.125V7.875c0-.621.504-1.125 1.125-1.125H6.75a9.06 9.06 0 011.5.124m7.5 10.376h3.375c.621 0 1.125-.504 1.125-1.125V11.25c0-4.46-3.243-8.161-7.5-8.876a9.06 9.06 0 00-1.5-.124H9.375c-.621 0-1.125.504-1.125 1.125v3.5m7.5 10.375H9.375a1.125 1.125 0 01-1.125-1.125v-9.25m0 0h1.5a5.25 5.25 0 019.75 2.25V15',
        'chevron' => 'M8.25 4.5l7.5 7.5-7.5 7.5',
        'close' => 'M6 18L18 6M6 6l12 12',
        'info' => 'M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z',
        'warning' => 'M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z',
        'check' => 'M4.5 12.75l6 6 9-13.5',
        'external' => 'M13.5 6H5.25A2.25 2.25 0 003 8.25v10.5A2.25 2.25 0 005.25 21h10.5A2.25 2.25 0 0018 18.75V10.5m-10.5 6L21 3m0 0h-5.25M21 3v5.25',
        'eye' => 'M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.964-7.178z',
        'eye-off' => 'M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.451 10.451 0 0112 4.5c4.756 0 8.773 3.162 10.065 7.498a10.522 10.522 0 01-4.293 5.774M6.228 6.228L3 3m3.228 3.228l3.65 3.65m7.894 7.894L21 21',
        'trash' => 'M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0',
        'braces' => 'M17.25 6.75L22.5 12l-5.25 5.25m-10.5 0L1.5 12l5.25-5.25m7.5-3-4.5 16.5',
    ];

    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function icon(string $name, string $class = 'tp-nav-icon'): string
    {
        $path = self::ICONS[$name] ?? self::ICONS['grid'];

        return sprintf(
            '<svg class="%s" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true">'
            . '<path stroke-linecap="round" stroke-linejoin="round" d="%s" /></svg>',
            self::escape($class),
            $path
        );
    }

    /**
     * @param array{user?: User|null, groups?: list<array<string, mixed>>, breadcrumb?: list<array{label: string, href?: string}>, activeId?: ?string, csrf?: string, version?: string, runtime?: string, host?: string, hostSpec?: string, resource?: array<string, mixed>|null} $context
     */
    public static function layout(string $title, string $content, array $context = []): string
    {
        $safeTitle = self::escape($title);
        $user = $context['user'] ?? null;
        $csrf = self::escape($context['csrf'] ?? '');
        $groups = $context['groups'] ?? [];
        $breadcrumb = $context['breadcrumb'] ?? [];
        $activeId = $context['activeId'] ?? null;
        $version = self::escape($context['version'] ?? 'dev');
        $runtime = self::escape($context['runtime'] ?? 'frankenphp');
        $host = self::escape($context['host'] ?? 'localhost');
        $hostSpec = self::escape($context['hostSpec'] ?? '');
        $resource = $context['resource'] ?? null;

        // A interpolação complexa do heredoc não executa chamadas de método;
        // por isso o HTML é montado antes e apenas interpolado.
        $navigationHtml = $resource === null
            ? self::renderNavigation($groups, $activeId)
            : self::renderResourceNavigation($resource);
        $breadcrumbHtml = self::renderBreadcrumb($breadcrumb);
        $initials = self::initials($user);
        $userName = self::userName($user);
        $userRole = self::userRole($user);

        return <<<HTML
        <!DOCTYPE html>
        <html lang="pt-BR" data-theme="tinypanel" class="dark">
        <head>
            <meta charset="UTF-8" />
            <meta name="viewport" content="width=device-width, initial-scale=1.0" />
            <title>{$safeTitle} · TinyPanel</title>
            <link rel="stylesheet" href="/assets/app.css" />
            <link rel="preload" href="/assets/fonts/inter-latin.woff2" as="font" type="font/woff2" crossorigin />
            <link rel="preload" href="/assets/fonts/jetbrains-mono-latin.woff2" as="font" type="font/woff2" crossorigin />
            <link rel="icon" href="/assets/favicon.svg" type="image/svg+xml" />
            <meta name="csrf-token" content="{$csrf}" />
            <script src="/assets/app.js" defer></script>
            <script src="/assets/alpine.min.js" defer></script>
            <script src="/assets/htmx.min.js" defer></script>
        </head>
        <body class="bg-base-200 font-sans text-base-content antialiased">
            <div class="tp-shell" x-data="{ open: false }">
                <div class="tp-backdrop" x-bind:class="open ? 'is-open' : ''" x-cloak></div>

                <aside class="tp-sidebar" x-bind:class="open ? 'is-open' : ''" aria-label="Navegação principal">
                    <div>
                        <div class="flex items-center justify-between gap-2 border-b border-base-300 p-4">
                            <div class="tp-brand">
                                <span class="tp-brand-mark">T</span>
                                <span class="min-w-0">
                                    <span class="flex items-center gap-1.5">
                                        <span class="truncate text-sm font-bold tracking-tight">TINYPANEL</span>
                                        <span class="tp-plan-badge">{$version}</span>
                                    </span>
                                    <span class="tp-context">{$host}{$hostSpec}</span>
                                </span>
                            </div>
                            <button type="button" class="tp-icon-button lg:hidden" x-on:click="open = false" aria-label="Fechar menu">
                                <svg class="size-5" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                            </button>
                        </div>

                        <div class="px-4 pt-3 pb-1">
                            <div class="tp-status-pill">
                                <span class="flex items-center gap-2">
                                    <span class="tp-status-dot animate-pulse"></span>
                                    Tudo operacional
                                </span>
                                <span class="tp-code opacity-80">{$runtime}</span>
                            </div>
                        </div>

                        <nav class="space-y-5 p-3" aria-label="Seções">
                            {$navigationHtml}
                        </nav>
                    </div>

                    <div class="border-t border-base-300 bg-base-200/60 p-3">
                        <div class="flex items-center gap-3 rounded-xl p-2">
                            <span class="tp-avatar size-9 rounded-full text-xs">{$initials}</span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-xs font-semibold">{$userName}</span>
                                <span class="block truncate text-[11px] text-base-content/50">{$userRole}</span>
                            </span>
                            <span class="tp-code text-[11px] text-base-content/40" title="Documentação">v{$version}</span>
                        </div>
                    </div>
                </aside>

                <div class="flex min-w-0 flex-1 flex-col">
                    <header class="tp-topbar">
                        <div class="flex min-w-0 items-center gap-3">
                            <button type="button" class="tp-icon-button lg:hidden" x-on:click="open = true" aria-label="Abrir menu">
                                <svg class="size-5" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" /></svg>
                            </button>
                            <nav class="tp-breadcrumb" aria-label="Trilha de navegação">
                                {$breadcrumbHtml}
                            </nav>
                        </div>

                        <div class="flex items-center gap-2">
                            <span class="tp-live tp-pill tp-pill-muted" data-live-indicator>Reconectando</span>
                            <button type="button" class="tp-icon-button" data-theme-toggle title="Alternar tema" aria-label="Alternar tema">
                                <svg class="size-5 dark:hidden" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2.25m6.364.386l-1.591 1.591M21 12h-2.25m-.386 6.364l-1.591-1.591M12 18.75V21m-4.773-4.227l-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0z" /></svg>
                                <svg class="hidden size-5 dark:block" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.72 9.72 0 0118 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 003 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 009.002-5.998z" /></svg>
                            </button>
                            <button type="button" class="btn btn-ghost btn-sm hidden sm:inline-flex" disabled aria-disabled="true" title="Canal de suporte — disponível em breve">
                                <svg class="size-4" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z" /></svg>
                                Suporte
                            </button>
                            <form method="post" action="/logout">
                                <input type="hidden" name="_token" value="{$csrf}" />
                                <button type="submit" class="btn btn-outline btn-sm">Sair</button>
                            </form>
                        </div>
                    </header>

                    <main class="tp-content">
                        <div data-page-notice hidden role="status" aria-live="polite"></div>
                        {$content}
                    </main>
                </div>
            </div>
        </body>
        </html>
        HTML;
    }

    /**
     * @param list<array<string, mixed>> $groups
     */
    private static function renderNavigation(array $groups, ?string $activeId): string
    {
        $html = '';

        foreach ($groups as $group) {
            $html .= '<div class="tp-nav-group" x-data="{ open: true }" x-bind:class="open ? \'\' : \'is-collapsed\'">';
            $html .= '<button type="button" class="tp-nav-group-title" x-on:click="open = ! open" x-bind:aria-expanded="open">'
                . '<span>' . self::escape((string) $group['title']) . '</span>'
                . self::icon('chevron', 'tp-nav-chevron')
                . '</button>';
            $html .= '<div class="tp-nav-group-items" x-show="open" x-cloak>';

            foreach ($group['items'] as $item) {
                $isActive = $item['id'] === $activeId;
                $enabled = (bool) $item['enabled'];
                $classes = 'tp-nav-link' . ($isActive ? ' is-active' : '') . ($enabled ? '' : ' is-disabled');

                if (!$enabled) {
                    $html .= sprintf(
                        '<span class="%s" aria-disabled="true"><span class="tp-nav-badge">%s</span>%s</span>',
                        $classes,
                        self::escape((string) ($item['badge'] ?? 'EM BREVE')),
                        self::icon((string) $item['icon'])
                    );

                    continue;
                }

                $html .= sprintf(
                    '<a class="%s" href="%s"%s>%s<span class="truncate">%s</span>%s</a>',
                    $classes,
                    self::escape((string) $item['href']),
                    $isActive ? ' aria-current="page"' : '',
                    self::icon((string) $item['icon']),
                    self::escape((string) $item['label']),
                    $isActive ? '' : ''
                );
            }

            $html .= '</div></div>';
        }

        return $html;
    }

    /**
     * Padrão de drill-down: a sidebar troca as seções pelo recurso aberto.
     *
     * @param array{name: string, kind: string, avatar: string, status: string, backHref: string, backLabel: string, tabs: list<array{id: string, label: string, href: string, enabled: bool}>, activeTab: string, switchable?: list<array{label: string, href: string, current: bool}>, switchHint?: string} $resource
     */
    private static function renderResourceNavigation(array $resource): string
    {
        $name = self::escape((string) $resource['name']);
        $kind = self::escape((string) $resource['kind']);
        $avatar = self::escape((string) $resource['avatar']);
        $status = self::escape((string) $resource['status']);
        $backHref = self::escape((string) $resource['backHref']);
        $backLabel = self::escape((string) $resource['backLabel']);
        $activeTab = (string) $resource['activeTab'];

        $html = '<div class="tp-drilldown">';
        $html .= '<a class="tp-drilldown-back" href="' . $backHref . '">‹ Voltar para ' . $backLabel . '</a>';

        $html .= '<div class="tp-resource-card" x-data="{ switcher: false }">';
        $html .= '<button type="button" class="tp-resource-selector" x-on:click="switcher = ! switcher" x-bind:aria-expanded="switcher">';
        $html .= '<span class="tp-avatar size-9 rounded-full text-xs">' . $avatar . '</span>';
        $html .= '<span class="min-w-0 flex-1">';
        $html .= '<span class="block truncate text-xs font-semibold">' . $name . '</span>';
        $html .= '<span class="tp-pill tp-pill-success mt-1"><span class="tp-status-dot"></span> ' . $status . '</span>';
        $html .= '</span>';
        $html .= self::icon('chevron', 'tp-nav-chevron');
        $html .= '</button>';

        $html .= '<div class="tp-resource-menu" x-show="switcher" x-cloak>';

        foreach ($resource['switchable'] ?? [] as $entry) {
            $current = ($entry['current'] ?? false) === true;
            $classes = 'tp-resource-option' . ($current ? ' is-current' : '');

            $html .= '<span class="' . $classes . '">'
                . '<span class="truncate">' . self::escape((string) $entry['label']) . '</span>'
                . ($current ? '<span class="tp-nav-badge">ATUAL</span>' : '')
                . '</span>';
        }

        if (isset($resource['switchHint'])) {
            $html .= '<span class="tp-resource-hint">' . self::escape((string) $resource['switchHint']) . '</span>';
        }

        $html .= '</div></div>';

        $html .= '<nav class="tp-nav-tabs" aria-label="Abas do recurso">';

        foreach ($resource['tabs'] as $tab) {
            $isActive = $tab['id'] === $activeTab;

            if (($tab['enabled'] ?? false) !== true) {
                $html .= '<span class="tp-nav-link is-disabled" aria-disabled="true">'
                    . '<span class="truncate">' . self::escape((string) $tab['label']) . '</span>'
                    . '<span class="tp-nav-badge">EM BREVE</span>'
                    . '</span>';

                continue;
            }

            $html .= '<a class="tp-nav-link' . ($isActive ? ' is-active' : '') . '" href="'
                . self::escape((string) $tab['href']) . '"'
                . ($isActive ? ' aria-current="page"' : '') . '>'
                . '<span class="truncate">' . self::escape((string) $tab['label']) . '</span>'
                . '</a>';
        }

        $html .= '</nav></div>';

        return $html;
    }

    /**
     * @param list<array{label: string, href?: string}> $breadcrumb
     */
    private static function renderBreadcrumb(array $breadcrumb): string
    {
        if ($breadcrumb === []) {
            return '<span class="font-medium text-base-content">TinyPanel</span>';
        }

        $html = '';
        $last = count($breadcrumb) - 1;

        foreach ($breadcrumb as $index => $crumb) {
            if ($index > 0) {
                $html .= '<svg class="size-4 shrink-0 opacity-50" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 4.5l7.5 7.5-7.5 7.5" /></svg>';
            }

            if (isset($crumb['href']) && $index !== $last) {
                $html .= sprintf(
                    '<a class="truncate transition-colors duration-[180ms] hover:text-base-content" href="%s">%s</a>',
                    self::escape($crumb['href']),
                    self::escape($crumb['label'])
                );

                continue;
            }

            $html .= '<span class="truncate font-medium text-base-content">' . self::escape($crumb['label']) . '</span>';
        }

        return $html;
    }

    private static function initials(?User $user): string
    {
        if ($user === null) {
            return '—';
        }

        $parts = preg_split('/\s+/', trim($user->name)) ?: [];
        $letters = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            $letters .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $letters === '' ? '—' : $letters;
    }

    private static function userName(?User $user): string
    {
        return $user?->name ?? 'Visitante';
    }

    private static function userRole(?User $user): string
    {
        return $user?->role ?? 'sem sessão';
    }

    public static function login(?string $error, string $csrfToken, string $next = ''): string
    {
        $errorHtml = $error === null ? '' : Pages::alert($error, 'danger');
        $nextInput = $next === '' ? '' : '<input type="hidden" name="next" value="' . self::escape($next) . '" />';

        return self::standalone('Entrar', <<<HTML
        <main class="tp-card mx-auto w-full max-w-md p-8">
            <span class="tp-brand-mark mb-5">T</span>
            <h1 class="text-lg font-semibold tracking-tight">Entrar no painel</h1>
            <p class="tp-card-subtitle mb-6">Use as credenciais administrativas do host.</p>
            {$errorHtml}
            <form method="post" action="/login" autocomplete="on">
                <input type="hidden" name="_token" value="{$csrfToken}" />
                {$nextInput}
                <label class="mb-1.5 block text-[13px] font-medium" for="email">E-mail</label>
                <input id="email" name="email" type="email" required autofocus autocomplete="username" class="input w-full" />
                <label class="mb-1.5 mt-4 block text-[13px] font-medium" for="password">Senha</label>
                <input id="password" name="password" type="password" required autocomplete="current-password" class="input w-full" />
                <button type="submit" class="btn btn-primary mt-6 w-full">Entrar</button>
            </form>
        </main>
        HTML);
    }

    public static function setup(?string $error, string $csrfToken): string
    {
        $errorHtml = $error === null ? '' : Pages::alert($error, 'danger');

        return self::standalone('Configuração inicial', <<<HTML
        <main class="tp-card mx-auto w-full max-w-md p-8">
            <span class="tp-brand-mark mb-5">T</span>
            <h1 class="text-lg font-semibold tracking-tight">Criar conta de administrador</h1>
            <p class="tp-card-subtitle mb-6">Nenhum usuário existe ainda.</p>
            {$errorHtml}
            <form method="post" action="/setup" autocomplete="on">
                <input type="hidden" name="_token" value="{$csrfToken}" />
                <label class="mb-1.5 block text-[13px] font-medium" for="name">Nome</label>
                <input id="name" name="name" type="text" required autofocus autocomplete="name" class="input w-full" />
                <label class="mb-1.5 mt-4 block text-[13px] font-medium" for="email">E-mail</label>
                <input id="email" name="email" type="email" required autocomplete="username" class="input w-full" />
                <label class="mb-1.5 mt-4 block text-[13px] font-medium" for="password">Senha</label>
                <input id="password" name="password" type="password" required minlength="12" autocomplete="new-password" class="input w-full" />
                <p class="mt-2 text-[12px] text-base-content/50">Use pelo menos 12 caracteres.</p>
                <button type="submit" class="btn btn-primary mt-6 w-full">Criar administrador</button>
            </form>
        </main>
        HTML);
    }

    public static function forbidden(): string
    {
        return self::standalone('Acesso negado', <<<HTML
        <main class="tp-card mx-auto w-full max-w-md p-8 text-center">
            <span class="tp-pill tp-pill-danger mb-5"><span class="tp-status-dot bg-red-500"></span> 403</span>
            <h1 class="text-lg font-semibold tracking-tight">Acesso negado</h1>
            <p class="tp-card-subtitle mb-6">Seu papel não permite esta operação. Peça a um administrador.</p>
            <a class="btn btn-outline btn-sm" href="/">Voltar ao início</a>
        </main>
        HTML);
    }

    public static function sessionExpired(): string
    {
        return self::standalone('Sessão expirada', <<<HTML
        <main class="tp-card mx-auto w-full max-w-md p-8 text-center">
            <span class="tp-pill tp-pill-danger mb-5"><span class="tp-status-dot bg-red-500"></span> 401</span>
            <h1 class="text-lg font-semibold tracking-tight">Sessão expirada</h1>
            <p class="tp-card-subtitle mb-6">Entre novamente para continuar.</p>
            <a class="btn btn-primary btn-sm" href="/login">Entrar</a>
        </main>
        HTML);
    }

    private static function standalone(string $title, string $content): string
    {
        $safeTitle = self::escape($title);

        return <<<HTML
        <!DOCTYPE html>
        <html lang="pt-BR" data-theme="tinypanel" class="dark">
        <head>
            <meta charset="UTF-8" />
            <meta name="viewport" content="width=device-width, initial-scale=1.0" />
            <title>{$safeTitle} · TinyPanel</title>
            <link rel="stylesheet" href="/assets/app.css" />
            <link rel="preload" href="/assets/fonts/inter-latin.woff2" as="font" type="font/woff2" crossorigin />
            <script src="/assets/app.js" defer></script>
            <script src="/assets/alpine.min.js" defer></script>
        </head>
        <body class="flex min-h-screen items-center justify-center bg-base-200 font-sans text-base-content antialiased">
            {$content}
        </body>
        </html>
        HTML;
    }
}

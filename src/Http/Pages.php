<?php

declare(strict_types=1);

namespace Panel\Http;

use Panel\Auth\User;
use Panel\Deploy\DeployPlan;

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
    public static function toolbar(
        string $searchPlaceholder,
        array $filters = [],
        string $primaryAction = '',
        string $primaryActionHref = '',
    ): string {
        $chips = '';

        foreach ($filters as $filter) {
            $chips .= '<button type="button" class="tp-chip" data-filter="' . View::escape($filter) . '">'
                . View::escape($filter) . '</button>';
        }

        $action = '';

        if ($primaryAction !== '') {
            $label = View::icon('plus', 'size-4') . View::escape($primaryAction);

            $action = $primaryActionHref === ''
                ? '<button type="button" class="btn btn-sm bg-base-content text-base-100 hover:bg-base-content/90">'
                    . $label . '</button>'
                : '<a href="' . View::escape($primaryActionHref)
                    . '" class="btn btn-sm bg-base-content text-base-100 hover:bg-base-content/90">' . $label . '</a>';
        }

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
     * Painel de variáveis de ambiente.
     *
     * O HTML nunca traz o valor em claro: a tabela recebe a máscara e o texto
     * só chega ao navegador quando o administrador pede a revelação. O
     * contador mostra o uso do limite, e as variáveis do build ficam num
     * disclosure, porque elas têm precedência sobre as declaradas aqui.
     *
     * @param list<array{name: string, value: string}> $variables
     * @param list<array{label: string, value: string}> $buildVariables
     */
    public static function variablesPanel(
        array $variables,
        int $count,
        int $limit,
        array $buildVariables = [],
    ): string {
        $counter = self::escapeText($count . '/' . $limit);
        $bracesIcon = View::icon('braces', 'size-5');
        $plusIcon = View::icon('plus', 'size-4');

        // O HTML dos blocos é montado antes: dentro do heredoc a chamada de
        // método não é executada pela interpolação.
        $toolbar = self::variablesToolbar($plusIcon);
        $table = self::variablesTable($variables);
        $drawer = self::variablesDrawer();
        $build = self::variablesBuildDisclosure($buildVariables);

        return <<<HTML
        <section class="tp-card" data-env-panel x-data="{ adding: false, pasting: false }">
            <header class="tp-card-header">
                <div class="flex min-w-0 items-center gap-3">
                    <span class="tp-env-mark">{$bracesIcon}</span>
                    <div class="min-w-0">
                        <h2 class="tp-card-title">Variáveis de ambiente</h2>
                        <p class="tp-card-subtitle">Cifradas em repouso com AES-256-GCM. O valor só chega ao navegador quando você pede.</p>
                    </div>
                </div>
                <div class="flex items-center gap-2">
                    <span class="tp-pill tp-pill-muted" data-env-counter title="Variáveis usadas">{$counter}</span>
                </div>
            </header>
            <div class="tp-card-body">
                {$toolbar}
                <p class="tp-card-subtitle mt-3">As variáveis do build têm precedência: quando existirem com o mesmo nome, valem as do build.</p>
                {$table}
                {$drawer}
                {$build}
                <div class="mt-4">
                    <button type="button" class="btn btn-outline btn-sm btn-error" data-env-clear>Remover todas</button>
                </div>
            </div>
        </section>
        HTML;
    }

    /**
     * Toolbar do painel de variáveis: busca e as ações de leitura e escrita.
     */
    private static function variablesToolbar(string $plusIcon): string
    {
        $searchIcon = self::searchIcon();

        return <<<HTML
        <div class="tp-toolbar">
            <label class="relative min-w-0 flex-1 sm:max-w-sm">
                <span class="sr-only">Buscar variável</span>
                <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center opacity-50">{$searchIcon}</span>
                <input type="search" class="tp-search pl-9" placeholder="Buscar variável" data-env-search />
            </label>
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" class="btn btn-outline btn-sm" data-env-reveal-all>Mostrar</button>
                <button type="button" class="btn btn-outline btn-sm" data-env-copy-all>Copiar tudo</button>
                <button type="button" class="btn btn-outline btn-sm" x-on:click="pasting = true">Colar .env</button>
                <button type="button" class="btn btn-sm bg-base-content text-base-100 hover:bg-base-content/90" x-on:click="adding = true">{$plusIcon}Adicionar</button>
            </div>
        </div>
        HTML;
    }

    /**
     * Tabela de variáveis: chave, valor mascarado e as ações.
     *
     * @param list<array{name: string, value: string}> $variables
     */
    private static function variablesTable(array $variables): string
    {
        if ($variables === []) {
            return '<div class="mt-4">' . self::emptyState(
                'braces',
                'Nenhuma variável declarada',
                'As variáveis de ambiente das aplicações ficam cifradas em repouso. Adicione uma ou cole um arquivo .env.',
                ['AES-256-GCM', 'limite de 200'],
                'O valor em claro nunca é gravado em disco.'
            ) . '</div>';
        }

        $eyeIcon = View::icon('eye', 'size-4');
        $copyIcon = View::icon('copy', 'size-4');
        $trashIcon = View::icon('trash', 'size-4');

        $html = '<div class="mt-4 overflow-x-auto"><table class="tp-table tp-env-table"><thead><tr>'
            . '<th>Chave</th><th>Valor</th><th class="text-right">Ações</th>'
            . '</tr></thead><tbody>';

        foreach ($variables as $variable) {
            $name = self::escapeText($variable['name']);
            $masked = self::escapeText($variable['value']);

            $html .= '<tr data-env-row data-name="' . $name . '">';
            $html .= '<td class="tp-env-key">' . $name . '</td>';
            $html .= '<td><input type="text" readonly class="tp-env-value" data-env-value data-name="'
                . $name . '" value="' . $masked . '" aria-label="Valor de ' . $name . '" /></td>';
            $html .= '<td><div class="flex items-center justify-end gap-1">';
            $html .= '<button type="button" class="tp-icon-button" title="Revelar" aria-label="Revelar ' . $name
                . '" data-env-reveal data-name="' . $name . '">' . $eyeIcon . '</button>';
            $html .= '<button type="button" class="tp-icon-button" title="Copiar" aria-label="Copiar ' . $name
                . '" data-env-copy data-name="' . $name . '">' . $copyIcon . '</button>';
            $html .= '<button type="button" class="tp-icon-button" title="Excluir" aria-label="Excluir ' . $name
                . '" data-env-delete data-name="' . $name . '">' . $trashIcon . '</button>';
            $html .= '</div></td></tr>';
        }

        return $html . '</tbody></table></div>';
    }

    /**
     * Gavetas de adicionar e colar `.env`.
     */
    private static function variablesDrawer(): string
    {
        $searchIcon = self::searchIcon();

        return <<<HTML
        <div class="tp-env-drawer" x-show="adding" x-cloak>
            <div class="tp-env-drawer-panel">
                <header class="tp-card-header">
                    <div>
                        <h3 class="tp-card-title">Adicionar variável</h3>
                        <p class="tp-card-subtitle">O valor é cifrado antes de tocar o disco.</p>
                    </div>
                    <button type="button" class="tp-icon-button" title="Fechar" aria-label="Fechar" x-on:click="adding = false">{$searchIcon}</button>
                </header>
                <form class="tp-card-body space-y-3" data-env-save-form>
                    <label class="block">
                        <span class="mb-1.5 block text-[13px] font-medium">Chave</span>
                        <input type="text" name="name" required placeholder="DATABASE_URL" autocomplete="off" class="input w-full font-mono" />
                    </label>
                    <label class="block">
                        <span class="mb-1.5 block text-[13px] font-medium">Valor</span>
                        <input type="text" name="value" required placeholder="valor" autocomplete="off" class="input w-full font-mono" />
                    </label>
                    <div class="flex justify-end gap-2">
                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="adding = false">Cancelar</button>
                        <button type="submit" class="btn btn-sm bg-base-content text-base-100 hover:bg-base-content/90">Gravar</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="tp-env-drawer" x-show="pasting" x-cloak>
            <div class="tp-env-drawer-panel">
                <header class="tp-card-header">
                    <div>
                        <h3 class="tp-card-title">Colar .env</h3>
                        <p class="tp-card-subtitle">Uma variável por linha, no formato CHAVE=valor. Linhas inválidas são ignoradas.</p>
                    </div>
                    <button type="button" class="tp-icon-button" title="Fechar" aria-label="Fechar" x-on:click="pasting = false">{$searchIcon}</button>
                </header>
                <form class="tp-card-body space-y-3" data-env-paste-form>
                    <label class="block">
                        <span class="sr-only">Conteúdo .env</span>
                        <textarea name="content" rows="10" required placeholder="CHAVE=valor&#10;OUTRA_CHAVE=outro_valor" class="textarea w-full font-mono text-[12px]"></textarea>
                    </label>
                    <div class="flex justify-end gap-2">
                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="pasting = false">Cancelar</button>
                        <button type="submit" class="btn btn-sm bg-base-content text-base-100 hover:bg-base-content/90">Gravar</button>
                    </div>
                </form>
            </div>
        </div>
        HTML;
    }

    /**
     * Disclosure com as variáveis de build.
     *
     * @param list<array{label: string, value: string}> $buildVariables
     */
    private static function variablesBuildDisclosure(array $buildVariables): string
    {
        if ($buildVariables === []) {
            return '';
        }

        $html = '<details class="tp-card mt-4"><summary class="tp-card-header cursor-pointer list-none">'
            . '<div><h3 class="tp-card-title">Variáveis de build</h3>'
            . '<p class="tp-card-subtitle">Definidas na imagem do painel. Não são editáveis aqui.</p>'
            . '</div></summary><div class="tp-card-body"><div class="tp-detail">';

        foreach ($buildVariables as $variable) {
            $html .= '<div class="tp-detail-row"><span class="tp-detail-label">'
                . View::escape($variable['label']) . '</span><span class="tp-code">'
                . View::escape($variable['value']) . '</span></div>';
        }

        return $html . '</div></div></details>';
    }

    /**
     * Wizard de deploy.
     *
     * São quatro etapas: aplicação, exposição, variáveis e revisão. A tela
     * nunca recebe o valor de uma variável — só o nome e a máscara — e o
     * YAML gerado é mostrado na revisão com os nomes das variáveis, sem
     * valores.
     *
     * @param list<array{id: string, label: string, image: string, command: string, port: int|null, description: string}> $presets
     * @param list<array{name: string, value: string}> $variables
     */
    public static function deployWizard(array $presets, array $variables, bool $dockerAvailable): string
    {
        // O heredoc não executa chamadas de método: cada bloco é montado
        // antes e apenas interpolado.
        $rail = self::wizardRail();
        $application = self::wizardStepApplication($presets);
        $exposure = self::wizardStepExposure();
        $variableStep = self::wizardStepVariables($variables);
        $review = self::wizardStepReview();
        $footer = self::wizardFooter();

        $dockerWarning = $dockerAvailable
            ? ''
            : '<div class="mt-4" data-wizard-docker-warning>' . self::alert(
                'O Docker Engine não está disponível neste host. A publicação vai falhar até que o Docker seja instalado.',
                'warning'
            ) . '</div>';

        $icon = View::icon('box', 'size-5');

        return <<<HTML
        <section class="tp-card mt-6" data-deploy-wizard>
            <header class="tp-card-header">
                <div class="flex min-w-0 items-center gap-3">
                    <span class="tp-env-mark">{$icon}</span>
                    <div class="min-w-0">
                        <h2 class="tp-card-title">Publicar aplicação</h2>
                        <p class="tp-card-subtitle">Nenhum arquivo .env é criado: as variáveis são injetadas no ambiente do processo de deploy.</p>
                    </div>
                </div>
            </header>
            <div class="tp-card-body">
                {$rail}
                {$dockerWarning}
                <div class="mt-5" data-wizard-error hidden role="alert"></div>
                <div data-wizard-warning hidden class="mt-4"></div>
                {$application}
                {$exposure}
                {$variableStep}
                {$review}
                {$footer}
            </div>
        </section>
        HTML;
    }

    /**
     * Trilha das etapas.
     */
    private static function wizardRail(): string
    {
        $steps = [
            ['id' => 1, 'label' => 'Aplicação'],
            ['id' => 2, 'label' => 'Exposição'],
            ['id' => 3, 'label' => 'Variáveis'],
            ['id' => 4, 'label' => 'Revisão'],
        ];

        $html = '<ol class="tp-wizard-rail">';

        foreach ($steps as $step) {
            $html .= '<li class="tp-wizard-step" data-wizard-rail="' . (int) $step['id'] . '">'
                . '<span class="tp-wizard-dot">' . (int) $step['id'] . '</span>'
                . '<span class="tp-wizard-step-label">' . View::escape($step['label']) . '</span>'
                . '</li>';
        }

        return $html . '</ol>';
    }

    /**
     * Etapa 1 — nome, identificador e preset.
     *
     * @param list<array{id: string, label: string, image: string, command: string, port: int|null, description: string}> $presets
     */
    private static function wizardStepApplication(array $presets): string
    {
        $cards = '';

        foreach ($presets as $preset) {
            $cards .= '<label class="tp-preset" data-preset-card="' . View::escape($preset['id']) . '">'
                . '<input type="radio" name="preset" value="' . View::escape($preset['id'])
                . '" class="mt-0.5 size-4 shrink-0 accent-primary" data-wizard-preset />'
                . '<span class="min-w-0">'
                . '<span class="block text-[13px] font-semibold">' . View::escape($preset['label']) . '</span>'
                . '<span class="block tp-code text-[11px] text-base-content/50">'
                . View::escape($preset['image']) . '</span>'
                . '<span class="mt-1 block text-[12px] leading-relaxed text-base-content/60">'
                . View::escape($preset['description']) . '</span>'
                . '<span class="block tp-code text-[11px] text-base-content/40">'
                . View::escape($preset['command']) . '</span>'
                . '</span></label>';
        }

        return <<<HTML
        <section class="tp-wizard-panel" data-wizard-step="1">
            <div class="grid gap-4 md:grid-cols-2">
                <label class="block">
                    <span class="mb-1.5 block text-[13px] font-medium">Nome da aplicação</span>
                    <input type="text" name="name" data-wizard-name required maxlength="64"
                        placeholder="Loja virtual" autocomplete="off" class="input w-full" />
                </label>
                <label class="block">
                    <span class="mb-1.5 block text-[13px] font-medium">Identificador</span>
                    <input type="text" name="slug" data-wizard-slug maxlength="63"
                        placeholder="loja-virtual" autocomplete="off" class="input w-full font-mono" />
                    <span class="mt-1 block text-[11px] text-base-content/50">Usado no diretório e no nome do projeto Compose.</span>
                </label>
            </div>
            <div class="mt-5">
                <h3 class="text-[13px] font-medium">Preset</h3>
                <div class="tp-preset-grid mt-2">{$cards}</div>
            </div>
        </section>
        HTML;
    }

    /**
     * Etapa 2 — domínio, porta pública e memória.
     */
    private static function wizardStepExposure(): string
    {
        $memoryOptions = '';

        foreach (DeployPlan::MEMORY_OPTIONS as $memory) {
            $memoryOptions .= '<option value="' . View::escape($memory) . '">'
                . View::escape($memory) . '</option>';
        }

        return <<<HTML
        <section class="tp-wizard-panel" data-wizard-step="2" hidden>
            <div class="grid gap-4 md:grid-cols-3">
                <label class="block">
                    <span class="mb-1.5 block text-[13px] font-medium">Domínio</span>
                    <input type="text" name="domain" placeholder="loja.exemplo.com" autocomplete="off"
                        class="input w-full font-mono" />
                    <span class="mt-1 block text-[11px] text-base-content/50">Opcional. Registrado no plano da aplicação.</span>
                </label>
                <label class="block">
                    <span class="mb-1.5 block text-[13px] font-medium">Porta pública</span>
                    <input type="number" name="public_port" min="1" max="65535" placeholder="8081"
                        autocomplete="off" class="input w-full font-mono" />
                    <span class="mt-1 block text-[11px] text-base-content/50">Vazio mantém a porta só na rede interna.</span>
                </label>
                <label class="block">
                    <span class="mb-1.5 block text-[13px] font-medium">Memória do container</span>
                    <select name="memory" class="select w-full">{$memoryOptions}</select>
                    <span class="mt-1 block text-[11px] text-base-content/50">Limite aplicado pelo Docker Compose.</span>
                </label>
            </div>
            <div class="mt-4">
                <p class="text-[12px] leading-relaxed text-base-content/60">
                    As portas 80 e 443 são reservadas ao proxy do painel. A rede interna
                    <span class="tp-code">panel_internal_net</span> é criada pelo painel se ainda não existir.
                </p>
            </div>
        </section>
        HTML;
    }

    /**
     * Etapa 3 — as variáveis que a aplicação recebe.
     *
     * @param list<array{name: string, value: string}> $variables
     */
    private static function wizardStepVariables(array $variables): string
    {
        if ($variables === []) {
            $empty = '<div class="mt-4">' . self::emptyState(
                'braces',
                'Nenhuma variável cifrada disponível',
                'As variáveis da aplicação saem do store cifrado do painel. Cadastre-as antes de publicar.',
                ['AES-256-GCM', 'limite de 200'],
                'Gerencie as variáveis em Servidor › Variáveis.'
            ) . '</div>';

            return '<section class="tp-wizard-panel" data-wizard-step="3" hidden>' . $empty . '</section>';
        }

        $options = '';

        foreach ($variables as $variable) {
            $name = View::escape($variable['name']);
            $masked = View::escape($variable['value']);

            $options .= '<label class="tp-variable">'
                . '<input type="checkbox" value="' . $name . '" data-wizard-variable '
                . 'class="size-4 shrink-0 accent-primary" />'
                . '<span class="tp-env-key">' . $name . '</span>'
                . '<span class="tp-code ml-auto text-base-content/40">' . $masked . '</span>'
                . '</label>';
        }

        return <<<HTML
        <section class="tp-wizard-panel" data-wizard-step="3" hidden>
            <p class="text-[13px] leading-relaxed text-base-content/60">
                Marque as variáveis que a aplicação recebe. O valor viaja pela entrada padrão do
                wrapper e é injetado no ambiente do processo de deploy: ele não entra no
                <span class="tp-code">compose.yaml</span> nem em nenhum arquivo.
            </p>
            <div class="tp-variable-list mt-3">{$options}</div>
        </section>
        HTML;
    }

    /**
     * Etapa 4 — revisão do plano.
     */
    private static function wizardStepReview(): string
    {
        return <<<HTML
        <section class="tp-wizard-panel" data-wizard-step="4" hidden>
            <div class="tp-detail" data-wizard-summary></div>
            <h3 class="mt-5 text-[13px] font-medium">compose.yaml</h3>
            <p class="mt-1 text-[12px] text-base-content/50">
                O arquivo gerado traz o nome das variáveis, nunca o valor.
            </p>
            <pre class="tp-code-block mt-2" data-wizard-compose></pre>
        </section>
        HTML;
    }

    /**
     * Rodapé do wizard.
     */
    private static function wizardFooter(): string
    {
        $backIcon = View::icon('chevron', 'size-4');
        $nextIcon = View::icon('chevron', 'size-4');

        return <<<HTML
        <div class="tp-wizard-actions">
            <button type="button" class="btn btn-ghost btn-sm" data-wizard-back>
                <span class="rotate-180">{$backIcon}</span>Voltar
            </button>
            <div class="ml-auto flex items-center gap-2">
                <span class="tp-code text-[11px] text-base-content/40" data-wizard-progress>Etapa 1 de 4</span>
                <button type="button" class="btn btn-sm bg-base-content text-base-100 hover:bg-base-content/90"
                    data-wizard-next>
                    Continuar{$nextIcon}
                </button>
                <button type="button" class="btn btn-sm bg-base-content text-base-100 hover:bg-base-content/90"
                    data-wizard-apply hidden>
                    Publicar aplicação
                </button>
            </div>
        </div>
        HTML;
    }

    /**
     * A seção do proxy gerenciado.
     *
     * Mostra o estado do proxy e das portas 80 e 443, a lista de sites
     * publicados e o wizard de publicação. O painel escreve apenas no
     * próprio Caddyfile: um proxy já instalado no host aparece como aviso,
     * nunca como algo que o painel vai substituir.
     *
     * @param array<string, mixed> $status
     * @param list<array<string, mixed>> $sites
     * @param array<string, array{name: string, port: int|null}> $apps
     */
    public static function proxyPanel(array $status, array $sites, array $apps): string
    {
        $state = self::proxyStateCard($status);
        $table = self::proxySitesTable($sites, $status['renewals'] ?? []);
        $wizard = self::proxyWizard($apps);
        $expiry = self::proxyExpiryAlerts($status['expiring'] ?? []);

        $blocked = $status['blocked_port'] ?? null;

        $warning = '';

        if (is_array($blocked)) {
            $warning = self::alert(
                'A porta ' . (int) ($blocked['port'] ?? 0) . ' está ocupada por '
                . (string) ($blocked['name'] ?? 'outro processo')
                . '. O painel não altera serviços existentes: a publicação de domínios fica bloqueada enquanto a porta estiver ocupada.',
                'danger'
            );
        } elseif (($status['managed'] ?? '') === 'ausente') {
            $warning = self::alert(
                'O proxy gerenciado não está instalado neste host. A publicação de domínios só funciona depois que o serviço é instalado.',
                'warning'
            );
        } elseif (($status['managed'] ?? '') === 'desconhecido') {
            $warning = self::alert(
                'Não foi possível ler o estado do proxy gerenciado. A publicação de domínios fica bloqueada até que o wrapper responda.',
                'warning'
            );
        }

        return <<<HTML
        <section class="tp-card mt-6" data-proxy-panel>
            <header class="tp-card-header">
                <div>
                    <h2 class="tp-card-title">Proxy gerenciado</h2>
                    <p class="tp-card-subtitle">Instância própria do Caddy, separada do runtime do painel.</p>
                </div>
                <button type="button" class="btn btn-sm bg-base-content text-base-100" data-proxy-open>
                    Publicar domínio
                </button>
            </header>
            <div class="tp-card-body">
                {$warning}
                {$expiry}
                {$state}
                <div class="mt-5">{$table}</div>
                {$wizard}
            </div>
        </section>
        HTML;
    }

    /**
     * Os certificados que estão perto de vencer.
     *
     * O proxy renova sozinho; o aviso existe para que a renovação automática
     * não passe despercebida quando ela para de acontecer — por exemplo,
     * quando o DNS do domínio deixa de apontar para a VPS.
     *
     * @param list<array{domain: string, days: int, expires_at: string, severity: string}> $expiring
     */
    private static function proxyExpiryAlerts(array $expiring): string
    {
        if ($expiring === []) {
            return '';
        }

        $html = '';

        foreach ($expiring as $item) {
            $days = (int) ($item['days'] ?? 0);
            $domain = (string) ($item['domain'] ?? '');
            $severity = (string) ($item['severity'] ?? 'warning');

            if ($days < 0) {
                $message = 'O certificado de ' . $domain . ' venceu há ' . abs($days)
                    . (abs($days) === 1 ? ' dia.' : ' dias.');
            } elseif ($days === 0) {
                $message = 'O certificado de ' . $domain . ' vence hoje.';
            } else {
                $message = 'O certificado de ' . $domain . ' vence em ' . $days
                    . ($days === 1 ? ' dia.' : ' dias.');
            }

            $html .= self::alert(
                $message . ' O proxy renova sozinho, mas confira se o DNS do domínio ainda aponta para esta VPS'
                . ' — e use "Renovar" na tabela se precisar forçar a emissão agora.',
                $severity === 'danger' ? 'danger' : 'warning'
            );
        }

        return '<div class="space-y-2">' . $html . '</div>';
    }

    /**
     * O estado do proxy e das portas reservadas.
     *
     * @param array<string, mixed> $status
     */
    private static function proxyStateCard(array $status): string
    {
        $managed = (string) ($status['managed'] ?? 'ausente');

        $managedLabel = match ($managed) {
            'active' => 'Ativo',
            'inactive' => 'Instalado, mas parado',
            'ausente' => 'Não instalado',
            default => 'Indesconhecido',
        };

        $details = [
            ['label' => 'Proxy gerenciado', 'value' => $managedLabel],
            ['label' => 'Porta 80', 'value' => self::portLabel((string) ($status['port80'] ?? 'desconhecido'))],
            ['label' => 'Porta 443', 'value' => self::portLabel((string) ($status['port443'] ?? 'desconhecido'))],
        ];

        $hostProxies = $status['host_proxies'] ?? [];

        $details[] = [
            'label' => 'Proxy externo no host',
            'value' => is_array($hostProxies) && $hostProxies !== []
                ? implode(', ', array_map('strval', $hostProxies))
                : 'Nenhum',
        ];

        return self::detailPanel($details);
    }

    /**
     * O texto de uma porta do proxy.
     */
    private static function portLabel(string $state): string
    {
        return match ($state) {
            'livre' => 'Livre',
            'gerenciado' => 'Do painel',
            'desconhecido' => 'Desconhecida',
            default => 'Ocupada por outro serviço',
        };
    }

    /**
     * A tabela dos sites publicados.
     *
     * @param list<array<string, mixed>> $sites
     * @param list<array<string, mixed>> $renewals
     */
    private static function proxySitesTable(array $sites, array $renewals = []): string
    {
        if ($sites === []) {
            return self::emptyState(
                'globe',
                'Nenhum domínio publicado',
                'Publique um domínio para servir sua aplicação em HTTPS, com certificado válido.',
                [],
                'Use "Publicar domínio" para começar.'
            );
        }

        $rows = [];

        foreach ($sites as $site) {
            $domain = (string) ($site['domain'] ?? '');
            $certificate = $site['certificate'] ?? null;

            $expires = '—';

            if (is_array($certificate) && isset($certificate['expiresAt'])) {
                $expires = (string) $certificate['expiresAt'];
            }

            $status = (string) ($site['status'] ?? 'pending');

            $statusLabel = $status === 'issued' ? 'Publicado' : 'Aguardando certificado';

            // A renovação só existe quando há TLS: sem ele não há
            // certificado para pedir de novo.
            $renew = '<span class="tp-code text-[11px] text-base-content/40">—</span>';

            if ($status === 'issued' && is_array($certificate)) {
                $renewal = self::latestRenewal($renewals, $domain);
                $renewalStatus = (string) ($renewal['status'] ?? '');

                if ($renewalStatus === 'running') {
                    $renew = '<span class="tp-pill tp-pill-info">Renovando…</span>';
                } else {
                    $renew = '<button type="button" class="btn btn-ghost btn-xs" data-proxy-renew="'
                        . View::escape($domain) . '">Renovar</button>';

                    if ($renewalStatus === 'failed') {
                        $renew .= '<span class="tp-pill tp-pill-danger" title="'
                            . View::escape((string) ($renewal['message'] ?? 'A renovação falhou.'))
                            . '">Falhou</span>';
                    }
                }
            }

            $rows[] = [
                '<span class="tp-code">' . View::escape($domain) . '</span>',
                '<span class="tp-code text-[11px]">' . View::escape((string) ($site['upstream'] ?? '')) . '</span>',
                '<span class="tp-pill ' . ($status === 'issued' ? 'tp-pill-success' : 'tp-pill-muted') . '">'
                    . View::escape($statusLabel) . '</span>',
                '<span class="tp-code text-[11px]">' . View::escape($expires) . '</span>',
                '<div class="flex items-center gap-2">' . $renew . '</div>',
                '<button type="button" class="btn btn-ghost btn-xs" data-proxy-remove="'
                    . View::escape($domain) . '">Remover</button>',
            ];
        }

        return self::table(['Domínio', 'Destino', 'Estado', 'Certificado', 'Renovar', ''], $rows);
    }

    /**
     * A renovação mais recente de um domínio.
     *
     * A lista vem da mais nova para a mais antiga, mas a comparação é pelo
     * identificador: assim a linha exibida é sempre a última renovação, e
     * não a primeira que a lista trouxer.
     *
     * @param list<array<string, mixed>> $renewals
     *
     * @return array<string, mixed>|null
     */
    private static function latestRenewal(array $renewals, string $domain): ?array
    {
        $latest = null;
        $latestId = -1;

        foreach ($renewals as $renewal) {
            if ((string) ($renewal['domain'] ?? '') !== $domain) {
                continue;
            }

            $id = (int) ($renewal['id'] ?? 0);

            if ($id <= $latestId) {
                continue;
            }

            $latest = $renewal;
            $latestId = $id;
        }

        return $latest;
    }

    /**
     * O wizard de publicação de domínio.
     *
     * São quatro etapas: domínio, destino, TLS e revisão. O plano é
     * recalculado no servidor a cada passo — o navegador nunca decide o que
     * entra na configuração do proxy.
     *
     * @param array<string, array{name: string, port: int|null}> $apps
     */
    private static function proxyWizard(array $apps): string
    {
        $rail = self::proxyWizardRail();
        $domain = self::proxyWizardStepDomain();
        $target = self::proxyWizardStepTarget($apps);
        $tls = self::proxyWizardStepTls();
        $review = self::proxyWizardStepReview();
        $footer = self::proxyWizardFooter();

        $icon = View::icon('globe', 'size-5');

        return <<<HTML
        <div class="mt-6" data-proxy-wizard hidden>
            <div class="tp-card">
                <header class="tp-card-header">
                    <div class="flex min-w-0 items-center gap-3">
                        <span class="tp-env-mark">{$icon}</span>
                        <div class="min-w-0">
                            <h3 class="tp-card-title">Publicar domínio</h3>
                            <p class="tp-card-subtitle">O painel escreve apenas no próprio Caddyfile do proxy gerenciado.</p>
                        </div>
                    </div>
                </header>
                <div class="tp-card-body">
                    {$rail}
                    <div class="mt-5" data-proxy-error hidden role="alert"></div>
                    <div data-proxy-warning hidden class="mt-4"></div>
                    {$domain}
                    {$target}
                    {$tls}
                    {$review}
                    {$footer}
                </div>
            </div>
        </div>
        HTML;
    }

    /**
     * A trilha das etapas do proxy.
     */
    private static function proxyWizardRail(): string
    {
        $steps = [
            ['id' => 1, 'label' => 'Domínio'],
            ['id' => 2, 'label' => 'Destino'],
            ['id' => 3, 'label' => 'TLS'],
            ['id' => 4, 'label' => 'Revisão'],
        ];

        $html = '<ol class="tp-wizard-rail">';

        foreach ($steps as $step) {
            $html .= '<li class="tp-wizard-step" data-proxy-rail="' . (int) $step['id'] . '">'
                . '<span class="tp-wizard-dot">' . (int) $step['id'] . '</span>'
                . '<span class="tp-wizard-step-label">' . View::escape($step['label']) . '</span>'
                . '</li>';
        }

        return $html . '</ol>';
    }

    /**
     * Etapa 1 — o domínio a publicar.
     */
    private static function proxyWizardStepDomain(): string
    {
        return <<<HTML
        <section class="tp-wizard-panel" data-proxy-step="1">
            <label class="block">
                <span class="mb-1.5 block text-[13px] font-medium">Domínio</span>
                <input type="text" name="domain" placeholder="app.exemplo.com" autocomplete="off"
                    class="input w-full font-mono" />
                <span class="mt-1 block text-[11px] text-base-content/50">
                    Aponte um registro A do domínio para o IP público da VPS. O certificado é emitido depois da propagação.
                </span>
            </label>
            <div class="mt-3" data-proxy-dns></div>
        </section>
        HTML;
    }

    /**
     * Etapa 2 — o que o domínio serve.
     *
     * @param array<string, array{name: string, port: int|null}> $apps
     */
    private static function proxyWizardStepTarget(array $apps): string
    {
        $options = '';

        foreach ($apps as $slug => $app) {
            $port = $app['port'];

            $options .= '<option value="' . View::escape((string) $slug) . '"'
                . ($port === null ? ' disabled' : '') . '>'
                . View::escape($app['name'])
                . ($port === null ? ' — sem porta publicada' : ' — porta ' . (int) $port)
                . '</option>';
        }

        $appField = $options === ''
            ? '<p class="mt-1 block text-[11px] text-base-content/50">Nenhuma aplicação publicada tem porta no host.</p>'
            : '';

        $select = $options === ''
            ? ''
            : '<select name="app" class="select w-full">' . $options . '</select>';

        return <<<HTML
        <section class="tp-wizard-panel" data-proxy-step="2" hidden>
            <div class="grid gap-4 md:grid-cols-3">
                <label class="tp-preset">
                    <input type="radio" name="target" value="app" checked class="mt-0.5 size-4 shrink-0 accent-primary" data-proxy-target />
                    <span class="min-w-0">
                        <span class="block text-[13px] font-semibold">Aplicação</span>
                        <span class="block text-[12px] leading-relaxed text-base-content/60">Publica o domínio de uma aplicação do painel.</span>
                    </span>
                </label>
                <label class="tp-preset">
                    <input type="radio" name="target" value="panel" class="mt-0.5 size-4 shrink-0 accent-primary" data-proxy-target />
                    <span class="min-w-0">
                        <span class="block text-[13px] font-semibold">Painel</span>
                        <span class="block text-[12px] leading-relaxed text-base-content/60">Publica o próprio painel administrativo.</span>
                    </span>
                </label>
                <label class="tp-preset">
                    <input type="radio" name="target" value="manual" class="mt-0.5 size-4 shrink-0 accent-primary" data-proxy-target />
                    <span class="min-w-0">
                        <span class="block text-[13px] font-semibold">Endereço manual</span>
                        <span class="block text-[12px] leading-relaxed text-base-content/60">Encaminha para um endereço e uma porta.</span>
                    </span>
                </label>
            </div>
            <div class="mt-5 grid gap-4 md:grid-cols-3">
                <label class="block" data-proxy-field="app">
                    <span class="mb-1.5 block text-[13px] font-medium">Aplicação</span>
                    {$select}
                    {$appField}
                </label>
                <label class="block" data-proxy-field="manual">
                    <span class="mb-1.5 block text-[13px] font-medium">Endereço de destino</span>
                    <input type="text" name="upstream_host" placeholder="127.0.0.1" autocomplete="off"
                        class="input w-full font-mono" />
                </label>
                <label class="block" data-proxy-field="manual">
                    <span class="mb-1.5 block text-[13px] font-medium">Porta de destino</span>
                    <input type="number" name="upstream_port" min="1" max="65535" placeholder="3000"
                        autocomplete="off" class="input w-full font-mono" />
                </label>
            </div>
        </section>
        HTML;
    }

    /**
     * Etapa 3 — o modo de TLS.
     */
    private static function proxyWizardStepTls(): string
    {
        return <<<HTML
        <section class="tp-wizard-panel" data-proxy-step="3" hidden>
            <div class="grid gap-4 md:grid-cols-3">
                <label class="tp-preset">
                    <input type="radio" name="ssl_mode" value="auto" checked class="mt-0.5 size-4 shrink-0 accent-primary" data-proxy-ssl />
                    <span class="min-w-0">
                        <span class="block text-[13px] font-semibold">Automático</span>
                        <span class="block text-[12px] leading-relaxed text-base-content/60">O proxy emite o certificado por ACME e renova sozinho.</span>
                    </span>
                </label>
                <label class="tp-preset">
                    <input type="radio" name="ssl_mode" value="internal" class="mt-0.5 size-4 shrink-0 accent-primary" data-proxy-ssl />
                    <span class="min-w-0">
                        <span class="block text-[13px] font-semibold">Certificado interno</span>
                        <span class="block text-[12px] leading-relaxed text-base-content/60">Certificado do próprio proxy, sem validação pública.</span>
                    </span>
                </label>
                <label class="tp-preset">
                    <input type="radio" name="ssl_mode" value="none" class="mt-0.5 size-4 shrink-0 accent-primary" data-proxy-ssl />
                    <span class="min-w-0">
                        <span class="block text-[13px] font-semibold">Sem TLS</span>
                        <span class="block text-[12px] leading-relaxed text-base-content/60">O domínio responde em texto claro, pela porta 80.</span>
                    </span>
                </label>
            </div>
            <div class="mt-4">
                <p class="text-[12px] leading-relaxed text-base-content/60">
                    O certificado interno serve para testes. O navegador mostra um aviso de
                    autoridade não confiável.
                </p>
            </div>
        </section>
        HTML;
    }

    /**
     * Etapa 4 — a revisão do plano.
     */
    private static function proxyWizardStepReview(): string
    {
        return <<<HTML
        <section class="tp-wizard-panel" data-proxy-step="4" hidden>
            <div class="tp-detail" data-proxy-summary></div>
        </section>
        HTML;
    }

    /**
     * O rodapé do wizard de proxy.
     */
    private static function proxyWizardFooter(): string
    {
        $backIcon = View::icon('chevron', 'size-4');
        $nextIcon = View::icon('chevron', 'size-4');

        return <<<HTML
        <div class="tp-wizard-actions">
            <button type="button" class="btn btn-ghost btn-sm" data-proxy-back>
                <span class="rotate-180">{$backIcon}</span>Voltar
            </button>
            <div class="ml-auto flex items-center gap-2">
                <span class="tp-code text-[11px] text-base-content/40" data-proxy-progress>Etapa 1 de 4</span>
                <button type="button" class="btn btn-sm bg-base-content text-base-100 hover:bg-base-content/90"
                    data-proxy-next>
                    Continuar{$nextIcon}
                </button>
                <button type="button" class="btn btn-sm bg-base-content text-base-100 hover:bg-base-content/90"
                    data-proxy-apply hidden>
                    Publicar domínio
                </button>
            </div>
        </div>
        HTML;
    }

    /**
     * O cartão do perfil do painel.
     *
     * Ele responde às três perguntas de quem administra a VPS: por onde o
     * painel é acessado agora, se esse caminho é seguro e o que fazer para
     * publicá-lo em HTTPS. O aviso de texto claro é permanente enquanto o
     * painel estiver no perfil por IP — é a exposição que o RNF-05 exige que
     * fique visível.
     *
     * @param array{
     *     profile: string,
     *     access_url: string,
     *     public_ip: ?string,
     *     public_ip_source: string,
     *     port: int,
     *     domain: ?string,
     *     certificate: array<string, mixed>|null
     * } $context
     */
    public static function panelDomainCard(array $context): string
    {
        $domain = $context['domain'] ?? null;
        $certificate = $context['certificate'] ?? null;
        $publicIp = $context['public_ip'] ?? null;

        $details = [];

        if ($domain !== null) {
            $details[] = ['label' => 'Domínio', 'value' => $domain, 'copyable' => true];
            $details[] = ['label' => 'URL de acesso', 'value' => $context['access_url'], 'copyable' => true];
        } else {
            $details[] = ['label' => 'Perfil', 'value' => 'IP (sem TLS)'];
            $details[] = ['label' => 'URL de acesso', 'value' => $context['access_url'], 'copyable' => true];
        }

        if ($publicIp !== null && $publicIp !== '') {
            $details[] = [
                'label' => 'IP público',
                'value' => $publicIp . ' (' . self::publicIpSourceLabel((string) $context['public_ip_source']) . ')',
            ];
        }

        $details[] = ['label' => 'Porta do painel', 'value' => (string) $context['port']];

        if ($domain !== null) {
            $details[] = [
                'label' => 'Certificado',
                'value' => self::certificateLabel($certificate),
            ];
        }

        $warning = '';

        if ($domain === null) {
            $warning = self::alert(
                'O acesso por IP trafega em texto claro: qualquer um no caminho da rede lê a senha do painel. '
                . 'Restrinja a origem ao seu IP ou cadastre um domínio para ativar o TLS.',
                'danger'
            );
        } elseif ($certificate === null) {
            $warning = self::alert(
                'O certificado ainda está sendo emitido. O painel já responde pelo domínio, mas o navegador '
                . 'vai avisar sobre o certificado até a emissão terminar.',
                'warning'
            );
        }

        $remove = '';

        if ($domain !== null) {
            $remove = '<div class="mt-4 flex flex-wrap items-center gap-3">'
                . '<button type="button" class="btn btn-ghost btn-sm" data-proxy-remove="'
                . View::escape($domain) . '">Remover domínio do painel</button>'
                . '<span class="text-[12px] text-base-content/50">O acesso por IP continua funcionando.</span>'
                . '</div>';
        }

        $action = '<button type="button" class="btn btn-sm bg-base-content text-base-100"'
            . ' data-proxy-open data-proxy-target="panel">Adicionar domínio</button>';

        $detailsHtml = self::detailPanel($details);

        return <<<HTML
        <section class="tp-card mt-6" data-panel-domain>
            <header class="tp-card-header">
                <div>
                    <h2 class="tp-card-title">Domínio do painel</h2>
                    <p class="tp-card-subtitle">Endereço pelo qual este painel é acessado.</p>
                </div>
                {$action}
            </header>
            <div class="tp-card-body">
                <div class="mt-0">{$warning}</div>
                <div class="mt-4">{$detailsHtml}</div>
                {$remove}
            </div>
        </section>
        HTML;
    }

    /**
     * O texto que explica de onde veio o IP público.
     */
    private static function publicIpSourceLabel(string $source): string
    {
        return match ($source) {
            'externo', 'cache' => 'consulta externa',
            'requisição' => 'observado na requisição',
            'interface' => 'interfaces locais',
            default => 'origem desconhecida',
        };
    }

    /**
     * O estado do certificado em uma linha.
     *
     * @param array<string, mixed>|null $certificate
     */
    private static function certificateLabel(?array $certificate): string
    {
        if ($certificate === null) {
            return 'em emissão';
        }

        $issuer = (string) ($certificate['issuer'] ?? '');
        $expiresAt = (string) ($certificate['expiresAt'] ?? '');

        $label = 'emitido';

        if ($issuer !== '' && $issuer !== 'desconhecido') {
            $label .= ' por ' . $issuer;
        }

        if ($expiresAt !== '') {
            $label .= ' · válida até ' . $expiresAt;
        }

        if (isset($certificate['expiresIn'])) {
            $expiresIn = (int) $certificate['expiresIn'];
            $days = (int) floor($expiresIn / 86400);

            if ($days < 0) {
                $label .= ' · venceu há ' . abs($days) . ' dia' . (abs($days) === 1 ? '' : 's');
            } elseif ($expiresIn < 86400) {
                // O certificado interno do proxy vive poucas horas: dizer
                // "vence hoje" seria enganoso, e a hora é o número honesto.
                $hours = max(1, (int) ceil($expiresIn / 3600));

                $label .= ' · vence em ' . $hours . ' hora' . ($hours === 1 ? '' : 's');
            } elseif ($days === 0) {
                $label .= ' · vence hoje';
            } else {
                $label .= ' · vence em ' . $days . ' dia' . ($days === 1 ? '' : 's');
            }
        }

        return $label;
    }

    /**
     * O pedido de confirmação de senha.
     *
     * A emissão de certificado exige reautenticação (RNF-08): o servidor
     * recusa a publicação até que a senha do administrador seja reconfirmada.
     * O bloco fica no painel, e não dentro do wizard, porque a remoção de um
     * domínio também passa por ele.
     */
    public static function proxyReauthBlock(): string
    {
        return <<<'HTML'
        <div class="mt-4" data-proxy-reauth hidden>
            <div class="tp-alert tp-alert-warning">
                Esta operação exige a confirmação da senha do administrador. A marca vale por 15 minutos.
            </div>
            <div class="mt-3 flex flex-wrap items-end gap-2">
                <label class="block grow">
                    <span class="mb-1.5 block text-[13px] font-medium">Senha do administrador</span>
                    <input type="password" name="reauth_password" data-proxy-reauth-password
                        autocomplete="current-password" class="input w-full" />
                </label>
                <button type="button" class="btn btn-sm bg-base-content text-base-100" data-proxy-reauth-confirm>
                    Confirmar
                </button>
                <button type="button" class="btn btn-ghost btn-sm" data-proxy-reauth-cancel>
                    Cancelar
                </button>
            </div>
            <div class="mt-3" data-proxy-reauth-error hidden></div>
        </div>
        HTML;
    }

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    public static function table(array $headers, array $rows): string    {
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

        $class = match ($kind) {
            'danger' => 'tp-alert tp-alert-danger',
            'warning' => 'tp-alert tp-alert-warning',
            default => 'tp-alert',
        };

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

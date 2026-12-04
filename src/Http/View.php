<?php

declare(strict_types=1);

namespace Panel\Http;

use Panel\Auth\User;

/**
 * Renderização das telas do painel.
 *
 * Os tokens seguem docs/ui-reference.md. A interface completa entra na Fase 3;
 * por enquanto o shell existe para que sessão, RBAC e auditoria sejam
 * exercitáveis de ponta a ponta.
 */
final class View
{
    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function login(?string $error, string $csrfToken, string $next = ''): string
    {
        $errorHtml = $error === null
            ? ''
            : '<p class="alert" role="alert">' . self::escape($error) . '</p>';

        $nextInput = $next === ''
            ? ''
            : '<input type="hidden" name="next" value="' . self::escape($next) . '" />';

        return self::layout('Entrar', <<<HTML
        <main class="card auth">
            <span class="pill"><span class="dot"></span> TinyPanel</span>
            <h1>Entrar no painel</h1>
            <p class="muted">Use as credenciais administrativas do host.</p>
            {$errorHtml}
            <form method="post" action="/login" autocomplete="on">
                <input type="hidden" name="_token" value="{$csrfToken}" />
                {$nextInput}
                <label for="email">E-mail</label>
                <input id="email" name="email" type="email" required autofocus autocomplete="username" />
                <label for="password">Senha</label>
                <input id="password" name="password" type="password" required autocomplete="current-password" />
                <button type="submit">Entrar</button>
            </form>
        </main>
        HTML);
    }

    public static function setup(?string $error, string $csrfToken): string
    {
        $errorHtml = $error === null
            ? ''
            : '<p class="alert" role="alert">' . self::escape($error) . '</p>';

        return self::layout('Configuração inicial', <<<HTML
        <main class="card auth">
            <span class="pill"><span class="dot"></span> Configuração inicial</span>
            <h1>Criar conta de administrador</h1>
            <p class="muted">Nenhum usuário existe ainda. Crie a conta que administer o painel.</p>
            {$errorHtml}
            <form method="post" action="/setup" autocomplete="on">
                <input type="hidden" name="_token" value="{$csrfToken}" />
                <label for="name">Nome</label>
                <input id="name" name="name" type="text" required autofocus autocomplete="name" />
                <label for="email">E-mail</label>
                <input id="email" name="email" type="email" required autocomplete="username" />
                <label for="password">Senha</label>
                <input id="password" name="password" type="password" required minlength="12" autocomplete="new-password" />
                <p class="hint">Use pelo menos 12 caracteres.</p>
                <button type="submit">Criar administrador</button>
            </form>
        </main>
        HTML);
    }

    /**
     * @param array<string, mixed> $info
     */
    public static function dashboard(User $user, array $info): string
    {
        $rows = '';

        foreach ($info as $label => $value) {
            $rows .= '<dt>' . self::escape((string) $label) . '</dt>'
                . '<dd>' . self::escape((string) $value) . '</dd>';
        }

        return self::layout('Visão geral', <<<HTML
        <main class="card wide">
            <span class="pill"><span class="dot"></span> Painel operacional</span>
            <h1>Olá, {$user->name}</h1>
            <p class="muted">Papel: <span class="mono">{$user->role}</span> · {$user->email}</p>
            <dl class="facts">{$rows}</dl>
            <form method="post" action="/logout">
                <input type="hidden" name="_token" value="{$info['_csrf']}" />
                <button type="submit" class="secondary">Sair</button>
            </form>
        </main>
        HTML);
    }

    public static function forbidden(): string
    {
        return self::layout('Acesso negado', <<<'HTML'
        <main class="card auth">
            <span class="pill danger"><span class="dot"></span> 403</span>
            <h1>Acesso negado</h1>
            <p class="muted">Seu papel não permite esta operação. Peça a um administrador.</p>
        </main>
        HTML);
    }

    public static function sessionExpired(): string
    {
        return self::layout('Sessão expirada', <<<'HTML'
        <main class="card auth">
            <span class="pill danger"><span class="dot"></span> 401</span>
            <h1>Sessão expirada</h1>
            <p class="muted">Entre novamente para continuar.</p>
            <a class="button" href="/login">Entrar</a>
        </main>
        HTML);
    }

    private static function layout(string $title, string $content): string
    {
        $safeTitle = self::escape($title);

        return <<<HTML
        <!DOCTYPE html>
        <html lang="pt-BR" class="dark">
        <head>
            <meta charset="UTF-8" />
            <meta name="viewport" content="width=device-width, initial-scale=1.0" />
            <title>{$safeTitle} · TinyPanel</title>
            <style>
                :root { color-scheme: dark; }
                * { box-sizing: border-box; }
                body {
                    margin: 0;
                    min-height: 100vh;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    padding: 24px;
                    background: #0A0D12;
                    color: #F1F5F9;
                    font-family: Inter, system-ui, -apple-system, "Segoe UI", sans-serif;
                    font-size: 14px;
                }
                .card {
                    width: min(560px, 100%);
                    background: #111620;
                    border: 1px solid #1F293A;
                    border-radius: 12px;
                    padding: 32px;
                }
                .card.wide { width: min(760px, 100%); }
                .card.auth { text-align: left; }
                h1 { margin: 0 0 4px; font-size: 20px; letter-spacing: -0.01em; }
                p { margin: 0 0 20px; }
                .muted { color: #94A3B8; }
                .hint { color: #94A3B8; font-size: 12px; margin: 6px 0 0; }
                .mono, .facts dd { font-family: "JetBrains Mono", ui-monospace, "SFMono-Regular", monospace; }
                .pill {
                    display: inline-flex; align-items: center; gap: 8px;
                    padding: 6px 12px; border-radius: 9999px; margin-bottom: 20px;
                    background: rgba(34, 197, 94, 0.10); border: 1px solid rgba(34, 197, 94, 0.20);
                    color: #34D399; font-size: 12px; font-weight: 500;
                }
                .pill.danger { background: rgba(239, 68, 68, 0.10); border-color: rgba(239, 68, 68, 0.25); color: #F87171; }
                .dot { width: 8px; height: 8px; border-radius: 9999px; background: currentColor; }
                .alert {
                    background: rgba(239, 68, 68, 0.10);
                    border: 1px solid rgba(239, 68, 68, 0.25);
                    color: #F87171;
                    padding: 10px 12px; border-radius: 8px; font-size: 13px;
                }
                label { display: block; margin: 14px 0 6px; font-size: 13px; font-weight: 500; }
                input {
                    width: 100%; padding: 10px 12px; font-size: 14px;
                    background: #0A0D12; color: #F1F5F9;
                    border: 1px solid #1F293A; border-radius: 8px;
                }
                input:focus { outline: none; border-color: #3B82F6; }
                button, .button {
                    display: inline-block; margin-top: 20px; padding: 10px 16px;
                    font-size: 14px; font-weight: 500; font-family: inherit;
                    background: #F1F5F9; color: #0A0D12;
                    border: 1px solid #F1F5F9; border-radius: 8px; cursor: pointer;
                    text-decoration: none;
                }
                button.secondary { background: transparent; color: #94A3B8; border-color: #1F293A; }
                .facts { display: grid; grid-template-columns: 160px 1fr; gap: 12px 16px; margin: 24px 0 0; font-size: 13px; }
                .facts dt { color: #94A3B8; }
                .facts dd { margin: 0; }
            </style>
        </head>
        <body>
            {$content}
        </body>
        </html>
        HTML;
    }
}

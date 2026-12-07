# TinyPanel

Painel administrativo single-node para VPS Linux enxuta (1–4 GB de RAM), dark-first e no estilo Runway.

- **Runtime:** FrankenPHP em **Worker mode** com **PHP 8.6** (binário estático fixado, sem PHP-FPM e sem Node.js no host)
- **Servidor HTTP:** Caddy integrado ao FrankenPHP, com arquivo Caddy próprio e gerenciado pelo painel
- **Banco:** SQLite em WAL mode
- **Frontend:** Tailwind CSS, DaisyUI, Alpine.js e HTMX, compilados no release
- **Tempo real:** SSE para métricas e logs (o console WebSocket não faz parte da versão `v0.1.0`)
- **Cargas:** Docker Compose na rede interna `panel_internal_net`

## Requisitos

| Item | Requisito |
| :--- | :--- |
| Distribuição | Ubuntu 22.04 / 24.04 LTS ou Debian 12 |
| Arquitetura | `amd64` ou `arm64` |
| Memória | 1 GB (mínimo validado em Fase 8) |
| Rede | portas `8080/tcp` (perfil por IP) e `80`/`443/tcp` (perfil por domínio) |

## Instalação

```bash
curl -fsSL https://raw.githubusercontent.com/edsongalvao/painel/main/deploy/install.sh | sudo -E bash
```

Para produção, use sempre uma tag publicada — o instalador baixa o artefato e valida o `SHA256SUMS`:

```bash
PANEL_REF=vX.Y.Z
curl -fsSL "https://raw.githubusercontent.com/edsongalvao/painel/${PANEL_REF}/deploy/install.sh" |
  sudo -E env PANEL_REF="$PANEL_REF" bash
```

O instalador é **idempotente**: reexecutá-lo não duplica usuário, diretórios, unidade `systemd` nem regra de `sudoers`.

Variáveis reconhecidas: `PANEL_REF`, `PANEL_REPO`, `PANEL_DIR` (padrão `/opt/tinypanel`), `PANEL_PORT` (padrão `8080`).

## Acesso

A instalação publica o painel no **perfil por IP**, sem depender de DNS ou de certificado:

```
http://<ip-publico>:8080
```

O instalador imprime a URL e as credenciais administrativas ao final — a senha é gerada na instalação e exibida **uma única vez**. O painel exige sessão válida em todas as rotas, exceto `/health` (usado pelo instalador para verificar a prontidão).

Esse acesso trafega em texto claro — o painel mantém o aviso visível e oferece o **perfil por domínio**, com verificação de DNS e emissão automática de TLS, em `Domínios → Domínios personalizados`. A ação **restringir a origem ao seu IP** (regra UFW) ainda não existe nesta versão: o UFW é apenas lido para exibir o estado. Para restringir a origem agora, use a firewall do provedor ou um proxy no host.

### Contas e sessão

| Papel | Permissões |
| :--- | :--- |
| `admin` | todas, incluindo `exposure.manage`, `users.manage`, `firewall.manage`, `ssh.manage` e `console.access` (permissão reservada: o console WebSocket não faz parte desta versão) |
| `operator` | `telemetry.view`, `logs.view`, `app.save`, `container.control`, `maintenance.run` |

A sessão dura 12 horas e expira após 2 horas sem atividade. Ações sensíveis exigem **reautenticação por senha**, válida por 15 minutos.

### CLI

```bash
php bin/panel-cli.php user:create --email=admin@exemplo.com --name=Administrador
php bin/panel-cli.php user:list
php bin/panel-cli.php user:password --email=admin@exemplo.com
php bin/panel-cli.php session:revoke --email=admin@exemplo.com
php bin/panel-cli.php audit:list --limit=25
php bin/panel-cli.php migrate
```

## Estrutura

```text
bin/          scripts de linha de comando, CLI e wrapper privilegiado
config/       Caddyfile gerenciado e unidades systemd
deploy/       instalador e runtime fixado
docs/         PRD, plano, checklist e referência de layout
public/       front controller e assets compilados
src/          código da aplicação (PSR-4, namespace Panel\)
tests/        testes de fumaça e verificadores de fase
```

## Desenvolvimento local

```bash
composer install
php -S 127.0.0.1:8080 -t public public/index.php
```

Verificações:

```bash
php tests/smoke.php          # 13 verificações do ciclo de requisição
php tests/phase2.php         # 70 verificações de sessão, RBAC, CSRF e auditoria
php tests/phase3.php         # 110 verificações de interface, tokens, assets e navegação
php tests/phase4.php         # 119 verificações de drill-down e telemetria
php tests/phase6.php         # 131 verificações de variáveis cifradas em repouso
php tests/deploy.php         # 118 verificações do wizard de deploy
php tests/proxy.php          # 195 verificações do proxy gerenciado
php bin/verify-phase1.php    # 40 verificações de estrutura e runtime
bash -n deploy/install.sh    # sintaxe do instalador
```

Verificações que exigem o host em execução (leem as credenciais do ambiente):

```bash
PANEL_URL=http://127.0.0.1:8080 PANEL_EMAIL=admin@exemplo.com PANEL_PASSWORD='...' \
  php bin/verify-sse.php

PANEL_URL=http://127.0.0.1:8080 PANEL_EMAIL=admin@exemplo.com PANEL_PASSWORD='...' \
  php bin/verify-memory.php --minutes=20 --require-1gb
```

Fora de um host com PHP 8.6, as verificações exigem a variável de escape:

```bash
PANEL_ALLOW_UNSUPPORTED_PHP=1 php bin/verify-phase1.php
```

O caminho de release tem dois scripts próprios: `bin/build-release.sh` gera o artefato `dist/tinypanel-<tag>.tar.gz` junto do `dist/SHA256SUMS`, e `bin/verify-release.sh` confere o código-fonte e o artefato. O procedimento completo está em [docs/release.md](./docs/release.md).

O runtime de produção é o PHP 8.6 embutido no FrankenPHP fixado em [deploy/runtime.lock](./deploy/runtime.lock); a versão e o checksum são validados pelo instalador antes de a unidade ser ativada.

## Segurança

- O processo do painel roda como `panel-user`, sem `root`.
- A chave de ambiente fica em `/etc/tinypanel/env.key`, com permissão `0600` e fora do webroot.
- Comandos privilegiados passam por `/usr/local/bin/panel-wrapper`, com allowlist de subcomandos e `sudoers` validado por `visudo -cf`.
- **Atenção:** o acesso ao socket do Docker (`/var/run/docker.sock`) equivale a **privilégio de root na máquina. O painel trata esse acesso como elevação de privilégio, e não como isolamento: qualquer compromised no processo do painel deve ser considerado comprometimento total do host.
- Respostas de erro não expõem stack trace, caminhos internos ou conteúdo do `.env`.

## Documentação

| Documento | Conteúdo |
| :--- | :--- |
| [docs/prd.md](./docs/prd.md) | requisitos, decisões e critérios de aceite |
| [docs/plan.md](./docs/plan.md) | fases de implementação e riscos |
| [docs/todo.md](./docs/todo.md) | checklist operacional |
| [docs/ui-reference.md](./docs/ui-reference.md) | tokens, shell e padrões de tela |
| [docs/release.md](./docs/release.md) | validação, artefato, atualização e rollback |

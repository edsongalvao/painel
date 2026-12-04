# VPS Admin

Painel administrativo single-node para Ubuntu 22.04/24.04 LTS e Debian 12.

## Arquitetura da Fase 1

- FrankenPHP PHP 8.4 ou superior (série 8.x) em Worker mode
- Caddy integrado
- SQLite em WAL mode
- Execução por `systemd` como `panel-user`
- Docker e Docker Compose Plugin
- Assets locais sem Node.js no host
- Binário FrankenPHP fixado em `v1.14.1` (PHP 8.6 embutido) e validado por checksum; o instalador aceita PHP 8.4 ou superior (série 8.x)

## Instalação

Durante a instalação, o usuário não-root que invocou `sudo` será o alvo padrão do gerenciamento de chaves públicas. Quando o instalador roda diretamente como `root`, ele usa o primeiro usuário humano com shell válido e, se não houver, o próprio `root`. Para selecionar outro usuário existente, defina `PANEL_SSH_USER` antes de executar o instalador.

```bash
curl -fsSL https://raw.githubusercontent.com/edsongalvao/painel/main/deploy/install.sh | sudo -E bash
```

Esse comando usa `main`, uma referência mutável apropriada para instalação de desenvolvimento. Para produção, fixe uma tag estável conforme [docs/release.md](docs/release.md).

O padrão serve o painel em todas as interfaces na porta `8080`. O instalador libera `8080/tcp` no UFW quando ele está instalado e não altera Caddy/Nginx ou certificados existentes de outros serviços. Se o provedor mantiver um firewall externo, libere `8080/tcp` nele também. Como a exposição padrão é HTTP sem TLS, use senha forte e restrinja o acesso quando possível; para produção, publique o painel atrás de um proxy TLS confiável.

> **Privilégio Docker:** o processo do painel recebe acesso ao grupo `docker` para operar containers e executar manutenção. Acesso ao socket Docker equivale, na prática, a privilégio de root na VPS; restrinja o acesso ao painel e ao servidor.

## Variáveis opcionais

```bash
PANEL_REPO=edsongalvao/painel
PANEL_REF=main
PANEL_DIR=/opt/vps-panel
PANEL_PORT=8080
FRANKENPHP_VERSION=v1.14.1
```

## Verificação

```bash
bash bin/verify-release.sh
systemctl status vps-panel.service
systemctl status vps-panel-console.service
curl -fsS http://127.0.0.1:8080/health
```

Manutenção manual: `php bin/maintenance-cli.php --backup`, `--prune` ou `--all`. O instalador agenda `--all` diariamente às 03:15 como usuário `panel-user`, com trava contra execuções concorrentes; a rotina grava resultados em `audit_logs` e envia a saída ao syslog.

Atualização, rollback e preparação de artefatos versionados estão descritos em [docs/release.md](docs/release.md). Para produção, defina `PANEL_REF` como uma tag estável publicada; `main` é uma referência mutável de desenvolvimento.

## Console WebSocket

O console usa xterm.js 5.5.0 e addon-fit 0.10.0 locais e um serviço Ratchet separado, acessível somente em `127.0.0.1:8081` e encaminhado pelo Caddy em `/console/ws`. O HTTP do painel escuta em todas as interfaces na porta configurada, enquanto o WebSocket permanece restrito ao loopback. O serviço exige cookie de sessão válido, papel `admin`, validação de `Origin` e reautenticação com senha; cada conexão expira após 15 minutos e é encerrada ao invalidar a sessão ou fazer logout. Início, fim, tentativas falhas e comandos são registrados em `audit_logs`.

O console **não é um shell arbitrário**. A lista permitida é `help`, `clear`, `uptime`, `df -h`, `free -h`, `docker ps`, `docker stats` e `systemctl is-active vps-panel.service`; comandos são executados com argumentos fixos, sem shell, limite de 10 segundos e saída limitada. O instalador disponibiliza o serviço `vps-panel-console.service` e instala dependências PHP via Composer.

## Segurança

O Caddy limita corpos de requisição a 64 KiB, desativa uploads PHP, aplica cabeçalhos de segurança e redige URIs nos logs de acesso para não registrar parâmetros de consulta. A política CSP permite `unsafe-eval` porque o build padrão local do Alpine.js avalia expressões de template; remova essa exceção somente ao migrar e validar o build CSP do Alpine. Novos deploys injetam variáveis no processo `docker compose up` por nomes temporários `PANEL_DEPLOY_ENV_n` e não as persistem em `.env` ou no YAML; a cópia persistida no SQLite é cifrada. Deploys criados por versões anteriores podem manter `.env` em texto claro; a migração segura desses arquivos ainda está pendente. Senhas de bancos também são passadas ao Docker por ambiente do processo, não por argumentos visíveis na lista de processos. A API de inspeção retorna apenas campos necessários e não expõe `Config.Env`. O daemon Docker ainda mantém as variáveis de containers em seus metadados, acessíveis a quem tem o privilégio equivalente a root do grupo `docker`.

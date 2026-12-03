# Plano de Implementação — Painel Administrativo da VPS

**Versão:** 1.0
**Data:** 2026-12-03
**Base funcional:** docs/prd.md
**Revisão de arquitetura:** Esta versão substitui a execução clássica do PRD pelo FrankenPHP PHP 8.4 ou superior (série 8.x) em Worker mode.

---

## 1. Objetivo

Entregar um painel administrativo single-node, leve e dark-first para Ubuntu 22.04/24.04 LTS e Debian 12, utilizando:

- **Frontend:** Alpine.js, HTMX, Tailwind CSS e DaisyUI
- **Backend:** FrankenPHP com PHP 8.4 ou superior (série 8.x) em Worker mode
- **Tempo real:** SSE para logs e métricas; WebSocket isolado para o TTY
- **Banco:** SQLite em WAL mode
- **Distribuição:** binário único FrankenPHP e assets compilados
- **Instalação:** script `install.sh` executável diretamente por `curl`
- **Carga gerenciada:** Docker Engine e Docker Compose Plugin

O plano agrupa entregáveis em fases macro; o checklist operacional em [todo.md](./todo.md) detalha a execução em 12 fases.

---

## 2. Premissas e decisões arquiteturais

| Tema | Decisão |
| :--- | :--- |
| Runtime do painel | FrankenPHP PHP 8.4 ou superior (série 8.x) em Worker mode |
| Serviço HTTP | Caddy integrado ao FrankenPHP |
| Processo | `panel-user`, sem `root`, gerenciado por `systemd` |
| Persistência | SQLite em WAL mode e diretórios restritos |
| Frontend | Assets locais compilados no processo de release |
| Tempo real de leitura | SSE |
| Tempo real de terminal | WebSocket isolado com reautenticação |
| Cargas Docker | Docker Compose em rede `panel_internal_net` |
| Proxy de aplicações | Separado do servidor HTTP do painel |
| Distribuição | Binário único FrankenPHP com assets incorporados ou empacotados no mesmo release |
| Atualização | Versão FrankenPHP fixa, checksum validado e procedida por release |

O painel não pode substituir um Caddy, Nginx ou proxy já instalado. Mudanças de proxy são feitas apenas quando o plano de implantação confirma que não haverá conflito.

---

## 3. Fases

### Fase 1 — Base distribuível e runtime

**Objetivo:** produzir uma instalação idempotente que inicia o painel pelo binário FrankenPHP/PHP 8.4 ou superior (série 8.x).

**Entregáveis**

- Estrutura PSR-4 com `declare(strict_types=1);`
- Front controller compatível com Worker mode
- Configuração de Caddy/FrankenPHP fora do webroot
- Binário único com assets compilados
- Unidade `systemd/vps-panel.service`
- Usuário `panel-user`
- Diretórios protegidos para banco, configuração e chave AES
- Script `deploy/install.sh`
- Wrapper mínimo para operações privilegiadas

**Dependências**

- Definição dos caminhos oficiais de instalação
- Definição da política de release e checksum
- Disponibilidade de PHP 8.4 ou superior (série 8.x) e extensões exigidas pelo FrankenPHP

**Critério de saída**

- A instalação completa em Ubuntu 22.04/24.04 e Debian 12
- A execução não depende de PHP-FPM
- PHP 8.4 ou superior (série 8.x) e extensões obrigatórias são validados antes da ativação
- A unidade inicia pelo FrankenPHP Worker mode
- Reexecutar o instalador não duplica usuário, unidade ou arquivos

---

### Fase 2 — Segurança, sessão e banco

**Objetivo:** disponibilizar login seguro e persistência compatível com processos reutilizados no Worker mode.

**Entregáveis**

- Setup inicial da conta `admin`
- Login por sessão persistida em SQLite
- Cookie `HttpOnly`, `SameSite=Lax` e parâmetros seguros conforme HTTPS
- Logout e expiração de sessão
- RBAC `admin` e `operator`
- Gate com permissões nomeadas
- Proteção CSRF em todas as mutações
- Audit log estruturado
- Migrações SQLite com WAL mode
- Testes de reset de estado entre workers

**Tabelas mínimas**

- `users`
- `sessions`
- `audit_logs`
- `apps`
- `databases`
- `firewall_rules`
- `metric_samples`

**Critério de saída**

- Sessões sobrevivem a várias requisições e reinicializações de worker
- Nenhum estado de sessão fica dependente de memória do processo
- Operações críticas exigem CSRF válido
- `operator` recebe 403 nas ações administrativas
- Auditoria registra usuário, ação, alvo, IP e detalhes

---

### Fase 3 — Interface Runway

**Objetivo:** construir o shell administrativo responsivo a partir de docs/template.html.

**Entregáveis**

- Layout dark-first inspirado em Runway
- Navegação desktop e mobile
- Tema claro/escuro
- Tailwind CSS e DaisyUI compilados no release
- Alpine.js para estados locais e wizard
- HTMX para navegação parcial e formulários
- Componentes de cards, drawers, modais e tabela
- Estados de carregamento, sucesso, erro e vazio
- Tokens de layout consistentes

**Critério de saída**

- Todas as páginas principais são operáveis sem SPA ou processo Node.js no host
- Interações críticas usam HTMX ou Alpine.js sem refresh desnecessário
- Assets são encontrados no release sem CDN obrigatória

---

### Fase 4 — Dashboard e telemetria em tempo real

**Objetivo:** observar o host e os serviços sem polling HTTP agressivo.

**Entregáveis**

- CPU, RAM, swap, disco e load average
- Status do FrankenPHP/painel
- Status do Docker Engine
- Status do proxy configurado
- Status do UFW
- SSE para atualização contínua
- Histórico compacto de 24 horas
- Uma amostra por minuto no máximo
- Alertas em RAM ou disco `>= 80%`
- Exportação diagnóstica JSON

**Critério de saída**

- SSE reconecta com backoff sem duplicar consumidores
- Métricas não acumulam memória ou processos
- Retenção de 24 horas é aplicada
- Falhas de leitura são exibidas sem expor caminhos internos

---

### Fase 5 — Deploy de aplicações e proxy

**Objetivo:** permitir deploy Docker Compose guiado e seguro.

**Entregáveis**

- Wizard em Alpine.js
- Fluxo `proxy`, `compose` e `static_php`
- Presets `php-frankenphp`, `node-api`, `python-asgi` e `queue-worker`
- Rede isolada `panel_internal_net`
- Geração de Compose
- Configuração de domínio e portas
- SSL automático opcional
- Detecção de conflito de portas
- Proteção contra alterações silenciosas do proxy do painel
- Variáveis `.env` criptografadas com AES-256-GCM
- Máscara/revelação controlada na interface

**Critério de saída**

- Cada preset cria um Compose válido
- Aplicações não compartilham arquivos ou configuração do painel
- Conflitos de porta bloqueiam a ativação
- Segredos não aparecem em respostas, logs ou HTML
- Rede interna impede exposição de serviços indevidamente

---

### Fase 6 — Bancos, firewall e manutenção

**Objetivo:** cobrir os recursos administrativos de infraestrutura.

**Entregáveis**

- PostgreSQL, MySQL e Redis em Docker
- Senhas aleatórias e volumes persistentes
- Credenciais criptografadas
- Regras UFW `allow`, `deny` e `delete`
- Trava contra bloqueio ou remoção da porta SSH ativa
- Cadastro e revogação de chaves SSH
- Visualizador de syslog, auth e logs Docker
- CLI de manutenção `--backup`, `--prune` e `--all`
- Retenção de 7 dias
- Auditoria dos dumps e prunes

**Critério de saída**

- A porta SSH ativa nunca pode ser removida por uma ação normal
- Comandos privilegiados passam pelo wrapper com entrada validada
- Dumps e prunes executam fora do ciclo de vida web
- Eventos de manutenção aparecem em `audit_logs`

---

### Fase 7 — Console web

**Objetivo:** oferecer terminal controlado para administradores.

**Entregáveis**

- xterm.js
- Serviço Ratchet isolado em `127.0.0.1:8081`, publicado pelo Caddy em `/console/ws`
- Reautenticação por senha
- Sessão de console válida por 15 minutos
- Lista branca de comandos somente leitura, sem shell arbitrário
- Auditoria de início, fim e comandos
- Encerramento automático por tempo ou logout

**Critério de saída**

- Apenas `admin` acessa o console
- Reautenticação expira em 15 minutos
- Comandos fora da lista branca são rejeitados
- Conexões usam autenticação, CORS/origin e limites de processo

---

### Fase 8 — Hardening, validação e release

**Objetivo:** provar segurança, estabilidade e idempotência e preparar releases reproduzíveis.

**Entregáveis**

- Testes automatizados por módulo
- Teste de reinício e degradação do Worker mode
- Teste de SQLite sob leitura/escrita concorrente
- Teste de SSE e WebSocket
- Verificação de permissões
- Teste de execução em 1 GB de RAM
- Artefato versionado `vMAJOR.MINOR.PATCH` gerado da tag Git
- `SHA256SUMS` publicado junto ao artefato e validado pelo instalador
- Notas de release, atualização e rollback documentados
- Script de validação local `bin/verify-release.sh`

**Critério de saída**

- `php -l` aprovado em todos os arquivos PHP
- `bash -n` aprovado nos scripts Shell
- `visudo -cf` aprovado
- Nenhum trace, segredo ou caminho interno em produção
- Processo não cresce continuamente durante o teste configurado
- Release oferece checksum validado e rollback documentado

---

## 4. Ordem de dependências

1. Instalação e runtime FrankenPHP
2. Banco SQLite e migrações
3. Sessão, CSRF e RBAC
4. Shell da interface
5. Telemetria e SSE
6. Deploy Docker e proxy
7. Bancos e manutenção
8. Console WebSocket
9. Hardening e release

Console, proxy avançado e prescrições de deploy não devem ser iniciados antes de a sessão e o worker persistente serem validados.

---

## 5. Comandos de instalação previstos

```bash
curl -fsSL https://raw.githubusercontent.com/avantiphp/vpsadmin/main/deploy/install.sh | sudo -E bash
```

FrankenPHP pode ser instalado pelo mecanismo oficial fornecido pelo produto:

```bash
curl -fsSL https://frankenphp.dev/install.sh | sh
```

O release do painel deve fixar uma versão FrankenPHP compatível com PHP 8.4 ou superior (série 8.x) e validar integridade antes de registrar a unidade.

---

## 6. Estrutura alvo

```text
deploy/
  install.sh
public/
  assets/
  index.php
src/
  Auth/
  Console/
  Database/
  Docker/
  Firewall/
  Metrics/
  Proxy/
  Security/
  Telemetry/
bin/
  maintenance-cli.php
  panel-wrapper.sh
config/
  Caddyfile
  frankenphp-worker.php
  systemd/
docs/
  prd.md
  template.html
  plan.md
  todo.md
tests/
```

---

## 7. Riscos

| Risco | Mitigação |
| :--- | :--- |
| Estado perdido ou vazamento entre workers | Reinicialização explícita de estado por requisição e testes de persistência |
| SQLite bloqueado sob concorrência | WAL mode, pragmas configurados, timeout e transações curtas |
| WebSocket ou SSE consumir demais | Limites por usuário, backpressure, reconexão e encerramento por tempo |
| Wrapper privilegiado ser explorado | Argumentos tipados, allowlist, validação e sudoers mínimo |
| Proxy existente ser sobrescrito | Verificação de portas e arquivo; jamais substituir silenciosamente |
| Docker.sock conceder privilégio elevado | Documentar o risco e limitar operações ao wrapper |
| Assets incompletos no binário | Build/empacotamento versionado com verificação de release |

---

## 8. Critérios gerais de conclusão

1. Instalação direta em uma linha funciona em distribuições suportadas.
2. O painel opera em FrankenPHP PHP 8.4 ou superior (série 8.x) em Worker mode pelo `systemd`.
3. Sessão, CSRF, RBAC e auditoria são persistentes e testados.
4. Dashboard usa SSE e console usa WebSocket isolado.
5. Deploy, banco, proxy, firewall e manutenção têm confirmação e auditoria.
6. Assets são distribuídos sem Node.js no host da VPS.
7. O SQLite usa WAL mode sem crescimento descontrolado.
8. Conflitos de proxy e porta não são sobrescritos.
9. Reinstalação é idempotente.
10. Teste em VPS de 1 GB comprova consumo estável.

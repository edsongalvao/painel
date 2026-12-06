# Plano de Implementação — Painel Administrativo da VPS

**Versão:** 1.1  
**Data:** 2026-12-04  
**Base funcional:** docs/prd.md (v1.4)  
**Revisão de arquitetura:** o FrankenPHP com PHP `^8.6` em Worker mode é o runtime oficial do painel; o modo clássico permanece apenas como mitigação documentada. A exposição passa a ter dois perfis — acesso por IP da VPS (padrão) e domínio gerenciado pelo próprio painel.

---

## 1. Objetivo

Entregar um painel administrativo single-node, leve e dark-first para Ubuntu 22.04/24.04 LTS e Debian 12, utilizando:

- **Frontend:** Alpine.js, HTMX, Tailwind CSS e DaisyUI
- **Backend:** FrankenPHP com PHP `^8.6` Worker mode
- **Tempo real:** SSE para logs e métricas; WebSocket isolado para o TTY
- **Banco:** SQLite em WAL mode
- **Distribuição:** binário único FrankenPHP e assets compilados
- **Instalação:** script `install.sh` executável diretamente por `curl`
- **Carga gerenciada:** Docker Engine e Docker Compose Plugin
- **Exposição:** acesso imediato por IP da VPS e, sob demanda, domínio próprio com TLS gerenciado pela interface

O plano agrupa entregáveis em 9 fases macro; o checklist operacional em [todo.md](./todo.md) detalha a execução em 13 fases.

---

## 2. Premissas e decisões arquiteturais

| Tema | Decisão |
| :--- | :--- |
| Runtime do painel | FrankenPHP com PHP `^8.6` em Worker mode (modo clássico apenas como mitigação) |
| Serviço HTTP | Caddy integrado ao FrankenPHP, com arquivo Caddy gerenciado pelo painel |
| Processo | `panel-user`, sem `root`, gerenciado por `systemd` |
| Persistência | SQLite em WAL mode e diretórios restritos |
| Frontend | Assets locais compilados no processo de release |
| Tempo real de leitura | SSE |
| Tempo real de terminal | WebSocket isolado com reautenticação |
| Cargas Docker | Docker Compose em rede `panel_internal_net` |
| Proxy de aplicações | Separado do servidor HTTP do painel, no mesmo arquivo Caddy gerenciado |
| Exposição padrão | Perfil IP (`http://<ip-publico>:<porta>`) sem DNS e sem certificado na instalação |
| Exposição avançada | Domínio cadastrado na interface, com verificação de DNS e TLS via ACME |
| Domínio do painel | Gerenciado em `Domínios → Domínios personalizados`; `admin` + reautenticação |
| Distribuição | Binário único FrankenPHP com assets incorporados ou empacotados no mesmo release |
| Atualização | Versão FrankenPHP fixa, checksum validado e procedida por release |

O painel não pode substituir um Caddy, Nginx ou proxy já instalado. Mudanças de proxy são feitas apenas quando o plano de implantação confirma que não haverá conflito. O painel escreve **exclusivamente** no seu próprio arquivo Caddy gerenciado (fora do webroot) e trata Caddy/Nginx de host como ambiente hostil a preservar.

---

## 3. Fases

### Fase 1 — Base distribuível e runtime

**Objetivo:** produzir uma instalação idempotente que inicia o painel pelo binário FrankenPHP/PHP `^8.6` e o publica por IP.

**Entregáveis**

- Estrutura PSR-4 com `declare(strict_types=1);`
- Front controller compatível com Worker mode
- Configuração de Caddy/FrankenPHP fora do webroot, com arquivo gerenciado separado do Caddy de host
- Binário único com assets compilados
- Unidade `systemd/tinypanel.service`
- Usuário `panel-user`
- Diretórios protegidos para banco, configuração e chave AES
- Script `deploy/install.sh`
- Wrapper mínimo para operações privilegiadas
- Publicação inicial em `http://<ip-publico>:<porta>` com aviso de tráfego em texto claro
- Detecção de IP público e impressão da URL de acesso ao final da instalação

**Dependências**

- Definição dos caminhos oficiais de instalação
- Definição da política de release e checksum
- Disponibilidade de PHP 8.6 ou superior na série 8.x e extensões exigidas pelo FrankenPHP

**Critério de saída**

- A instalação completa em Ubuntu 22.04/24.04 e Debian 12
- A execução não depende de PHP-FPM
- PHP `^8.6` e extensões obrigatórias são validados antes da ativação
- A unidade inicia pelo FrankenPHP Worker mode
- O painel responde pelo IP da VPS sem DNS nem certificado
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
- Gate com permissões nomeadas, incluindo `exposure.manage`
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
- `panel_domains`
- `settings`

**Critério de saída**

- Sessões sobrevivem a várias requisições e reinicializações de worker
- Nenhum estado de sessão fica dependente de memória do processo
- Operações críticas exigem CSRF válido
- `operator` recebe 403 nas ações administrativas
- Auditoria registra usuário, ação, alvo, IP e detalhes

---

### Fase 3 — Interface Runway

**Objetivo:** construir o shell administrativo responsivo a partir de docs/template.html, seguindo o modelo de layout definido em [ui-reference.md](./ui-reference.md).

**Entregáveis**

- Layout dark-first inspirado em Runway
- Tokens, anatomia do shell e padrões de tela conforme [ui-reference.md](./ui-reference.md)
- Navegação desktop e mobile
- Tema claro/escuro
- Tailwind CSS e DaisyUI compilados no release
- Alpine.js para estados locais e wizard
- HTMX para navegação parcial e formulários
- Componentes de cards, drawers, modais e tabela
- Seção `Domínios` com lista de subdomínios/domínios, estado (em uso/livre), busca e estado vazio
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
- SSE para atualização contínua, com heartbeat e reconexão com backoff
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
- Configuração de domínio e portas das aplicações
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

**Situação**

O fluxo `compose` e os quatro presets estão entregues, com as duas
propriedades do deploy travadas por teste: nenhum `.env` persistente e
nenhum valor no YAML — as variáveis viajam pela entrada padrão do wrapper
e entram no ambiente do processo do Compose. O caminho foi validado na VPS
com um container de verdade: a aplicação sobe, a variável chega ao
container e a aplicação responde na porta publicada.

O fluxo `proxy` também está entregue. A publicação de domínios acontece por
um **proxy gerenciado**, que é uma instância própria do Caddy: ela lê
apenas o Caddyfile do painel (`/etc/tinypanel/proxy/Caddyfile`) e roda na
unidade `tinypanel-proxy.service`, separada do runtime do painel. Um Caddy ou
Nginx já instalado no host nunca é lido, reescrito nem reiniciado — ele é
detectado, e a publicação é **bloqueada** enquanto a porta 80 ou 443 estiver
com outro serviço. O certificado é emitido pelo próprio proxy, por ACME, com
renovação automática; a remoção de um domínio tira o site do ar e preserva o
certificado em disco.

A **renovação manual** e o **alerta de vencimento** também estão entregues. O
alerta aparece dentro de 30 dias (âmbar) e dentro de 7 dias ou já vencido
(vermelho). A renovação exige `exposure.manage`, CSRF e reautenticação por
senha, e acontece **em segundo plano**: `POST /api/proxy/renew` devolve 202 e
agenda o trabalho no host, porque a renovação reinicia o proxy gerenciado e o
reinício derrubaria a requisição que a disparou. O wrapper guarda o
certificado atual, espera o emissor e só descarta o anterior quando o
certificado **novo** chega — se a emissão não vier, o anterior volta. O
painel lê o resultado do arquivo de estado do host, fecha a renovação no
banco e audita a conclusão uma única vez; o navegador acompanha por polling.

O fluxo `static_php` continua pendente.

---

### Fase 6 — Bancos, firewall e manutenção

**Objetivo:** cobrir os recursos administrativos de infraestrutura.

**Entregáveis**

- PostgreSQL, MySQL e Redis em Docker
- Senhas aleatórias e volumes persistentes
- Credenciais criptografadas
- Regras UFW `allow`, `deny` e `delete`
- Trava contra bloqueio ou remoção da porta SSH ativa
- Allowlist de origem para restringir o painel ao IP do administrador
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

### Fase 8 — Exposição por IP e domínio gerenciado

**Objetivo:** garantir que o painel é acessível pelo IP da VPS e, quando desejado, publicado em um domínio próprio com TLS, sem edição manual de arquivos.

**Entregáveis**

- Perfil IP instalado por padrão (`http://<ip-publico>:<porta>`), sem dependência de DNS
- Detecção de IP público, interfaces locais e URL de acesso em tempo real
- Aviso permanente de tráfego em texto claro e ação rápida "restringir ao meu IP" (regra UFW de origem)
- TLS opcional por IP via certificado autoassinado com SAN de IP, como opt-in explícito
- Seção `Domínios → Domínios personalizados`: cadastro, validação de FQDN, normalização IDN→punycode
- Verificação de propagação DNS (`A`/`AAAA` vs. IP público) com estado "aguardando propagação"
- Emissão de TLS via ACME (HTTP-01/TLS-ALPN-01) pelo Caddy integrado
- Escrita restrita ao arquivo Caddy gerenciado pelo painel, com preservação de Caddy/Nginx de host
- Detecção de conflito nas portas 80/443 antes de habilitar o perfil de domínio
- Persistência em `panel_domains` e `settings`; auditoria de criação, remoção, renovação e falhas
- Tabelas `proxy_sites` (o que o painel publicou) e `proxy_renewals` (o estado de cada renovação, reconciliado a partir do host)
- Remoção de domínio que devolve o painel ao perfil IP sem interromper o acesso
- Reautenticação por senha para alterar exposição ou domínio
- Alerta de certificado próximo do vencimento e renovação manual, com o certificado anterior preservado quando a emissão falha

**Critério de saída**

- O painel responde pelo IP logo após a instalação
- Um domínio apontando para o IP da VPS é detectado e servido com TLS válido
- Remover o domínio não derruba o acesso por IP
- Conflito de porta 80/443 é reportado e bloqueia a emissão sem interromper serviços existentes
- Nenhum arquivo de Caddy/Nginx de host é alterado
- Um certificado próximo do vencimento aparece como aviso na tela, e o certificado interno do proxy fica fora do alarme
- A renovação manual emite um certificado novo sem derrubar o acesso ao painel, e o resultado é auditado uma única vez
- Quando a emissão falha, o certificado anterior continua em vigor e o motivo fica visível

---

### Fase 9 — Hardening, validação e release

**Objetivo:** provar segurança, estabilidade e idempotência e preparar releases reproduzíveis.

**Entregáveis**

- Testes automatizados por módulo
- Teste de reinício e degradação do Worker mode
- Teste de SQLite sob leitura/escrita concorrente
- Teste de SSE e WebSocket
- Verificação de permissões
- Teste de execução em 1 GB de RAM
- Teste de exposição por IP e de emissão real de certificado em Linux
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
9. Exposição por IP e domínio gerenciado
10. Hardening e release

Console, proxy avançado, prescrições de deploy e gestão de domínio não devem ser iniciados antes de a sessão e o worker persistente serem validados.

### Correlação entre as fases do plano e as fases do checklist

| Fase do plano | Fases correspondentes em [todo.md](./todo.md) |
| :--- | :--- |
| 1 — Base e runtime | Fase 1 |
| 2 — Segurança, sessão e banco | Fases 2 e 3 |
| 3 — Interface Runway | Fase 4 |
| 4 — Dashboard e telemetria | Fase 5 |
| 5 — Deploy e proxy | Fase 6 |
| 6 — Bancos, firewall e manutenção | Fases 7, 8 e 9 |
| 7 — Console web | Fase 10 |
| 8 — Exposição e domínio | Fase 11 |
| 9 — Hardening e release | Fases 12 e 13 |

---

## 5. Comandos de instalação previstos

```bash
curl -fsSL https://raw.githubusercontent.com/edsongalvao/painel/main/deploy/install.sh | sudo -E bash
```

FrankenPHP pode ser instalado pelo mecanismo oficial fornecido pelo produto:

```bash
curl -fsSL https://frankenphp.dev/install.sh | sh
```

O release do painel deve fixar uma versão FrankenPHP compatível com PHP `^8.6` e validar integridade antes de registrar a unidade. Ao final da instalação, o script imprime a URL de acesso por IP e orienta a anexação de um domínio pela interface.

---

## 6. Estrutura alvo

```text
build/
  app.js
  input.css
deploy/
  install.sh
  runtime.lock
public/
  assets/
    alpine.min.js
    app.css
    app.js
    favicon.svg
    fonts/
      inter-latin.woff2
      jetbrains-mono-latin.woff2
    htmx.min.js
  index.php
src/
  Auth/
  Audit/
  Console/
  Database/
  Docker/
  Exposure/
  Firewall/
  Http/
  Logs/
  Maintenance/
  Metrics/
  Proxy/
  Security/
  Ssh/
  System/
  Telemetry/
  autoload.php
  bootstrap.php
bin/
  maintenance-cli.php
  panel-cli.php
  panel-wrapper.sh
  verify-phase1.php
config/
  Caddyfile
  frankenphp-worker.php
  systemd/
docs/
  prd.md
  template.html
  ui-reference.md
  plan.md
  todo.md
tests/
  smoke.php
  phase2.php
  phase3.php
  phase4.php
```

O módulo `src/Exposure/` concentra a lógica de exposição: detecção de IP público, perfis de exposição, verificação de DNS, ciclo de vida de domínios e geração do site block no arquivo Caddy gerenciado.

O módulo `src/Http/` traz o núcleo de transporte (Request, Response, Router e View). O `src/Http/Pages.php` reúne os componentes reutilizáveis da interface — toolbar, tabela, estado vazio, painel de detalhe, faixa informativa e zona de perigo — e o `src/System/Navigation.php` mantém a lista única de itens que alimenta a sidebar, o breadcrumb e o título de cada página. O `src/System/Application.php` monta o contêiner por processo, resolve a sessão do cookie e aplica o filtro de permissão e CSRF antes de cada handler.

O módulo `src/Telemetry/` cobre a observabilidade do host: `ProcMetricsSource` lê o `/proc` do Linux, `MetricStore` guarda uma amostra por minuto com retenção de 24 horas, `SystemMetrics` produz o retrato único consumido pela interface e pelo stream, `ServiceStatus` verifica Painel, Docker, proxy e UFW por arquivo e binário, e `MetricsStream` emite os frames SSE com heartbeat e duração limitada.

O módulo `src/Proxy/` cobre a publicação de domínios: `DomainName` valida e normaliza o FQDN, `ProxyPlan` monta o plano de publicação (destino, upstream e modo de TLS) e `ManagedCaddyfile` gera o arquivo do proxy gerenciado — a região entre marcadores é reescrita a cada publicação, e o que está fora dela é preservado. `HostState` interpreta o que o wrapper privilegiado viu das portas 80 e 443, `DnsResolver` e `PublicIpResolver` comparam o registro DNS com o IP público da VPS, `CertificateReader` lê o certificado emitido e `ProxyService` orquestra a publicação: o arquivo novo é gravado, o proxy o carrega e só então o domínio entra no banco — se o proxy recusar a configuração, o arquivo anterior volta. A renovação manual vive ao lado: `RenewalState` e `RenewalStore` leem o resultado que o wrapper escreve no host, e o serviço fecha a renovação no banco e avisa o que terminou.

---

## 7. Riscos

| Risco | Mitigação |
| :--- | :--- |
| Estado perdido ou vazamento entre workers | Reinicialização explícita de estado por requisição e testes de persistência |
| SQLite bloqueado sob concorrência | WAL mode, pragmas configurados, timeout e transações curtas |
| WebSocket ou SSE consumir demais | Limites por usuário, backpressure, reconexão e encerramento por tempo |
| Wrapper privilegiado ser explorado | Argumentos tipados, allowlist, validação e sudoers mínimo |
| Proxy existente ser sobrescrito | Verificação de portas e arquivo; escrita restrita ao Caddy gerenciado |
| Docker.sock conceder privilégio elevado | Documentar o risco e limitar operações ao wrapper |
| Assets incompletos no binário | Build/empacotamento versionado com verificação de release |
| Exposição do painel por IP sem TLS | Aviso permanente, allowlist de origem em um clique e TLS por domínio como caminho principal |
| Emissão de certificado falhar por DNS | Verificação de propagação antes da emissão, estado explícito na interface e ausência de breakage do acesso por IP |
| Domínio sequestrado após emissão | Revogação e remoção auditadas; renovação monitorada com alerta de validade e renovação manual com restauração do certificado anterior |

---

## 8. Critérios gerais de conclusão

1. Instalação direta em uma linha funciona em distribuições suportadas.
2. O painel opera em FrankenPHP com PHP `^8.6` Worker mode pelo `systemd`.
3. Sessão, CSRF, RBAC e auditoria são persistentes e testados.
4. Dashboard usa SSE e console usa WebSocket isolado.
5. Deploy, banco, proxy, firewall e manutenção têm confirmação e auditoria.
6. Assets são distribuídos sem Node.js no host da VPS.
7. O SQLite usa WAL mode sem crescimento descontrolado.
8. Conflitos de proxy e porta não são sobrescritos.
9. Reinstalação é idempotente.
10. Teste em VPS de 1 GB comprova consumo estável.
11. O painel é acessível pelo IP da VPS imediatamente após a instalação.
12. O domínio do painel é cadastrado, verificado e publicado com TLS pela própria interface, sem edição manual de configuração.

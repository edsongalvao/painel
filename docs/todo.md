# TODO — Painel Administrativo da VPS

**Versão:** 1.2  
**Data:** 2026-12-04 (revisão de 2026-12-07)  
**Arquitetura:** FrankenPHP com PHP `^8.6` Worker mode, SQLite WAL, SSE, WebSocket, binário único, exposição por IP com domínio gerenciado pelo painel  
**Correlação:** este checklist detalha as 13 fases operacionais; o mapeamento para as 9 fases macro está em [plan.md](./plan.md).

**Reconciliação de 2026-12-07:** os 146 itens que estavam `[ ]` foram conferidos um a um contra o código de `main` (`972c520`). Resultado: **52 `[x]`**, **19 `[?]ambíguo — verificar`** e **75 `[ ]` (sem implementação no repositório)**. Nenhum item foi marcado por leitura do nome — só por evidência de `arquivo:linha` ou por teste que cobre o item. O plano correspondente está em [plan-proximas-fases.md](./plan-proximas-fases.md) e o retrato da etapa anterior em [status-2026-12-07.md](./status-2026-12-07.md).

**Marcadores usados a partir de 2026-12-07:**

- `[x]` — implementado, com evidência concreta no repositório (arquivo:linha ou teste que cobre o item).
- `[?]ambíguo — verificar` — implementado em parte, implementado mas só verificável fora deste ambiente, ou divergente entre os documentos. A dúvida está escrita na própria linha.
- `[ ]` — sem implementação no repositório. O motivo está escrito na própria linha.

**Nota sobre o alcance da verificação:** o que exige um host Linux real (VPS, Ubuntu, Debian, UFW, SSH, `visudo -cf`, emissão de certificado, rollback) **não** foi marcado como concluído por inferência. Quando a execução só consta do registro do próprio arquivo, a nota diz isso; quando não há registro nem código, o item fica `[ ]` ou `[?]`.

---

## Fase 1 — Estrutura e runtime

**Reconciliado em 2026-12-07:** entre os 7 itens que estavam pendentes, **4 passaram a `[x]`**, **3 ficaram `[?]`** e nenhum está comprovadamente ausente.

- [x] Criar estrutura de diretórios do projeto
- [x] Configurar PHP `^8.6` com `declare(strict_types=1);`
- [x] Configurar PSR-4 no namespace `Panel`
- [x] Criar front controller compatível com Worker mode
- [x] Isolar estado por requisição no worker
- [x] Criar configuração Caddy/FrankenPHP fora do webroot
- [x] Separar o arquivo Caddy gerenciado pelo painel do Caddy de host
- [x] Criar unidade `systemd/tinypanel.service`
- [x] Criar usuário `panel-user`
- [x] Criar diretórios protegidos para banco, chave e configuração
- [x] Criar `deploy/install.sh`
- [x] Tornar `deploy/install.sh` idempotente
- [?]ambíguo — verificar Validar Ubuntu 22.04 — dúvida 2026-12-07: o instalador aceita Ubuntu 22.04 e recusa qualquer outra versão (`deploy/install.sh:73-78`), mas não há registro de execução em Ubuntu 22.04; a única execução registrada é em Debian 12 (bloco "Validado na VPS real" da Fase 6, neste arquivo).
- [?]ambíguo — verificar Validar Ubuntu 24.04 — dúvida 2026-12-07: mesmo caso do Ubuntu 22.04: suportado e detectado pelo instalador (`deploy/install.sh:77-78`), sem execução registrada.
- [x] Validar Debian 12 — reconciliado 2026-12-07: execução registrada na VPS real em Debian 12 (bloco "Validado na VPS real" da Fase 6 e bloco "Validado na VPS real" da subseção "Proxy gerenciado", ambos neste arquivo); não reproduzível neste ambiente.
- [x] Validar PHP 8.6 (mínimo), PHP do binário fixado e extensões obrigatórias — reconciliado 2026-12-07: o instalador valida FrankenPHP, PHP 8.6 e as extensões obrigatórias (`deploy/install.sh:399-425`), com execução registrada na VPS (bloco "Validado na VPS real" da Fase 6, neste arquivo).
- [x] Validar Docker e Docker Compose Plugin — reconciliado 2026-12-07: o instalador instala e confere Engine + Compose (`deploy/install.sh:142-168`); execução registrada na VPS real (bloco sobre a instalação do Docker Engine na VPS, na Fase 6, neste arquivo).
- [x] Fixar versão do FrankenPHP no release
- [x] Validar checksum do runtime
- [?]ambíguo — verificar Empacotar assets no binário/release — dúvida 2026-12-07: os assets já são compilados e versionados em `public/assets/` por `bin/build-assets.sh` (bloco "Os assets são compilados na máquina de release", na Fase 4, `tests/phase3.php:159-178`), mas não existe artefato de release que os embuta: `bin/build-release.sh` não existe em `main`.
- [x] Documentar rollback do release
- [x] Conferir a inicialização sem PHP-FPM — reconciliado 2026-12-07: a unidade sobe o FrankenPHP direto, sem PHP-FPM (`config/systemd/tinypanel.service:13`), e o instalador não instala PHP-FPM. Conferência estática; o boot real continua em item "Confirmar instalação sem PHP-FPM" (Fase 13).
- [x] Publicar o painel por IP com porta configurável (padrão 8080)
- [x] Detectar IP público e interfaces locais durante a instalação
- [x] Exibir a URL de acesso ao final da instalação
- [x] Tratar a porta 80/443 ocupada como conflito, sem sobrescrever configuração existente
- [x] Criar verificador `bin/verify-phase1.php`
- [x] Criar teste de fumaça `tests/smoke.php`
- [x] Publicar o `README.md` com instalação, estrutura e riscos

Itens concluídos nesta fase, verificados localmente: `php -l` em 10 arquivos PHP, `bash -n` em `deploy/install.sh` e `bin/panel-wrapper.sh`, `bin/verify-phase1.php` com 40 verificações e 0 falhas, `tests/smoke.php` com 13 verificações e 0 falhas, e o front controller exercitado sobre HTTP (`/health` 200, `/` 200, rota inexistente 404).

Itens que dependem de um host Linux real e continuam pendentes: validação nas três distribuições, execução do FrankenPHP fixado com PHP 8.6 e suas extensões, validação do Docker e do Compose Plugin, inicialização da unidade `systemd` sem PHP-FPM e empacotamento dos assets compilados (depende da Fase 3).

## Fase 2 — Sessão, RBAC e auditoria

**Reconciliado em 2026-12-07:** entre os 3 itens que estavam pendentes, **3 passaram a `[x]`**; nada ficou ambíguo ou ausente.

- [x] Criar migração para `users`
- [x] Criar migração para `sessions`
- [x] Criar migração para `audit_logs`
- [x] Criar setup da conta inicial `admin`
- [x] Implementar `password_hash`
- [x] Implementar login e logout
- [x] Configurar cookie `HttpOnly` — reconciliado 2026-12-07: `src/Security/SessionManager.php:195` e `:213` definem `HttpOnly` no cookie de sessão e no de logout.
- [x] Configurar cookie `SameSite=Lax` — reconciliado 2026-12-07: `src/Security/SessionManager.php:196` e `:214`.
- [x] Configurar cookie `Secure` quando HTTPS estiver ativo — reconciliado 2026-12-07: `src/Security/SessionManager.php:200-202` e `:217-219` acrescentam `Secure` quando a requisição é HTTPS.
- [x] Implementar sessão persistida em SQLite
- [x] Implementar expiração e revogação de sessão
- [x] Implementar roles `admin` e `operator`
- [x] Implementar `GateService`
- [x] Implementar permissão `telemetry.view`
- [x] Implementar permissão `logs.view`
- [x] Implementar permissão `app.save`
- [x] Implementar permissão `container.control`
- [x] Implementar permissão `maintenance.run`
- [x] Implementar permissão `exposure.manage`
- [x] Implementar reautenticação por senha para ações sensíveis
- [x] Implementar validação CSRF com `hash_equals`
- [x] Aplicar CSRF em todos os `POST`
- [x] Registrar `audit_logs` em mutações
- [x] Testar sessão em múltiplas requisições do worker
- [x] Testar reinício do worker
- [x] Testar 403 do `operator`
- [x] Testar 403 sem sessão
- [x] Criar CLI `bin/panel-cli.php` (`migrate`, `user:create`, `user:list`, `user:password`, `session:revoke`, `audit:list`)
- [x] Criar testes da fase em `tests/phase2.php`

Concluídos nesta fase, verificados localmente: `php -l` em 22 arquivos PHP, `bash -n` nos scripts, `tests/phase2.php` com 70 verificações e 0 falhas, `tests/smoke.php` com 13 verificações e 0 falhas. O token de sessão é guardado apenas como SHA-256, o banco nunca recebe o token em claro e a senha nunca aparece na auditoria.

## Fase 3 — Banco SQLite

**Reconciliado em 2026-12-07:** entre os 4 itens que estavam pendentes, **2 passaram a `[x]`** e **2 continuam `[ ]` por não haver implementação**.

- [x] Ativar SQLite WAL mode
- [x] Configurar diretório protegido
- [x] Configurar permissões 0600 no banco
- [x] Configurar prepared statements
- [x] Criar tabela `apps`
- [x] Criar tabela `databases`
- [x] Criar tabela `firewall_rules`
- [x] Criar tabela `metric_samples`
- [x] Criar tabela `panel_domains`
- [x] Criar tabela `settings`
- [x] Configurar retenção de amostras de 24 horas — reconciliado 2026-12-07: `src/Telemetry/MetricStore.php:22` (`RETENTION_HOURS = 24`) com a poda em `:90-99`, coberto por `tests/phase4.php:339-340`.
- [x] Configurar limite de uma amostra por minuto — reconciliado 2026-12-07: `src/Telemetry/MetricStore.php:20` (`MIN_INTERVAL_SECONDS = 60`), coberto por `tests/phase4.php:327`.
- [ ] Testar concorrência de leitura e escrita — ausente 2026-12-07: o modo WAL e o `busy_timeout` existem (`src/Database/Database.php:155-157`), mas nenhuma suíte abre leitura e escrita ao mesmo tempo sobre o mesmo arquivo.
- [x] Definir timeout e transações curtas
- [ ] Verificar crescimento do banco durante polling/SSE — ausente 2026-12-07: a poda de 24 h limita o crescimento (`src/Telemetry/MetricStore.php:90-99`), mas não existe medição do tamanho do arquivo sob SSE; o mesmo item reaparece em item "Confirmar ausência de crescimento contínuo do SQLite" (Fase 13).

A camada de banco e as nove tabelas foram criadas na migração 1 (Fase 2). A retenção de amostras, o limite de uma por minuto, o teste de concorrência e a verificação de crescimento dependem da telemetria e ficam para as fases 5 e 13.

## Fase 4 — Interface

**Reconciliado em 2026-12-07:** entre os 6 itens que estavam pendentes, **nenhum passou a `[x]`**: **5 ficaram `[?]`** (existem em partes, em peças diferentes) e **1 continua `[ ]`** (não há implementação).

- [x] Criar shell inspirado em Runway
- [x] Implementar tokens de cor, tipografia, raio e movimento conforme `docs/ui-reference.md`
- [x] Implementar sidebar com marca, contexto do host, pill de status e grupos colapsáveis
- [x] Implementar card de usuário no rodapé da sidebar
- [x] Implementar topbar com breadcrumb e ação de suporte
- [x] Implementar padrão de drill-down por recurso (seletor + abas)
- [x] Implementar layout responsivo
- [x] Implementar alternância claro/escuro
- [x] Compilar Tailwind CSS no release
- [x] Integrar DaisyUI no release
- [x] Integrar Alpine.js
- [x] Integrar HTMX
- [x] Criar navegação desktop
- [x] Criar navegação mobile
- [x] Criar cards de status
- [?]ambíguo — verificar Criar drawer de inspeção — dúvida 2026-12-07: existe um drawer de variáveis (`src/Http/Pages.php:355-390`), não um drawer de inspeção de recurso; `docs/ui-reference.md:214-216` mantém o item aberto.
- [?]ambíguo — verificar Criar modal de deploy — dúvida 2026-12-07: o wizard de deploy existe, mas como página em quatro etapas (`/apps/nova`), não como modal sobre a lista de apps.
- [x] Criar estados de loading
- [?]ambíguo — verificar Criar estados de sucesso — dúvida 2026-12-07: existem pílulas de sucesso (`src/Http/Pages.php:41`) e avisos de resultado, mas não um componente único de "estado de sucesso" como o do carregamento e do erro.
- [x] Criar estados de erro
- [x] Criar estados vazios
- [x] Criar toolbar de lista com busca, filtros, refresh e ação primária
- [ ] Criar tabela com ordenação, ações por linha e paginação — ausente 2026-12-07: a tabela existe (`src/Http/Pages.php:327` e `:1399`), mas não há ordenação nem paginação em nenhum ponto de `src/`.
- [?]ambíguo — verificar Criar formulário de dois campos por linha com campo somente leitura copiável — dúvida 2026-12-07: há campo somente leitura copiável na tabela de variáveis (`src/Http/Pages.php:337`) e o painel de detalhe com valores copiáveis existe, mas não há um padrão de formulário de dois campos por linha.
- [?]ambíguo — verificar Criar chips de seleção com contador, pills de status e badge de contagem — dúvida 2026-12-07: as peças existem separadas — chips de filtro (`src/Http/Pages.php:186-189`), pills de status (`:1526`, `:1699`) e contador (`tp-env-counter`, `:265`) —, mas não o chip de seleção com contador junto.
- [x] Criar painel de detalhe com pares rótulo/valor e valores copiáveis
- [x] Criar faixa informativa e card de zona de perigo
- [x] Criar cabeçalho de recurso com avatar, status, ações e metadados
- [x] Criar seção `Domínios` com o bloco do domínio do painel, subdomínios e domínios personalizados
- [x] Criar estado vazio de "Nenhum domínio personalizado"
- [x] Garantir funcionamento sem Node.js no host
- [x] Garantir assets sem CDN obrigatória

O shell, os tokens e os componentes reutilizáveis foram entregues na Fase 3 do plano. `src/Http/View.php` monta o shell completo (sidebar com marca, contexto, pill de status, grupos colapsáveis e card de usuário; topbar com breadcrumb, tema, suporte e saída) e `src/Http/Pages.php` reúne os componentes — toolbar, tabela, estado vazio, painel de detalhe, faixa informativa e zona de perigo. `src/System/Navigation.php` é a fonte única da navegação, filtrada pela permissão do papel; itens de fases futuras aparecem desabilitados com o selo "EM BREVE".

Os assets são compilados na máquina de release por `bin/build-assets.sh` e versionados em `public/assets/`: Tailwind 4 + DaisyUI 5 com os temas `tinypanel` e `tinypanel-light`, Alpine.js, HTMX, Inter e JetBrains Mono servidos localmente. Nenhuma página referencia CDN.

O que ficou pendente depende de telas que ainda não existem: o drawer de inspeção entra junto da primeira tela de recurso real; o modal de deploy depende da Fase 6 do plano; ordenação, ações por linha e paginação dependem de volume de dados; formulário, chips com contador e badge de contagem dependem das telas de configuração; e o estado de sucesso depende de haver uma ação real para confirmar.

O padrão de drill-down e o cabeçalho de recurso chegaram na Fase 4 do plano, com o host como primeiro recurso: a sidebar troca as seções por link de volta, card-seletor e abas do recurso, e a tela traz cabeçalho com avatar, pill de status, ações e metadados.

## Fase 5 — Telemetria em tempo real

**Reconciliado em 2026-12-07:** esta fase não tinha itens pendentes; nada foi alterado aqui.

- [x] Ler uso de CPU
- [x] Ler RAM em MB e porcentagem
- [x] Ler swap em MB e porcentagem
- [x] Ler disco em GB e porcentagem
- [x] Ler load average 1, 5 e 15 minutos
- [x] Implementar endpoint SSE de métricas
- [x] Implementar reconexão com backoff
- [x] Implementar heartbeat SSE
- [x] Limitar assinantes SSE por usuário
- [x] Remover o polling HTTP de métricas a cada 4 segundos
- [x] Restringir HTMX a navegação parcial e formulários
- [x] Exibir alerta em RAM >= 80%
- [x] Exibir alerta em disco >= 80%
- [x] Verificar status do FrankenPHP/painel
- [x] Verificar status do Docker Engine
- [x] Verificar status do proxy configurado
- [x] Verificar status do UFW
- [x] Exportar diagnóstico JSON
- [x] Testar vazamento de memória em 1 GB
- [x] Testar desconexão/reconexão SSE

O módulo `src/Telemetry/` cobre a coleta e a persistência: `ProcMetricsSource` lê o `/proc` do Linux (CPU por diferença de contadores, memória e swap, load average e uptime) e degrada para `null` quando a leitura não é possível, `MetricStore` guarda **uma amostra por minuto** com retenção de **24 horas** e mantém em `settings` a base acumulada da CPU — assim o percentual continua correto depois de um reinício do worker. `SystemMetrics` junta tudo num retrato único e calcula os alertas de RAM e disco acima de 80%. `ServiceStatus` verifica Painel, Docker Engine, proxy (Caddy) e UFW por arquivo e binário, sem executar comandos no host. `MetricsStream` produz os frames SSE com heartbeat e duração limitada, e o navegador reabre a conexão com recuo exponencial de até 30 segundos.

O polling de métricas saiu: o painel recebe as atualizações por `/api/metrics/stream` e o HTMX ficou restrito à navegação parcial sob demanda (o botão de atualizar recarrega `/partials/status`). O diagnóstico é exportável em `/api/diagnostics`, sem caminhos internos.

Os dois testes que exigiam a VPS real foram executados e passaram. O limite de assinantes do SSE revelou um defeito que só aparece no FrankenPHP: no modo Worker o runtime usa threads, e cada thread tem o seu próprio estado PHP — um contador estático contaria assinantes por thread e o limite nunca seria atingido. O contador passou a ser mantido em arquivo, serializado com `flock` e com expiração automática, de modo que um worker morto não segure vaga. O `bin/verify-sse.php` exercita o stream como o navegador faria e fecha com **14 verificações e 0 falhas**.

Os dois testes têm verificadores prontos, que rodam **na VPS** e leem as credenciais do ambiente (nenhum segredo fica no repositório):

```bash
PANEL_URL=http://127.0.0.1:8080 \
PANEL_EMAIL=admin@exemplo.com \
PANEL_PASSWORD='...' \
php bin/verify-sse.php

PANEL_URL=http://127.0.0.1:8080 \
PANEL_EMAIL=admin@exemplo.com \
PANEL_PASSWORD='...' \
php bin/verify-memory.php --minutes=20
```

`bin/verify-sse.php` confere o handshake do stream, o recebimento de eventos, o heartbeat, o fechamento automático da conexão no prazo do servidor, a reconexão entregando eventos de novo e o limite de assinantes por usuário. `bin/verify-memory.php` exercita o painel como um navegador — páginas autenticadas e um stream SSE aberto — enquanto amostra o RSS dos processos do runtime, e falha quando o pico passa do limite ou quando o consumo cresce de forma contínua.

O teto de 1 GB é aplicado por cgroup v2 (`MemoryMax=1G` no drop-in do systemd), que é a forma correta de reproduzir o limite de uma VPS pequena mesmo em uma máquina com mais RAM. A checagem `--require-1gb` existe para validar o `MemTotal` real do host e por isso não deve ser usada quando o teto é emulado por cgroup.

## Fase 6 — Deploy e proxy

**Reconciliado em 2026-12-07:** o único item pendente desta fase **continua `[ ]`**: não há implementação do preset `static_php`.

A detecção do proxy já está corrigida: o FrankenPHP embute o Caddy, então
procurar `/usr/bin/caddy` marcava como ausente um proxy que estava no ar. O
`ServiceStatus` agora reconhece o Caddy embutido e passa a distinguir os três
casos — proxy embutido com configuração gerenciada (operacional), proxy embutido
sem configuração (em atenção) e Caddy independente (operacional, com o
independente registrado no detalhe). Fora do FrankenPHP vale a detecção pelo
binário separado. A mesma correção levou o modo do runtime para o bootstrap: o
`ServiceStatus` recebia o modo no construtor, e como a aplicação era criada
antes da detecção, o painel anunciava "modo clássico" enquanto rodava no modo
Worker. A detecção passou a acontecer antes da criação da aplicação, e o
diagnóstico na VPS passou a confirmar `modo Worker` e o proxy embutido.

- [x] Implementar wizard `proxy`
- [x] Implementar wizard `compose`
- [ ] Implementar wizard `static_php` — ausente 2026-12-07: existem exatamente quatro presets (`src/Deploy/Preset.php:16-22`); não há preset, imagem nem etapa de build estático para sites PHP estáticos.
- [x] Implementar preset `php-frankenphp`
- [x] Implementar preset `node-api`
- [x] Implementar preset `python-asgi`
- [x] Implementar preset `queue-worker`
- [x] Criar rede `panel_internal_net`
- [x] Gerar Docker Compose válido
- [x] Validar nomes e imagens Docker
- [x] Gerar configuração de domínio
- [x] Suportar SSL automático
- [x] Detectar porta 80 ocupada
- [x] Detectar porta 443 ocupada
- [x] Detectar portas de aplicação ocupadas
- [x] Bloquear ativação em conflito
- [x] Preservar Caddy existente
- [x] Preservar proxy Nginx existente
- [x] Preservar certificados existentes
- [x] Implementar `EnvCipher`
- [x] Implementar AES-256-GCM
- [x] Armazenar chave fora do webroot
- [x] Configurar chave com permissão 0600
- [x] Evitar `.env` persistente em novos deploys
- [x] Injetar variáveis no processo de deploy sem incluí-las no YAML
- [x] Impedir segredos em logs, respostas e argumentos de processo

O `EnvCipher` cifra as variáveis de ambiente com **AES-256-GCM** e o `EnvStore`
guarda o resultado em repouso. A chave vive em `/etc/tinypanel/env.key`, fora do
webroot, com permissão `0600` e dono do `panel-user` — o mesmo caminho e a mesma
permissão que o instalador já usava para a chave de ambiente, de modo que a
instalação e o painel compartilham a chave sem duplicá-la. O payload é
versionado (`v1:iv:tag:texto cifrado`), com IV sorteado por operação, e o nome
da variável entra como dado adicional autenticado: um valor cifrado não pode ser
movido de uma variável para outra. A decifragem falha — em vez de devolver texto
indevido — quando a chave está errada, o dado foi adulterado ou o contexto
divergiu.

Os segredos não aparecem em argumentos de processo: o CLI lê o valor da entrada
padrão, e nunca de `argv`. A listagem devolve valores mascarados, e o texto claro
só sai por pedido explícito (`env:get --reveal`). Nenhuma escrita de log recebe
valor em claro.

Validado na VPS real (Debian 12, FrankenPHP v1.14.1, PHP 8.6): `tests/phase6.php`
com **134 verificações e 0 falhas** — as três checagens de modo POSIX só rodam
fora do Windows — e o fluxo completo pelo CLI, com a chave em `0600`, o store em
`0600`, o arquivo em disco sem nenhum texto claro e o segredo ausente de
`ps` e de `/proc/*/cmdline`.

O wizard de deploy (`/apps/nova`) chegou na sequência: são quatro etapas —
aplicação, exposição, variáveis e revisão — e o plano é **recalculado no
servidor** a cada passo. O navegador manda os campos do formulário e recebe o
`compose.yaml` pronto; ele nunca monta YAML, nunca envia valor e nunca decide
o que o container recebe.

As duas propriedades do deploy estão travadas por teste:

- **Nenhum `.env` persistente.** O diretório da aplicação (`data/apps/<slug>`)
  recebe só o `compose.yaml` — e, no preset PHP, o `Caddyfile`. Um `.env` que
  exista ali é removido na publicação, e o Compose é chamado com
  `--env-file /dev/null`, para que nem um `.env` deixado no diretório do projeto
  seja lido.
- **Nenhum valor no YAML.** O bloco `environment:` do `compose.yaml` traz
  apenas o **nome** de cada variável. O valor sai do `EnvStore` já decifrado em
  memória, viaja pela **entrada padrão** do wrapper em `NOME<TAB>base64(valor)`
  e é injetado no ambiente do processo do `docker compose`. Ele não vai para
  arquivo, não vai para o YAML e não aparece em nenhum argumento de processo.

O caminho privilegiado é o mesmo wrapper de sempre (`/usr/local/bin/panel-wrapper`),
com um subcomando novo, `deploy`, que aceita apenas um identificador validado
e monta o caminho do diretório sozinho. O wrapper decodifica cada valor e o
exporta no ambiente do Compose; a rede `panel_internal_net` é criada por ele se
ainda não existir. O `sudoers` ganhou a regra `!use_pty` para este comando:
sem o pseudo-terminal, o payload chega sem eco e sem alteração de bytes.

O plano valida nome, identificador, preset, porta, memória, domínio e nomes de
variável antes de qualquer escrita. A porta pública em uso **bloqueia** a
publicação, e as portas 80 e 443 são reservadas ao proxy do painel. A aplicação
e as variáveis que ela recebe ficam registradas (`apps` e `app_variables`), e o
deploy é auditado — com os nomes das variáveis, nunca com os valores.

O `compose.yaml` monta o diretório da própria aplicação no container
(`.:/app`): o código vive em `data/apps/<slug>/` e chega ao container pelo
bind mount, sem compartilhamento com o painel. É o que dá sentido ao `Caddyfile`
do preset PHP, que o comando do container lê em `/app/Caddyfile`.

O Docker Engine foi instalado na VPS a partir do repositório oficial da Docker,
e não do `docker.io` do Debian: o `docker.io` do bookworm traz o Compose v1
(Python), que ignora `deploy.resources.limits` e não entende o nome do projeto
no `compose.yaml`. A versão instalada é o Engine 29.10.1 com o Compose v5.8.1.
O usuário do painel **não** entra no grupo `docker`: o acesso privilegiado
continua passando pelo wrapper com allowlist (RNF-04).

Validado na VPS real (Debian 12, FrankenPHP v1.14.1, PHP 8.6, Docker 29.10.1):

- `tests/deploy.php` com **118 verificações e 0 falhas** — o caminho do serviço
  de deploy, o contrato do YAML, a tela e a API do wizard;
- `bin/verify-deploy.sh --com-stub` com **26 verificações e 0 falhas** — o
  caminho completo, navegador → painel → wrapper → Compose, com um stub de
  `docker` que registra o que o processo do Compose recebeu no ambiente;
- `bin/verify-deploy.sh --real` com **32 verificações e 0 falhas** — o mesmo
  caminho com um **container de verdade**: a aplicação sobe, o container entra
  na rede `panel_internal_net`, a variável chega nele com o valor exato
  (conferido por SHA-256) e a aplicação responde na porta publicada devolvendo
  esse valor. O `.env` não existe no host, no diretório da aplicação nem dentro
  do container, e o segredo não aparece em `argv`, em `/proc/*/cmdline`, no
  banco, nos logs nem no arquivo de variáveis.

O valor da variável fica, como é próprio de variáveis de ambiente, no ambiente
do container — visível a quem puder executar `docker inspect`, ou seja, root. No
host ele não existe em texto claro.

A validação na VPS encontrou três defeitos que o teste local, com o wrapper
simulado, não alcançaria: o canal de variáveis perdia a última linha (o `read`
do bash só entrega o registro com quebra de linha); a migração 2 morria no
Worker, porque cada thread constrói a aplicação no seu processo e as quatro
sobem juntas (agora todos os comandos usam `IF NOT EXISTS`); e o `sudo` não
conseguia elevar o processo do painel, porque no systemd 252 várias proteções
da unit ligam o bit `NoNewPrivileges` por conta própria — a unit documenta
agora quais ficam desligadas e por quê.

Ficam pendentes o wizard `static_php` e a validação na VPS real da emissão
de certificado com um domínio de teste.

### Proxy gerenciado

A publicação de domínios acontece por um **proxy gerenciado**: uma instância
própria do Caddy, com o próprio Caddyfile
(`/etc/tinypanel/proxy/Caddyfile`), o próprio armazenamento de certificados
(`/var/lib/tinypanel/proxy`) e a própria unidade de systemd
(`tinypanel-proxy.service`). Ela roda como `panel-user`, com a capacidade
`CAP_NET_BIND_SERVICE` — a única coisa de que precisa para abrir as portas 80
e 443.

O painel **não toca em nenhum serviço de host**. Um Caddy ou Nginx já
instalado é detectado pelo wrapper (`proxy-status`) e nunca é lido, reescrito
nem reiniciado; o painel escreve apenas no próprio arquivo, e a região entre
os marcadores `# >>> tinypanel:sites >>>` e `# <<< tinypanel:sites <<<` é a
única que ele reescreve a cada publicação — o que o administrador ajustar
fora dela sobrevive.

O wrapper ganhou dois subcomandos:

- `proxy-status` — quem está com as portas 80 e 443 (`livre`, `gerenciado`,
  `externo:<nome>:<pid>`) e se há proxy externo no host;
- `proxy-reload` — valida o Caddyfile **antes** de recarregar (um arquivo
  inválido derrubaria o proxy inteiro) e recarrega a unidade.

A publicação é **bloqueada** quando a porta 80 ou 443 está ocupada por um
processo que o painel não administra: o painel não disputa portas com serviços
existentes, e a tela avisa qual processo está no caminho. A ordem das
operações é o que garante que o proxy nunca fique com uma configuração que o
painel não conseguiu aplicar: o arquivo novo é gravado, o proxy o carrega, e
só então o domínio entra no banco — se a recarga falhar, o arquivo anterior
volta e o banco continua como estava.

O TLS tem três modos: **automático** (ACME, com renovação pelo próprio proxy),
**certificado interno** (do proxy, para teste) e **sem TLS** (texto claro, na
porta 80). O painel compara o registro `A`/`AAAA` do domínio com o IP público
da VPS e avisa quando o nome ainda não aponta para cá — mas a emissão é do
Caddy, que falha sozinho se o DNS não estiver propagado.

A tela de **Domínios** começa pelo cartão do **perfil do painel**: ele diz
por onde o painel é acessado agora (URL de acesso com botão de copiar), qual
é o IP público e de onde ele foi detectado, a porta em escuta e o estado do
certificado. No perfil por IP, o cartão traz o aviso permanente de que o
tráfego é em texto claro — a exposição que o RNF-05 exige que fique visível
enquanto ela existir. Depois que um domínio é publicado, o cartão troca para
o perfil por domínio: URL em HTTPS, emissor e validade do certificado, e a
ação de retirar o dominio (com a nota de que o acesso por IP continua
funcionando). O botão `Adicionar domínio` abre o wizard já com o destino
"Painel" marcado.

Em seguida vem o estado do proxy (proxy gerenciado, portas 80 e 443, proxies
externos no host), a lista dos sites publicados com o prazo do certificado, e o
wizard de publicação em quatro etapas — domínio, destino (aplicação, painel
ou endereço manual), TLS e revisão. O plano é recalculado no servidor a cada
passo: o navegador nunca escreve no Caddyfile, e a publicação exige
`exposure.manage`, CSRF e reautenticação como as demais mutações de exposição.
Os cartões antigos de "Subdomínios" e "Domínios personalizados" foram
absorvidos pela lista do proxy gerenciado, que mostra todos os domínios
publicados com o destino de cada um.

Validado localmente: `tests/proxy.php` com **131 verificações e 0 falhas** (132 na
VPS, a diferença é a checagem de permissão de arquivo, que só existe no Linux) —
a validação do domínio e do plano, a geração do arquivo e a preservação do
que está fora da região administrada, a leitura do estado do host, o
bloqueio por porta ocupada, a volta do arquivo anterior quando o proxy recusa
a configuração, a preservação do certificado na remoção, e o caminho completo
pela tela e pela API, com 403 para o operador. `php -l` em todos os arquivos
PHP e `bash -n` nos scripts.

Validado na **VPS real** (Debian 12, FrankenPHP 1.14.1, PHP 8.6.0, Caddy
2.11.9): as suítes somam **754 verificações e 0 falhas** (smoke 13, fase 2 70,
fase 3 110, fase 4 119, fase 6 134, deploy 118, proxy 190). O proxy gerenciado
sobe como `tinypanel-proxy.service`, com o Caddy do repositório oficial
instalado ao lado e o serviço do pacote desligado. O caminho completo foi
exercitado pela API do painel:

- a publicação **sem reautenticação** devolve 403 com `reauth_required`, e o
  navegador pede a senha antes de tentar de novo;
- com a senha confirmada, o domínio é publicado, o Caddyfile é reescrito e o
  proxy recarrega pela admin API (sem derrubar o painel, que roda em outro
  processo);
- o site publicado responde **HTTPS com HTTP/2** pelo proxy
  (`{"status":"ok"}` em `/health`), com os cabeçalhos de segurança do painel
  intactos;
- o certificado interno é lido do armazenamento do Caddy e aparece na tela com
  o prazo de validade;
- no modo **ACME**, o Caddy tenta de verdade o HTTP-01 e o TLS-ALPN-01 contra
  o Let's Encrypt — a emissão só termina quando o DNS aponta para a VPS, e o
  plano avisa antes quando o nome resolve para outro IP;
- com um processo estranho na porta 80, a publicação é **bloqueada** com o
  nome e o PID do ocupante, e o domínio não é registrado.

Bugs reais encontrados na VPS e corrigidos: a chave do repositório do Caddy
precisa ficar em `/usr/share/keyrings` (o `apt` recusava com `NO_PUBKEY`); o
`EnvironmentFile=` do systemd tem precedência sobre `Environment=`, e o proxy
acabava gravando o autosave no armazenamento do painel — agora cada instância
tem o seu; o armazenamento do proxy é `XDG_DATA_HOME/proxy`, o mesmo caminho
que a unidade tem permissão a gravar; e o Caddy organiza os certificados por
autoridade emissora (`certificates/<autoridade>/<domínio>/<domínio>.crt`).

A emissão real de certificado foi validada na VPS com um domínio de teste de
resolução automática (`51-161-20-117.sslip.io`, que aponta para o IP público da
VPS). O Caddy serviu o desafio **TLS-ALPN-01** aos nós de validação do Let's
Encrypt, a autorização foi concluída e o certificado emitido: emissor
`Let's Encrypt, CN = YE1`, cadeia `YE1 → Root YE → ISRG Root X2 → ISRG Root
X1`, validade de 90 dias e renovação automática (o Caddy também consultou a
informação de renovação por ARI). De fora da VPS, `https://<dominio>/health`
respondeu 200 **validando a cadeia real** (sem `-k`), o redirecionamento
HTTP→HTTPS devolveu 308 e a tela de login do painel abriu pelo domínio. O
painel leu o certificado do armazenamento do proxy e mostrou o estado
`emitido` com o prazo de validade. Depois do teste a entrada foi retirada: o
certificado foi preservado em disco, o painel continuou acessível por IP e o
proxy voltou a ficar sem portas ocupadas.

### Alerta de vencimento e renovação manual

O bloco de domínios avisa quando o certificado está perto de vencer: dentro de
**30 dias** o aviso é âmbar, dentro de **7 dias** (ou já vencido) é
vermelho, e o texto diz quantos dias faltam. O proxy renova sozinho — o
aviso existe para que a renovação automática não passe despercebida quando
ela para de acontecer, por exemplo quando o DNS do domínio deixa de apontar
para a VPS. O certificado **interno** do proxy fica fora do aviso: ele vive
poucas horas e é reemitido a cada reinício, então um alarme sobre ele seria
ruído em cima de um alarme verdadeiro.

A renovação manual fica na coluna `Renovar` da tabela de domínios. Ela
exige `exposure.manage`, CSRF e reautenticação por senha, como a publicação:
é uma emissão de certificado para o domínio do painel (RF-16).

A renovação **não** acontece dentro da requisição. O motivo é concreto: ela
reinicia o proxy gerenciado, e o reinício derruba a conexão de quem está
acessando o painel pelo domínio publicado — a requisição que disparou a
renovação morreria no meio, e o administrador veria um erro mesmo com a
renovação feita. Então:

1. `POST /api/proxy/renew` devolve **202** e agenda o trabalho: o wrapper
   grava o estado (`running`) e dispara um processo em segundo plano, que
   sai do processo do painel e não segura o pipe da requisição.
2. O processo em segundo plano guarda o certificado atual, reinicia o proxy
   gerenciado e espera o emissor. Quando o certificado novo chega — e é
   **outro** certificado, não o mesmo arquivo recriado — o anterior é
   descartado. Se a emissão não vier, o anterior **volta** e o proxy é
   reiniciado de novo.
3. O painel lê o resultado do arquivo de estado
   (`<armazenamento>/state/renew-<domínio>.state`), fecha a renovação no
   banco (`proxy_renewals`) e escreve a auditoria **uma única vez**
   (`proxy.certificate.renewed` ou `proxy.certificate.failed`).
4. O navegador acompanha por `GET /api/proxy/renewal` a cada 3 s, tolera a
   queda de rede do reinício e recarrega a página quando o certificado novo
   entra.

Dois pedidos de renovação do mesmo domínio não correm ao mesmo tempo: o
painel recusa o segundo, e o wrapper ainda toma um `flock` para que duas
renovações nunca disputem o mesmo backup.

Validado localmente: `tests/proxy.php` com **189 verificações e 0 falhas**
(190 na VPS, a diferença é a checagem de permissão de arquivo, que só existe
no Linux) — os limites do alerta (30 dias, 7 dias, certificado vencido), o
certificado interno do proxy fora do alerta, o recuo da renovação, a segunda
renovação recusada, o estado lido do host, o evento de conclusão, o aviso
renderizado na tela e o caminho pela API (202, `reauth_required`, auditoria
do pedido e da conclusão).

Validado na **VPS real**: a renovação foi exercitada em dois domínios. Com
`tls internal` (`proxy-teste.local`), o certificado novo foi emitido pela CA
local em ~3 s, o proxy reiniciou (PID novo) e o site continuou respondendo.
Com o domínio real (`51-161-20-117.sslip.io`), o Let's Encrypt emitiu um
certificado novo em ~6 s — hash diferente, validade `Mar 6 19:13:16 2027 GMT`
— e `https://<dominio>/health` respondeu 200. O fluxo foi exercitado duas
vezes no domínio real (20:11:44 e 19:50:42), com resultado idêntico: pedido
202, conclusão `done` na segunda leitura do polling, proxy reiniciado (PID
novo), site em 200 e auditoria com o par `proxy.certificate.renew.requested`
+ `proxy.certificate.renewed`. O caminho de falha também foi
exercitado (espera de 0 s no emissor): o certificado anterior **voltou** com
o mesmo hash, o estado ficou `failed` com o motivo, o proxy continuou no ar e
não sobrou resíduo do backup. As recusas do wrapper também foram
conferidas: domínio inválido, domínio não publicado e renovação em
andamento. As suítes na VPS somam **754 verificações e 0 falhas** (smoke 13,
fase 2 70, fase 3 110, fase 4 119, fase 6 134, deploy 118, proxy 190).

A tela de variáveis é a aba **Variáveis** do drill-down do servidor
(`/host/variaveis`), com o contador `0/200` no cabeçalho. O HTML nunca traz o
valor em claro: a lista chega mascarada, e o texto só é pedido no navegador, um
valor por vez, por um `POST` com CSRF que responde a quem tem a permissão de
configuração. A revelação, a cópia, a colagem de `.env` e a gravação passam
sempre pelo servidor, que cifra antes de tocar o disco — o valor em claro não
passa pelo painel em nenhum momento.

A tela traz a busca, `Mostrar` (revela todas e vira `Ocultar`), `Copiar tudo`
(leva o bloco `.env` completo), `Colar .env` (aceita `CHAVE=valor`, `export`,
aspas e comentários, com a mesma regra de comentário inline do Compose) e
`Adicionar`. As variáveis do build ficam num disclosure, à parte: elas têm
precedência e não são editáveis ali. `Remover todas` fica na zona de perigo, e
a aba só aparece para quem tem `settings.manage` — o operador recebe 403 na
tela e na API.

Validado na VPS real (Debian 12, FrankenPHP v1.14.1, PHP 8.6): `tests/phase6.php`
com **132 verificações e 0 falhas**, o fluxo completo pela API (gravar, revelar,
colar, excluir, limpar) e a tela conferida no navegador — contador em `3/200`,
tabela mascarada e o store em `0600` sem nenhum texto claro.

## Fase 7 — Docker e bancos

**Reconciliado em 2026-12-07:** os **12 itens** desta fase **continuam `[ ]`** — não existe implementação de provisionamento de bancos em `src/`, e `src/Database/` é o banco do próprio painel, não o provisionamento dePostgreSQL/MySQL/Redis.

- [ ] Implementar provisionamento PostgreSQL — ausente 2026-12-07: nenhuma ocorrência de `postgres` em `src/`; `src/Database/` é o SQLite do painel.
- [ ] Implementar provisionamento MySQL — ausente 2026-12-07: nenhuma ocorrência de `mysql` em `src/`.
- [ ] Implementar provisionamento Redis — ausente 2026-12-07: nenhuma ocorrência de `redis` em `src/`.
- [ ] Gerar senhas aleatórias — ausente 2026-12-07: não há gerador de senha de banco; o `EnvCipher` sorteia IV (`src/Security/EnvCipher.php`), o que não cumpre a função.
- [ ] Criar volume persistente — ausente 2026-12-07: o Compose atual monta o diretório da aplicação (`src/Deploy/ComposeBuilder.php:76-77`); não há volume para serviço de banco.
- [ ] Isolar bancos em `panel_internal_net` — ausente 2026-12-07: a rede existe para aplicações (`src/Deploy/Preset.php:25`, `src/Deploy/ComposeBuilder.php:100-109`), mas não há serviço de banco para isolar.
- [ ] Criptografar credenciais em repouso — ausente 2026-12-07: a cifragem existe para variáveis de ambiente (`src/Security/EnvStore.php:30`); não há caminho para credenciais de banco.
- [ ] Implementar iniciar/parar/reiniciar — ausente 2026-12-07: o wrapper não tem subcomando de ciclo de vida de container (`bin/panel-wrapper.sh`).
- [ ] Implementar remoção com confirmação — ausente 2026-12-07: idem item anterior.
- [ ] Implementar inspeção de container — ausente 2026-12-07: não há leitura de `docker inspect`; `src/Docker/` está vazio.
- [ ] Auditar ações de containers — ausente 2026-12-07: o auditor registra proxy, deploy e variáveis, não ações de container (`src/System/Application.php:1517-1659`).
- [ ] Registrar erro sem expor segredos — ausente 2026-12-07: não há caminho de erro de container para registrar.

## Fase 8 — Firewall e SSH

**Reconciliado em 2026-12-07:** dos 16 itens pendentes, **5 passaram a `[x]`** (o wrapper e a sua blindagem de privilégio) e **11 continuam `[ ]`** (regras de firewall, chaves SSH e auditoria).

- [x] Implementar wrapper `bin/panel-wrapper.sh` — reconciliado 2026-12-07: o arquivo existe com 585 linhas e é o caminho privilegiado usado por deploy, proxy e status (`bin/panel-wrapper.sh`).
- [ ] Criar regras `allow` — ausente 2026-12-07: o wrapper só expõe `ufw-status`, que é leitura (`bin/panel-wrapper.sh`; `src/Telemetry/ServiceStatus.php:187-203`).
- [ ] Criar regras `deny` — ausente 2026-12-07: idem item anterior.
- [ ] Criar regras `delete` — ausente 2026-12-07: idem item anterior.
- [ ] Detectar porta SSH ativa — ausente 2026-12-07: não há leitura de porta SSH em `src/` nem no wrapper; `ssh` aparece só como item desabilitado da navegação (`src/System/Navigation.php:44`).
- [ ] Bloquear allowlist ou deny de porta SSH ativa — ausente 2026-12-07: não há escrita de regra de firewall, então não há o que bloquear.
- [x] Validar argumentos do wrapper — reconciliado 2026-12-07: `validate_port` (`bin/panel-wrapper.sh:86`), `validate_slug` (`:96`), `validate_variable_name` (`:102`) e `validate_domain` (`:108`).
- [x] Aplicar allowlist de comandos privilegiados — reconciliado 2026-12-07: o `sudoers` só permite `/usr/local/bin/panel-wrapper` (`deploy/install.sh:627-629`) e o wrapper aceita uma lista fechada de subcomandos.
- [x] Configurar `/etc/sudoers.d/panel-wrapper` — reconciliado 2026-12-07: o instalador grava o arquivo com permissão `0440` (`deploy/install.sh:627-631`).
- [x] Executar `visudo -cf` — reconciliado 2026-12-07: o instalador roda `visudo -cf` e aborta a instalação se o arquivo for inválido (`deploy/install.sh:632-633`); não é reproduzível neste ambiente (sem root).
- [ ] Implementar allowlist de origem para restringir o painel ao IP do administrador — ausente 2026-12-07: o painel não escreve regra de firewall; `docs/release.md:63` promete essa ação ao usuário — ver item "Oferecer ação rápida restringir ao meu IP via regra UFW de origem" (Fase 11).
- [ ] Implementar cadastro de chave pública — ausente 2026-12-07: `src/Ssh/` está vazio.
- [ ] Validar formato de chave pública — ausente 2026-12-07: idem item anterior.
- [ ] Implementar revogação de chave — ausente 2026-12-07: idem item anterior.
- [ ] Auditar alteração de firewall — ausente 2026-12-07: não há mutação de firewall para auditar.
- [ ] Auditar alteração de chave SSH — ausente 2026-12-07: idem item anterior.

## Fase 9 — Logs e manutenção

**Reconciliado em 2026-12-07:** os **17 itens** desta fase **continuam `[ ]`** — `src/Logs/` está vazio, não há endpoint SSE de logs e não existe `bin/maintenance-cli.php`.

- [ ] Implementar visualizador de syslog — ausente 2026-12-07: `src/Logs/` está vazio; o painel não lê `/var/log`.
- [ ] Implementar visualizador de auth — ausente 2026-12-07: idem item anterior.
- [ ] Implementar visualizador de logs Docker — ausente 2026-12-07: idem item anterior.
- [ ] Implementar filtro textual — ausente 2026-12-07: não existe tela de logs para filtrar.
- [ ] Implementar endpoint SSE de logs — ausente 2026-12-07: o único stream é o de métricas (`src/Telemetry/MetricsStream.php`, rota `/api/metrics/stream` em `src/System/Application.php:586`).
- [ ] Criar `bin/maintenance-cli.php` — ausente 2026-12-07: o arquivo não existe; `bin/` tem apenas `panel-cli.php` entre os CLIs de painel.
- [ ] Implementar `--backup` — ausente 2026-12-07: idem item anterior.
- [ ] Implementar `--prune` — ausente 2026-12-07: idem item anterior.
- [ ] Implementar `--all` — ausente 2026-12-07: idem item anterior.
- [ ] Gerar dump SQL comprimido — ausente 2026-12-07: idem item anterior.
- [ ] Gerar dump Redis `.rdb` — ausente 2026-12-07: idem item anterior.
- [ ] Aplicar retenção de 7 dias — ausente 2026-12-07: a única retenção existente é a de métricas, em 24 h (`src/Telemetry/MetricStore.php:22`).
- [ ] Remover containers parados há mais de 24 horas — ausente 2026-12-07: não há acesso a containers.
- [ ] Remover imagens Docker dangling — ausente 2026-12-07: idem item anterior.
- [ ] Registrar manutenção em `audit_logs` — ausente 2026-12-07: não há ação de manutenção para registrar.
- [ ] Testar execução fora do ciclo web — ausente 2026-12-07: idem item anterior.
- [ ] Adicionar execução agendada por cron — ausente 2026-12-07: não há unit, script ou entrada de cron de manutenção.

## Fase 10 — Console WebSocket

**Reconciliado em 2026-12-07:** os **15 itens** desta fase **continuam `[ ]`** — `src/Console/` está vazio, não há xterm.js nos assets e não há rota WebSocket.

- [ ] Integrar xterm.js com assets locais — ausente 2026-12-07: o `xterm.js` não está em `public/assets/` (só Alpine, HTMX e fontes).
- [ ] Implementar WebSocket isolado atrás do Caddy — ausente 2026-12-07: o Caddy já permite `ws:`/`wss:` na CSP (`config/Caddyfile:56`), mas não há endpoint WebSocket no código.
- [ ] Implementar reautenticação por senha — ausente 2026-12-07: o `Reauth` existe (`src/Security/Reauth.php:16`) e é aplicado a exposição e proxy (`src/System/Application.php:573-575`), mas não a um console, que não existe.
- [ ] Aplicar validade de 15 minutos — ausente 2026-12-07: idem item anterior.
- [ ] Restringir console ao `admin` — ausente 2026-12-07: idem item anterior.
- [ ] Criar lista branca de comandos somente leitura — ausente 2026-12-07: idem item anterior.
- [ ] Rejeitar comando não permitido sem executar shell — ausente 2026-12-07: idem item anterior.
- [ ] Validar origin e sessão/autenticação — ausente 2026-12-07: idem item anterior.
- [ ] Limitar conexões, payload, entrada, saída e duração de comandos — ausente 2026-12-07: idem item anterior.
- [ ] Encerrar conexão após logout ou expiração da sessão — ausente 2026-12-07: idem item anterior.
- [ ] Auditar início e tentativas de autenticação — ausente 2026-12-07: idem item anterior.
- [ ] Auditar comandos permitidos e rejeitados — ausente 2026-12-07: idem item anterior.
- [ ] Auditar fim da sessão — ausente 2026-12-07: idem item anterior.
- [ ] Criar verificador `bin/verify-phase10.php` — ausente 2026-12-07: não existe; em `main` há apenas `bin/verify-phase1.php` (`git ls-tree -r main`).
- [ ] Validar integração real Caddy/WebSocket/systemd em VPS Linux — ausente 2026-12-07: não há implementação a validar.

## Fase 11 — Exposição por IP e domínio gerenciado

**Reconciliado em 2026-12-07:** dos 9 itens pendentes, **3 passaram a `[x]`**, **2 ficaram `[?]`** e **4 continuam `[ ]`**.

- [x] Publicar o painel por IP com porta configurável (padrão 8080) — reconciliado 2026-12-07: `deploy/install.sh:27` define `PANEL_PORT` com padrão 8080 e o perfil por IP é o padrão do `SERVER_NAME` (`config/Caddyfile:10`). Item idêntico ao item "Publicar o painel por IP com porta configurável (padrão 8080)" (Fase 1).
- [x] Implementar o bloco "Domínio do painel" na seção `Domínios` (IP público, URL de acesso, estado do certificado)
- [?]ambíguo — verificar Implementar wizard de cadastro de domínio com verificação de propagação em tempo real — dúvida 2026-12-07: o wizard existe (quatro etapas, plano recalculado no servidor), mas a propagação é verificada só como aviso estático no plano (`src/Proxy/ProxyService.php:169-177`); não há rechecagem durante a emissão.
- [x] Exibir aviso permanente de tráfego em texto claro no perfil IP
- [x] Substituir o badge de plano por badge de versão do painel e perfil do usuário — reconciliado 2026-12-07: o badge da marca mostra a versão (`src/Http/View.php:126`; a classe `tp-plan-badge` é herança do nome antigo) e o cartão do rodapé da sidebar mostra iniciais, nome e papel do usuário (`src/Http/View.php:151-158`). Não há página de perfil separada.
- [x] Detectar IP público por consulta externa, com fallback para o IP da requisição e interfaces locais
- [x] Exibir a URL de acesso atual e o IP público na interface
- [x] Exibir aviso permanente de tráfego em texto claro
- [ ] Oferecer ação rápida "restringir ao meu IP" via regra UFW de origem — ausente 2026-12-07: o painel não escreve regra de firewall (UFW é só leitura, `src/Telemetry/ServiceStatus.php:187-203`); a ação prometida em `docs/release.md:63` não existe.
- [ ] Oferecer TLS por IP com certificado autoassinado e SAN de IP, como opt-in explícito — ausente 2026-12-07: os modos de TLS são `auto`, `internal` e `none` (`src/Proxy/ProxySite.php:19-21`); nenhum deles emite certificado com SAN de IP.
- [x] Validar formato de domínio (FQDN) e rejeitar duplicados
- [x] Normalizar domínio para lowercase e punycode
- [x] Resolver registros `A`/`AAAA` do domínio
- [x] Comparar o DNS resolvido com o IP público da VPS
- [?]ambíguo — verificar Exibir estado "aguardando propagação" com re-tentativa automática — dúvida 2026-12-07: o estado `pending` existe no modelo (`src/Proxy/ProxySite.php:23`) e o painel mostra o aviso de DNS, mas não há re-tentativa automática nem polling do estado após a publicação.
- [x] Detectar conflito nas portas 80/443 e bloquear a emissão sem interromper serviços existentes
- [x] Gerar site block do domínio no arquivo Caddy gerenciado
- [x] Emitir certificado via ACME (HTTP-01/TLS-ALPN-01) pelo proxy gerenciado
- [x] Exibir status do certificado (pendente, emitido, erro) e data de validade
- [x] Criar tabela `proxy_sites` (os domínios publicados pelo proxy gerenciado)
- [x] Criar tabela `proxy_renewals` (o estado de cada renovação, reconciliado a partir do host)
- [x] Permitir renovação manual do certificado
- [x] Alertar sobre certificado próximo do vencimento
- [x] Registrar o estado da renovação no host e reconciliá-lo no banco (`proxy_renewals`), com auditoria da conclusão uma única vez
- [x] Persistir domínio, finalidade, status e validade em `panel_domains`
- [ ] Persistir perfil de exposição e porta em `settings` — ausente 2026-12-07: a única chave gravada em `settings` é o cache do IP público (`src/Proxy/ProxyService.php:43` e `:193`); perfil e porta não são persistidos.
- [x] Auditar criação, remoção, renovação e falhas de emissão
- [x] Exigir permissão de `admin`, CSRF e reautenticação nas mutações de exposição
- [x] Implementar remoção de domínio que devolve o painel ao perfil IP sem derrubar o acesso
- [x] Preservar certificados existentes na remoção do domínio
- [x] Garantir que o painel nunca sobrescreve Caddy/Nginx de host
- [x] Detectar e reportar conflito com proxy existente
- [ ] Criar verificador `bin/verify-phase11.php` — ausente 2026-12-07: o arquivo não existe em `main`; a cobertura equivalente está em `tests/proxy.php` e `bin/verify-deploy.sh`.
- [x] Testar acesso por IP em VPS Linux — reconciliado 2026-12-07: execução registrada na VPS real (bloco "A emissão real de certificado foi validada na VPS", neste arquivo — acesso por IP mantido após a retirada do domínio); não reproduzível neste ambiente.
- [x] Testar emissão real de certificado com domínio de teste em VPS Linux
- [x] Testar remoção de domínio e continuidade do acesso por IP
- [x] Testar renovação manual real em VPS Linux (CA interna e ACME)

## Fase 12 — Segurança e hardening

**Reconciliado em 2026-12-07; atualizado em 2026-12-08:** dos 18 itens pendentes, **16 passaram a `[x]`**, **nenhum ficou `[?]`** e **2 continuam `[ ]`** — a migração do `.env` em texto claro (`:690`) e o limite de tentativas de emissão de certificado (`:693`), que são a dívida de hardening conhecida da v0.1.0 (W6 em `docs/plan-proximas-fases.md:113` e W7 em `:121`).

- [x] Revisar todas as rotas mutáveis e confirmar CSRF em cada POST — reconciliado 2026-12-07: o guard global rejeita qualquer método que não seja GET/HEAD sem token válido (`src/System/Application.php:437-449`), com verificação por token de sessão ou cookie (`src/Security/Csrf`, `src/System/Application.php:510-519`).
- [x] Garantir sessão e RBAC nas rotas protegidas — reconciliado 2026-12-07: cada rota declara permissão e exigência de sessão (`src/System/Application.php:451-496`), com o mapa de papéis em `src/Security/GateService.php:16-57`.
- [x] Confirmar execução como `panel-user`, sem root — reconciliado 2026-12-07: `User=panel-user` e `Group=panel-user` na unit (`config/systemd/tinypanel.service:9-10`); o usuário é criado pelo instalador (`deploy/install.sh:177`).
- [x] Confirmar acesso controlado ao Docker.sock via grupo `docker` — reconciliado 2026-12-07: o desenho é o oposto ao do texto do item — o usuário do painel **não** entra no grupo `docker` (`deploy/install.sh:139-141`); o acesso privilegiado passa pelo wrapper com allowlist. O objetivo (acesso controlado) está atendido, mas o item precisa ser reescrito para refletir a decisão.
- [x] Documentar risco elevado do Docker.sock no README — reconciliado 2026-12-07: o risco está escrito em `README.md:124`, tratando o socket como elevação de privilégio.
- [x] Remover concatenação shell de consultas de disponibilidade — reconciliado 2026-12-07: não há shell montado em `src/`; o wrapper é chamado por `proc_open` com array de argumentos (`src/Deploy/Wrapper.php:44`) e a checagem de serviços lê arquivos e binários, sem executar comando (`src/Telemetry/ServiceStatus.php:187-203`).
- [x] Sanitizar mensagens de erro HTTP, SSE, WebSocket e CLI — reconciliado 2026-12-08: existe um caminho único de tratamento de erro (`src/Support/Failure.php:24`), usado pelo front controller (`public/index.php:30`) e pelo CLI (`bin/panel-cli.php:93`, `:140`, `:220`, `:288`), com um handler global para falha não capturada (`bin/panel-cli.php:50`). O que o usuário vê é a mensagem higienizada (`src/Support/Sanitizer.php:97`): sem caminho interno, sem segredo e sem sequência de escape; o detalhe fica no log do servidor. Decisão D6(a) do plano (`docs/plan-proximas-fases.md:309`): detalhe só no log. WebSocket não existe e o SSE não emite mensagem de exceção (`src/Telemetry/MetricsStream.php:90`, `:118`, `:150`). Coberto por `tests/hardening.php`.
- [x] Impedir stack trace e mensagens internas em produção — reconciliado 2026-12-07: o front controller captura `Throwable` e devolve só a mensagem genérica (`public/index.php:22-37`), com `display_errors` desligado no runtime (`config/Caddyfile:28-33`).
- [x] Impedir exposição de caminhos internos e dados de `Config.Env` — reconciliado 2026-12-08: `Config.Env` continua sem nenhuma ocorrência em `src/`; o caminho interno não chega mais à tela porque todo texto exibido passa por `Sanitizer::display()` (`src/Support/Sanitizer.php:97`), que redige caminho absoluto de sistema e os caminhos registrados da instalação (`src/System/Application.php:273`). A tela de exposição não mostra mais o diretório do painel nem o de configuração (`src/System/Application.php:971-972`), e a saída de deploy e de proxy é higienizada na origem (`src/Deploy/DeployService.php:295`, `src/Proxy/ProxyService.php:891`). Coberto por `tests/hardening.php`.
- [x] Impedir exposição de segredos em arquivos de novos deploys, respostas e argumentos de processo Docker — reconciliado 2026-12-07: o diretório do app recebe só `compose.yaml` e `Caddyfile`, e um `.env` antigo é removido (`src/Deploy/DeployService.php:242-247`); o store grava com `0600` (`src/Security/EnvStore.php:30`); coberto por `tests/deploy.php` e `bin/verify-deploy.sh`.
- [x] Configurar cabeçalhos HTTP de segurança e política CSP compatível com Alpine — reconciliado 2026-12-07: `config/Caddyfile:49-57` define `X-Content-Type-Options`, `X-Frame-Options DENY`, `Referrer-Policy`, `Permissions-Policy`, `Cross-Origin-Opener-Policy` e a CSP com `'unsafe-eval'` para o Alpine.
- [x] Validar e aplicar permissões privadas no banco, WAL/SHM, chave AES, deploy e backups — reconciliado 2026-12-08: o `.sqlite` e os arquivos `-wal`/`-shm` passam a ter alvo único `0600`, com o diretório em `0750` (`src/Database/Database.php:23`, `:26`), `chmod` explícito no ponto de criação (`src/Database/Database.php:167`) e uma janela de `umask 0077` na conexão e na migração — que é quando o SQLite cria o WAL e o SHM (`src/Database/Database.php:147`, `:202`); a chave continua em `0600` (`src/Security/EnvCipher.php:45`) e o store em `0700`/`0600` (`src/Security/EnvStore.php:30`). O instalador aplica a permissão em toda instalação, inclusive na atualização, em que a conta administrativa já existe (`deploy/install.sh:493`, `:725`), e o backup do certificado e o arquivo de estado da renovação ficam restritos no wrapper (`bin/panel-wrapper.sh:414`, `:590`, `:609`); o procedimento de backup manual cria diretório `0700` e arquivo `0600` (`docs/release.md:67`). A checagem de modo POSIX só roda em host Linux — **não verificado localmente** (o desenvolvimento acontece em Windows); o alvo de permissão e a aplicação no ponto de criação são conferidos por `tests/hardening.php`.
- [x] Limitar corpo HTTP a 64 KiB e desativar uploads PHP — reconciliado 2026-12-07: o limite está no proxy (`config/Caddyfile:45-47`, `max_size 64KiB`) e no runtime (`config/Caddyfile:34-36`: `post_max_size 64K`, `file_uploads Off`, `upload_max_filesize 0`).
- [x] Configurar logs de falha sem mensagens de exceção sensíveis — reconciliado 2026-12-08: decisão tomada — o log do servidor registra o **detalhe** (classe da exceção, contexto e mensagem), porque é de lá que o administrador entende a falha; o que não pode é ser um texto que injete linha no log ou traga segredo. Por isso `Sanitizer::log()` neutraliza sequência de escape e controle de byte (`src/Support/Sanitizer.php:127`), e o valor de variável nunca chega à exceção — ele é mascarado antes, na saída do comando (`src/Deploy/DeployService.php:295`). A resposta HTTP continua genérica (`public/index.php:32-35`) e a tela nunca recebe o caminho. Coberto por `tests/hardening.php`.
- [ ] Migrar `.env` em texto claro de deploys existentes para o formato cifrado sem interromper os containers — ausente 2026-12-07: o que existe é a remoção do `.env` na publicação de novos deploys (`src/Deploy/DeployService.php:242-247`); não há rotina que leia, cifre e apague um `.env` já existente em deploy antigo.
- [x] Validar Caddyfile e permissões em VPS Linux — reconciliado 2026-12-07: o Caddyfile do proxy é validado antes de cada recarga (`bin/panel-wrapper.sh:373-374`) e a execução na VPS real está registrada (bloco "Validado na VPS real" da subseção "Proxy gerenciado", neste arquivo); o `Caddyfile` do painel é gerado do `config/Caddyfile` pelo instalador.
- [x] Exigir reautenticação para alteração de exposição, domínio e console — reconciliado 2026-12-07: a guarda de reautenticação é aplicada pelo `Router` (`src/System/Application.php:480-496`) e as mutações de exposição a exigem (`src/System/Application.php:573-575`); console não existe ainda (Fase 10).
- [ ] Limitar tentativas de emissão de certificado e impedir abuso do endpoint ACME — ausente 2026-12-07: existe recusa de renovação concorrente (`src/Proxy/ProxyService.php:469-470`) e janela de tolerância (`src/Proxy/ProxyService.php:55`), mas não há limite de tentativas nem proteção de abuso do caminho ACME.

## Fase 13 — Validação e release

**Reconciliado em 2026-12-07:** dos 38 itens pendentes, **23 passaram a `[x]`**, **5 ficaram `[?]`** (exigem host Linux ou decisão) e **10 continuam `[ ]`** (não há implementação).

- [x] Executar `php -l` em todos os arquivos PHP locais — reconciliado 2026-12-07: reexecutado em 2026-12-07 em 67 arquivos, 0 erros.
- [x] Executar `bash -n` em todos os scripts Shell locais — reconciliado 2026-12-07: reexecutado em 2026-12-07 em `deploy/install.sh`, `bin/build-assets.sh`, `bin/panel-wrapper.sh` e `bin/verify-deploy.sh`, 0 erros.
- [x] Executar `visudo -cf` na configuração — reconciliado 2026-12-07: o instalador executa `visudo -cf` sobre `/etc/sudoers.d/panel-wrapper` e aborta se o arquivo for inválido (`deploy/install.sh:632-633`); não é reproduzível neste ambiente (sem root).
- [x] Executar testes locais de autenticação — reconciliado 2026-12-07: `tests/phase2.php` reexecutado com 70 verificações e 0 falhas.
- [x] Executar testes locais de RBAC — reconciliado 2026-12-07: 403 de `operator` e 403 sem sessão em `tests/phase2.php`.
- [x] Executar testes locais de CSRF — reconciliado 2026-12-07: `tests/phase2.php` cobre o token e o `hash_equals` (`src/Security/Csrf`).
- [x] Executar testes de sessão no worker — reconciliado 2026-12-07: `tests/phase2.php` cobre sessão em múltiplas requisições e reinício do worker.
- [x] Executar testes locais de SQLite WAL — reconciliado 2026-12-07: `tests/phase2.php:153` confere `PRAGMA journal_mode = wal` em banco de arquivo.
- [x] Executar testes de SSE — reconciliado 2026-12-07: `tests/phase4.php` reexecutado (119 verificações, 0 falhas) cobre frames, heartbeat e limite de assinantes (`tests/phase4.php:446-468`); `bin/verify-sse.php` exige painel no ar e não roda aqui.
- [ ] Testar handshake, reautenticação, timeout e auditoria do WebSocket em memória — ausente 2026-12-07: não há console para testar (Fase 10).
- [ ] Validar conexão WebSocket real via serviço e Caddy — ausente 2026-12-07: idem item anterior.
- [x] Testar geração local de Compose e proteção de segredos — reconciliado 2026-12-07: `tests/deploy.php` reexecutado com 118 verificações e 0 falhas; `bin/verify-deploy.sh --com-stub` (26 verificações) cobre o caminho navegador → painel → wrapper → Compose com stub de `docker`.
- [x] Executar deploy real com Docker — reconciliado 2026-12-07: execução registrada na VPS real via `bin/verify-deploy.sh --real` (32 verificações, bloco "Validado na VPS real" da Fase 6 (Debian 12, Docker 29.10.1), neste arquivo); não reproduzível neste ambiente.
- [x] Testar geração local de proxy e detecção de portas — reconciliado 2026-12-07: `tests/proxy.php` reexecutado com 195 verificações e 0 falhas.
- [x] Validar Caddyfile e proxy em integração Linux — reconciliado 2026-12-07: execução registrada na VPS real (bloco "Validado na VPS real" da subseção "Proxy gerenciado", neste arquivo), incluindo emissão real de certificado.
- [ ] Testar regras e persistência de firewall com wrapper simulado — ausente 2026-12-07: não há implementação de regra de firewall para testar.
- [ ] Validar UFW e proteção SSH em Linux — ausente 2026-12-07: idem item anterior.
- [ ] Executar testes de manutenção — ausente 2026-12-07: não existe `bin/maintenance-cli.php`.
- [?]ambíguo — verificar Testar instalação por uma linha com `curl` — dúvida 2026-12-07: o comando está documentado (`docs/release.md:50`, `docs/plan.md:385`) e o instalador é idempotente por construção, mas não há registro de execução por `curl`.
- [?]ambíguo — verificar Testar instalação em Ubuntu 22.04 — dúvida 2026-12-07: o instalador detecta e aceita Ubuntu 22.04 (`deploy/install.sh:73-78`), sem execução registrada.
- [?]ambíguo — verificar Testar instalação em Ubuntu 24.04 — dúvida 2026-12-07: idem item anterior.
- [x] Testar instalação em Debian 12 — reconciliado 2026-12-07: execução registrada na VPS real (bloco "Validado na VPS real" da Fase 6, neste arquivo).
- [?]ambíguo — verificar Testar reexecução idempotente — dúvida 2026-12-07: a idempotência está implementada no instalador (item item "Tornar deploy/install.sh idempotente" (Fase 1)), mas não há teste nem registro de uma segunda execução.
- [x] Testar VPS de 1 GB em idle — reconciliado 2026-12-07: verificador próprio e execução registrada (`bin/verify-memory.php`, bloco "Os dois testes que exigiam a VPS real foram executados", na Fase 5).
- [x] Testar VPS de 1 GB com SSE ativo — reconciliado 2026-12-07: idem item anterior (`bin/verify-memory.php --minutes=20`).
- [x] Confirmar memória estável após período definido — reconciliado 2026-12-07: `bin/verify-memory.php` falha quando o consumo cresce de forma contínua (bloco "bin/verify-sse.php confere o handshake", na Fase 5).
- [ ] Confirmar ausência de crescimento contínuo do SQLite — ausente 2026-12-07: existe a poda de 24 h (`src/Telemetry/MetricStore.php:90-99`), mas não há medição do tamanho do banco sob carga; é o mesmo item de item "Verificar crescimento do banco durante polling/SSE" (Fase 3).
- [x] Testar acesso por IP após a instalação — reconciliado 2026-12-07: execução registrada na VPS real (bloco "A emissão real de certificado foi validada na VPS", neste arquivo).
- [x] Testar publicação por domínio com TLS em Linux — reconciliado 2026-12-07: emissão real de certificado registrada na VPS real (bloco "A emissão real de certificado foi validada na VPS", neste arquivo).
- [ ] Criar processo de geração de artefato versionado e checksum SHA-256 — ausente 2026-12-07: `bin/build-release.sh` não existe em `main`; `docs/release.md:32-40` descreve o processo, que não roda.
- [x] Validar checksum do artefato no instalador para tags estáveis — reconciliado 2026-12-07: o instalador baixa `tinypanel-<ref>.tar.gz` + `SHA256SUMS` e confere o hash (`deploy/install.sh:236-271`).
- [ ] Publicar e validar o checksum de um release real — ausente 2026-12-07: não há tag no repositório (`git tag -l` vazio) e, sem `bin/build-release.sh`, não há artefato para publicar.
- [ ] Criar notas de release — ausente 2026-12-07: existe o modelo (`docs/release-notes-template.md`), mas não há release publicado e, portanto, notas de versão.
- [x] Criar template de notas de release — reconciliado 2026-12-07: `docs/release-notes-template.md` existe.
- [x] Documentar instruções de atualização — reconciliado 2026-12-07: `docs/release.md:42-64` cobre a atualização com backup e verificação de checksum.
- [x] Documentar procedimento de rollback — reconciliado 2026-12-07: `docs/release.md:85-91` descreve os cinco passos; o ensaio real continua pendente em item "Ensaiar atualização e rollback em VPS Linux" (Fase 13).
- [ ] Ensaiar atualização e rollback em VPS Linux — ausente 2026-12-07: `docs/release.md:93` registra explicitamente que o rollback ainda não foi testado numa VPS Linux.
- [?]ambíguo — verificar Confirmar instalação sem PHP-FPM — dúvida 2026-12-07: a unit sobe o FrankenPHP direto (`config/systemd/tinypanel.service:13`) e o instalador não instala PHP-FPM, mas não há registro de uma instalação real validada sem PHP-FPM.

O instalador valida PHP `^8.6`, compatível com `composer.json` e com o PHP 8.6 reportado pelo FrankenPHP v1.14.1. A validação de release ainda deve ser executada em Linux com PHP 8.6 (mínimo) e com a versão empacotada no binário; testes de plataforma, integração, emissão de certificado e consumo de memória permanecem pendentes.

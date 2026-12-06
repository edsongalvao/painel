# TODO — Painel Administrativo da VPS

**Versão:** 1.1  
**Data:** 2026-12-04  
**Arquitetura:** FrankenPHP com PHP `^8.6` Worker mode, SQLite WAL, SSE, WebSocket, binário único, exposição por IP com domínio gerenciado pelo painel  
**Correlação:** este checklist detalha as 13 fases operacionais; o mapeamento para as 9 fases macro está em [plan.md](./plan.md).

---

## Fase 1 — Estrutura e runtime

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
- [ ] Validar Ubuntu 22.04
- [ ] Validar Ubuntu 24.04
- [ ] Validar Debian 12
- [ ] Validar PHP 8.6 (mínimo), PHP do binário fixado e extensões obrigatórias
- [ ] Validar Docker e Docker Compose Plugin
- [x] Fixar versão do FrankenPHP no release
- [x] Validar checksum do runtime
- [ ] Empacotar assets no binário/release
- [x] Documentar rollback do release
- [ ] Conferir a inicialização sem PHP-FPM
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

- [x] Criar migração para `users`
- [x] Criar migração para `sessions`
- [x] Criar migração para `audit_logs`
- [x] Criar setup da conta inicial `admin`
- [x] Implementar `password_hash`
- [x] Implementar login e logout
- [ ] Configurar cookie `HttpOnly`
- [ ] Configurar cookie `SameSite=Lax`
- [ ] Configurar cookie `Secure` quando HTTPS estiver ativo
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
- [ ] Configurar retenção de amostras de 24 horas
- [ ] Configurar limite de uma amostra por minuto
- [ ] Testar concorrência de leitura e escrita
- [x] Definir timeout e transações curtas
- [ ] Verificar crescimento do banco durante polling/SSE

A camada de banco e as nove tabelas foram criadas na migração 1 (Fase 2). A retenção de amostras, o limite de uma por minuto, o teste de concorrência e a verificação de crescimento dependem da telemetria e ficam para as fases 5 e 13.

## Fase 4 — Interface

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
- [ ] Criar drawer de inspeção
- [ ] Criar modal de deploy
- [x] Criar estados de loading
- [ ] Criar estados de sucesso
- [x] Criar estados de erro
- [x] Criar estados vazios
- [x] Criar toolbar de lista com busca, filtros, refresh e ação primária
- [ ] Criar tabela com ordenação, ações por linha e paginação
- [ ] Criar formulário de dois campos por linha com campo somente leitura copiável
- [ ] Criar chips de seleção com contador, pills de status e badge de contagem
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
- [ ] Implementar wizard `static_php`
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
webroot, com permissão `0600` e dono do `panel-user` — o mesmo caminho e as mesma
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
ação de retirar o domínio (com a nota de que o acesso por IP continua
funcionando). O botão `Adicionar domínio` abre o wizard já com o destino
"Painel" marcado.

Em seguida vem o estado do proxy (proxy gerenciado, portas 80 e 443, proxies
externos no host), a lista dos sites publicados com o prazo do certificado, e
o wizard de publicação em quatro etapas — domínio, destino (aplicação, painel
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
que a unidade tem permissão de gravar; e o Caddy organiza os certificados por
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

O bloco de domínios avisa quando o certificado está perto de vencer: dentro
de **30 dias** o aviso é âmbar, dentro de **7 dias** (ou já vencido) é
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

- [ ] Implementar provisionamento PostgreSQL
- [ ] Implementar provisionamento MySQL
- [ ] Implementar provisionamento Redis
- [ ] Gerar senhas aleatórias
- [ ] Criar volume persistente
- [ ] Isolar bancos em `panel_internal_net`
- [ ] Criptografar credenciais em repouso
- [ ] Implementar iniciar/parar/reiniciar
- [ ] Implementar remoção com confirmação
- [ ] Implementar inspeção de container
- [ ] Auditar ações de containers
- [ ] Registrar erro sem expor segredos

## Fase 8 — Firewall e SSH

- [ ] Implementar wrapper `bin/panel-wrapper.sh`
- [ ] Criar regras `allow`
- [ ] Criar regras `deny`
- [ ] Criar regras `delete`
- [ ] Detectar porta SSH ativa
- [ ] Bloquear allowlist ou deny de porta SSH ativa
- [ ] Validar argumentos do wrapper
- [ ] Aplicar allowlist de comandos privilegiados
- [ ] Configurar `/etc/sudoers.d/panel-wrapper`
- [ ] Executar `visudo -cf`
- [ ] Implementar allowlist de origem para restringir o painel ao IP do administrador
- [ ] Implementar cadastro de chave pública
- [ ] Validar formato de chave pública
- [ ] Implementar revogação de chave
- [ ] Auditar alteração de firewall
- [ ] Auditar alteração de chave SSH

## Fase 9 — Logs e manutenção

- [ ] Implementar visualizador de syslog
- [ ] Implementar visualizador de auth
- [ ] Implementar visualizador de logs Docker
- [ ] Implementar filtro textual
- [ ] Implementar endpoint SSE de logs
- [ ] Criar `bin/maintenance-cli.php`
- [ ] Implementar `--backup`
- [ ] Implementar `--prune`
- [ ] Implementar `--all`
- [ ] Gerar dump SQL comprimido
- [ ] Gerar dump Redis `.rdb`
- [ ] Aplicar retenção de 7 dias
- [ ] Remover containers parados há mais de 24 horas
- [ ] Remover imagens Docker dangling
- [ ] Registrar manutenção em `audit_logs`
- [ ] Testar execução fora do ciclo web
- [ ] Adicionar execução agendada por cron

## Fase 10 — Console WebSocket

- [ ] Integrar xterm.js com assets locais
- [ ] Implementar WebSocket isolado atrás do Caddy
- [ ] Implementar reautenticação por senha
- [ ] Aplicar validade de 15 minutos
- [ ] Restringir console ao `admin`
- [ ] Criar lista branca de comandos somente leitura
- [ ] Rejeitar comando não permitido sem executar shell
- [ ] Validar origin e sessão/autenticação
- [ ] Limitar conexões, payload, entrada, saída e duração de comandos
- [ ] Encerrar conexão após logout ou expiração da sessão
- [ ] Auditar início e tentativas de autenticação
- [ ] Auditar comandos permitidos e rejeitados
- [ ] Auditar fim da sessão
- [ ] Criar verificador `bin/verify-phase10.php`
- [ ] Validar integração real Caddy/WebSocket/systemd em VPS Linux

## Fase 11 — Exposição por IP e domínio gerenciado

- [ ] Publicar o painel por IP com porta configurável (padrão 8080)
- [x] Implementar o bloco "Domínio do painel" na seção `Domínios` (IP público, URL de acesso, estado do certificado)
- [ ] Implementar wizard de cadastro de domínio com verificação de propagação em tempo real
- [x] Exibir aviso permanente de tráfego em texto claro no perfil IP
- [ ] Substituir o badge de plano por badge de versão do painel e perfil do usuário
- [x] Detectar IP público por consulta externa, com fallback para o IP da requisição e interfaces locais
- [x] Exibir a URL de acesso atual e o IP público na interface
- [x] Exibir aviso permanente de tráfego em texto claro
- [ ] Oferecer ação rápida "restringir ao meu IP" via regra UFW de origem
- [ ] Oferecer TLS por IP com certificado autoassinado e SAN de IP, como opt-in explícito
- [x] Validar formato de domínio (FQDN) e rejeitar duplicados
- [x] Normalizar domínio para lowercase e punycode
- [x] Resolver registros `A`/`AAAA` do domínio
- [x] Comparar o DNS resolvido com o IP público da VPS
- [ ] Exibir estado "aguardando propagação" com re-tentativa automática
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
- [ ] Persistir perfil de exposição e porta em `settings`
- [x] Auditar criação, remoção, renovação e falhas de emissão
- [x] Exigir permissão de `admin`, CSRF e reautenticação nas mutações de exposição
- [x] Implementar remoção de domínio que devolve o painel ao perfil IP sem derrubar o acesso
- [x] Preservar certificados existentes na remoção do domínio
- [x] Garantir que o painel nunca sobrescreve Caddy/Nginx de host
- [x] Detectar e reportar conflito com proxy existente
- [ ] Criar verificador `bin/verify-phase11.php`
- [ ] Testar acesso por IP em VPS Linux
- [x] Testar emissão real de certificado com domínio de teste em VPS Linux
- [x] Testar remoção de domínio e continuidade do acesso por IP
- [x] Testar renovação manual real em VPS Linux (CA interna e ACME)

## Fase 12 — Segurança e hardening

- [ ] Revisar todas as rotas mutáveis e confirmar CSRF em cada POST
- [ ] Garantir sessão e RBAC nas rotas protegidas
- [ ] Confirmar execução como `panel-user`, sem root
- [ ] Confirmar acesso controlado ao Docker.sock via grupo `docker`
- [ ] Documentar risco elevado do Docker.sock no README
- [ ] Remover concatenação shell de consultas de disponibilidade
- [ ] Sanitizar mensagens de erro HTTP, SSE, WebSocket e CLI
- [ ] Impedir stack trace e mensagens internas em produção
- [ ] Impedir exposição de caminhos internos e dados de `Config.Env`
- [ ] Impedir exposição de segredos em arquivos de novos deploys, respostas e argumentos de processo Docker
- [ ] Configurar cabeçalhos HTTP de segurança e política CSP compatível com Alpine
- [ ] Validar e aplicar permissões privadas no banco, WAL/SHM, chave AES, deploy e backups
- [ ] Limitar corpo HTTP a 64 KiB e desativar uploads PHP
- [ ] Configurar logs de falha sem mensagens de exceção sensíveis
- [ ] Migrar `.env` em texto claro de deploys existentes para o formato cifrado sem interromper os containers
- [ ] Validar Caddyfile e permissões em VPS Linux
- [ ] Exigir reautenticação para alteração de exposição, domínio e console
- [ ] Limitar tentativas de emissão de certificado e impedir abuso do endpoint ACME

## Fase 13 — Validação e release

- [ ] Executar `php -l` em todos os arquivos PHP locais
- [ ] Executar `bash -n` em todos os scripts Shell locais
- [ ] Executar `visudo -cf` na configuração
- [ ] Executar testes locais de autenticação
- [ ] Executar testes locais de RBAC
- [ ] Executar testes locais de CSRF
- [ ] Executar testes de sessão no worker
- [ ] Executar testes locais de SQLite WAL
- [ ] Executar testes de SSE
- [ ] Testar handshake, reautenticação, timeout e auditoria do WebSocket em memória
- [ ] Validar conexão WebSocket real via serviço e Caddy
- [ ] Testar geração local de Compose e proteção de segredos
- [ ] Executar deploy real com Docker
- [ ] Testar geração local de proxy e detecção de portas
- [ ] Validar Caddyfile e proxy em integração Linux
- [ ] Testar regras e persistência de firewall com wrapper simulado
- [ ] Validar UFW e proteção SSH em Linux
- [ ] Executar testes de manutenção
- [ ] Testar instalação por uma linha com `curl`
- [ ] Testar instalação em Ubuntu 22.04
- [ ] Testar instalação em Ubuntu 24.04
- [ ] Testar instalação em Debian 12
- [ ] Testar reexecução idempotente
- [ ] Testar VPS de 1 GB em idle
- [ ] Testar VPS de 1 GB com SSE ativo
- [ ] Confirmar memória estável após período definido
- [ ] Confirmar ausência de crescimento contínuo do SQLite
- [ ] Testar acesso por IP após a instalação
- [ ] Testar publicação por domínio com TLS em Linux
- [ ] Criar processo de geração de artefato versionado e checksum SHA-256
- [ ] Validar checksum do artefato no instalador para tags estáveis
- [ ] Publicar e validar o checksum de um release real
- [ ] Criar notas de release
- [ ] Criar template de notas de release
- [ ] Documentar instruções de atualização
- [ ] Documentar procedimento de rollback
- [ ] Ensaiar atualização e rollback em VPS Linux
- [ ] Confirmar instalação sem PHP-FPM

O instalador valida PHP `^8.6`, compatível com `composer.json` e com o PHP 8.6 reportado pelo FrankenPHP v1.14.1. A validação de release ainda deve ser executada em Linux com PHP 8.6 (mínimo) e com a versão empacotada no binário; testes de plataforma, integração, emissão de certificado e consumo de memória permanecem pendentes.

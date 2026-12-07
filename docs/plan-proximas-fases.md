# Plano das próximas fases — TinyPanel

**Base:** [`status-2026-12-07.md`](./status-2026-12-07.md) (retrato verificável) e [`todo.md`](./todo.md) reconciliado com o código em 2026-12-07.
**Estado do código:** `main` @ `972c520` (igual a `origin/main`), **sem tag**, `VERSION` = `0.1.0`.
**O que este documento é:** um caminho executável do estado atual até um release instalável e verificável, com as decisões de produto explicitadas onde elas são do dono. Ele **não** escolhe a ordem do trabalho — as duas opções estão detalhadas na seção 2, com o mesmo peso, e a escolha é do dono do produto.

**Nada descrito aqui foi executado.** Todas as mudanças de código, script e infra listadas como trabalho estão **descritas**, não feitas. O repositório só recebeu alteração em `docs/`.

**Convenção de referência:** as citações no formato `todo.md:NNN` (usadas nas seções 2, 3, 5 e 6) identificam **itens do checklist** pela numeração de linha que tinham no `todo.md` **antes** da reconciliação de 2026-12-07. A reconciliação mudou a numeração de linha, mas **não mudou o texto nem a ordem dos itens** — para localizar qualquer um deles, use o texto do item e a fase. Citações como `deploy/install.sh:236-271` ou `config/Caddyfile:49-57` continuam válidas, porque apontam para arquivos que não foram alterados.

---

## 1. Situação em uma tela

1. O painel funciona: proxy gerenciado com ACME, deploy por Compose com segredos cifrados, telemetria por SSE, sessão/RBAC/CSRF auditados — **756 verificações locais, 0 falhas**, `php -l` sem erro em 67 arquivos.
2. Do checklist de 304 itens, **210 estão concluídos, 19 ficaram ambíguos e 75 são realmente ausentes**; o trabalho que falta está concentrado nas Fases 7 a 10 (bancos, firewall, chaves SSH, logs, manutenção e console), que são 55 itens de produto ainda não escritos.
3. **Não existe release instalável com checksum:** faltam `bin/build-release.sh` e `bin/verify-release.sh`, não há nenhuma tag no repositório e o `VERSION` continua em `0.1.0` — o caminho descrito em [`release.md`](./release.md) hoje não roda.
4. O caminho mais curto até produção é: fechar o hardening de mensagens e segredos → gerar o artefato → criar a tag `v0.1.0` → ensaiar instalação e rollback em um host Linux; só depois disso as fases de produto.
5. Existem **duas ordens possíveis** (A: seguir o relatório anterior; B: acelerar para produção com hardening + release mínimo) — ambas detalhadas na seção 2, com o mesmo nível de detalhe, sem escolha feita aqui.

---

## 2. As duas ordens possíveis

As duas ordens usam **os mesmos blocos de trabalho** (descritos em detalhe na seção 3). O que muda é a sequência e o que fica para trás em cada momento. Nenhuma das duas é recomendada neste documento.

### Ordem A — a ordem do relatório anterior

Sequência do relatório `status-2026-12-07.md:207` (2 → 5 → 1 → 3 → 4 → 6). O passo 2 (reconciliação do `todo.md`) já foi feito nesta passagem; o restante é:

| Passo | Blocos | Itens do `todo.md` que fecha | Critério de saída | Dependências | Esforço | Fica para trás |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **A1** | W4, W5, W6, W7 (hardening completo) | Fase 12: `:648`, `:650`, `:653`, `:655`, `:656`, `:659` | Nenhuma mensagem de erro carrega caminho interno; permissões do `.sqlite`/WAL/SHM aplicadas; limite de emissão de ACME ativo; `.env` antigo cifrado sem derrubar container | Decisão D2; só é verificável no Linux para permissões | M + P + M + M | Toda a instalação real |
| **A2** | W1, W3, W2, W20 (caminho de release + documentos) | Fase 13: `:692`, `:694`, `:695`; Fase 1: `:31` | `bash bin/verify-release.sh` verde; `bash bin/build-release.sh v0.1.0` gera `dist/tinypanel-v0.1.0.tar.gz` + `SHA256SUMS`; `sha256sum -c SHA256SUMS` confere; tag `v0.1.0` publicada | Credenciais de escrita no repositório; decisão D3 | M + P + P | Validação em Ubuntu/Debian; console; UI |
| **A3** | W9, W10, W11, W8 (exposição) | Fase 11: `:604`, `:610`, `:611`, `:616`, `:627`, `:634` | Propagação de DNS com re-tentativa; perfil e porta persistidos; ação "restringir ao meu IP" funcionando; `bin/verify-phase11.php` verde | A2 (precisa de release para ser testado em campo) | M + M + P + M | Console; UI; bancos; firewall; logs |
| **A4** | W13, W14, W15 (Fases de produto do plano) | Fase 7 (12), Fase 8 (10 restantes), Fase 9 (17) | Provisionamento de banco, regras de firewall e chaves SSH, e `bin/maintenance-cli.php --all` gravando em `audit_logs` | Docker e root no host | G + G + G | Console (Fase 10) |
| **A5** | W16, W17, W19, W12 (console, UI, banco, preset) | Fase 10 (15), Fase 4 (6), Fase 3 (2), Fase 6 (1) | Console WebSocket com lista branca de comandos; tabela com ordenação e paginação; teste de concorrência do SQLite; preset `static_php` | Decisão D4 (console) antes de W16 | G + M + P + M | Validação de plataforma |
| **A6** | W18 (validações de plataforma) | Fase 1: `:24`, `:25`; Fase 13: `:681`, `:682`, `:683`, `:685`, `:700` | Instalação por `curl` executada em Ubuntu 22.04 e 24.04 e Debian 12, com segunda execução idempotente e sem PHP-FPM | Acesso a host Linux | M (+ logística) | — |

**Consequência da Ordem A:** o primeiro release sai **mais endurecido** e com a exposição por domínio já completa, mas ele chega **depois** das três fases de produto mais pesadas (bancos, firewall/SSH, logs/manutenção) e **depois** do console. Quem quer usar o painel de verdade para gerenciar a própria VPS espera muito mais.

### Ordem B — acelerar para produção (hardening + release mínimo)

| Passo | Blocos | Itens do `todo.md` que fecha | Critério de saída | Dependências | Esforço | Fica para trás |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **B1** | W4, W5 (hardening **mínimo**: o que impede publicar) | Fase 12: `:648`, `:650`, `:653`, `:655` | Resposta HTTP sem caminho interno nem detalhe de exceção; log de servidor com o mínimo necessário; permissões do `.sqlite`/WAL/SHM aplicadas | Decisão D2 (escopo mínimo) | M + P | Limite de ACME (`:659`) e migração de `.env` (`:656`) |
| **B2** | W1, W3, W2, W20 (caminho de release + documentos) | Fase 13: `:692`, `:694`, `:695`; Fase 1: `:31` | Idem A2 — verificador verde, artefato gerado e conferido, tag `v0.1.0` publicada | Credenciais; decisão D3 | M + P + P | — |
| **B3** | W18 (validações de plataforma) | Fase 1: `:24`, `:25`; Fase 13: `:681`-`:683`, `:685`, `:700` | Instalação por `curl` em Ubuntu 22.04 e 24.04 e Debian 12, idempotência comprovada, ausência de PHP-FPM, **rollback ensaiado** | Hosts Linux | M (+ logística) | — |
| **B4** | W6, W7 (completar o hardening) | Fase 12: `:659`, `:656` | Limite de tentativas de ACME e migração de `.env` antigo sem derrubar o container | B2 | M + M | — |
| **B5** | W8 (restringir a exposição) | Fase 8: `:555`; Fase 11: `:610` | Regra UFW de origem aplicada e reversível, com botão na tela e leitura do estado | B2; cuidado com autoinstalação | M | — |
| **B6** | W9, W10, W11 (melhorar a exposição) | Fase 11: `:604`, `:611`, `:616`, `:627`, `:634` | Idem A3 | B2 | M + M + P | Console; UI; bancos; firewall; logs |
| **B7** | W17 (UI do checklist) | Fase 4: `:117`, `:118`, `:120`, `:124`, `:125`, `:126` | Tabela com ordenação, ações por linha e paginação; drawer, modal, estado de sucesso, formulário de dois campos e chip de seleção | Telas reais de dados | M | Console; bancos; firewall; logs |
| **B8** | W19, W12 (qualidade do banco e preset) | Fase 3: `:94`, `:96`; Fase 6: `:206`; Fase 13: `:689` | Teste de leitura e escrita simultânea; medição de crescimento do `.sqlite` sob SSE; preset `static_php` | Decisão do dono sobre o que `static_php` significa | P + M | Console; bancos; firewall; logs |
| **B9** | W13, W14, W15 (Fases de produto do plano) | Fase 7 (12), Fase 8 (10), Fase 9 (17) | Idem A4 | Docker e root | G + G + G | Console |
| **B10** | W16 (console) | Fase 10 (15) | Console WebSocket com lista branca de comandos e auditoria, atrás do Caddy | Decisão D4 | G | — |

**Consequência da Ordem B:** o release sai **antes** e a validação de plataforma acontece **logo depois** dele, o que dá um produto usável em produção bem antes. Em troca, o release inicial carrega uma dívida de hardening conhecida (limite de ACME, migração de `.env`) e as fases de produto continuam exatamente onde estavam.

**Comparação direta:** as duas ordens terminam nos mesmos lugares e usam os mesmos blocos; a diferença é *quando* o produto é publicado e *quanto* da dívida de hardening entra no primeiro release. A escolha é do dono (decisão **D1**).

---

## 3. Plano por item

Cada bloco abaixo é um trabalho concreto. **Esforço** é relativo e medido em escopo, não em horas:

- **P (Pequeno)** — cabe em uma sessão curta: um arquivo, uma tela, um comando, sem decisão de produto e sem dependência externa.
- **M (Médio)** — toca mais de uma camada (tela + API + banco + teste) ou depende de um ambiente externo (Linux, Docker, VPS) para ser conferido.
- **G (Grande)** — é um subsistema novo: módulo, wrapper privilegiado, protocolo ou tela inteira, com decisões de produto e verificadores próprios.

---

### W1 — Gerar o artefato de release (`bin/build-release.sh`)

- **Itens reconciliados:** Fase 13 `:692` (criar processo de geração de artefato versionado e checksum SHA-256), Fase 1 `:31` (empacotar assets no release).
- **Arquivos:** novo `bin/build-release.sh`; referência de contrato em `docs/release.md:29-40`; `deploy/install.sh:236-271` (o que o instalador exige); `.gitignore` (já ignora `/dist/`, então o artefato **não** vai para o Git — ele é publicado no release do GitHub).
- **O que implementar:** um script que recebe **uma** tag `vX.Y.Z`, recusa qualquer outra coisa, confere que a tag existe e aponta para o commit certo, monta `dist/tinypanel-vX.Y.Z.tar.gz` com o conteúdo versionado da tag (`src/`, `public/`, `config/`, `bin/`, `deploy/`, `composer.json`, `VERSION`) e escreve `dist/SHA256SUMS` ao lado. O **nome do arquivo é dictated pelo instalador**: `tinypanel-<ref>.tar.gz` (`deploy/install.sh:240`) — divergir disso quebra a instalação em produção sem erro claro.
- **Dependências:** decisão D3 (política de `VERSION`); W2 para a primeira tag.
- **Esforço:** P.

### W2 — `VERSION`, primeira tag e publicação do release

- **Itens reconciliados:** Fase 13 `:694` (publicar e validar o checksum de um release real), `:695` (criar notas de release).
- **Arquivos:** `VERSION` (hoje `0.1.0`); `docs/release-notes-template.md` (já existe); release do GitHub em `edsongalvao/painel`.
- **O que decidir/implementar:** (a) política de `VERSION` — se a tag nasce do arquivo, se o arquivo sobe sozinho, e o que acontece numa correção de emergência; (b) primeira tag `v0.1.0`; (c) notas de release escritas a partir do modelo, com mudanças incompatíveis, migrações, problemas conhecidos e instruções de atualização; (d) publicar `tinypanel-v0.1.0.tar.gz` e `SHA256SUMS` **juntos** — publicar só um dos dois não funciona.
- **Dependências:** W1, W3; credenciais de escrita no repositório.
- **Esforço:** P (mais a decisão D3).

### W3 — Verificador de release (`bin/verify-release.sh`)

- **Itens reconciliados:** Fase 13 `:663`-`:671`, `:697`; Fase 12 `:665`.
- **Arquivos:** novo `bin/verify-release.sh`; contrato em `docs/release.md:8-25`.
- **O que implementar:** um único comando que, segundo `release.md:8-11`, (1) exige PHP 8.6 da série 8.x — com o escape `PANEL_ALLOW_UNSUPPORTED_PHP=1` **só** para teste local, nunca para release; (2) roda `php -l` em todos os arquivos PHP; (3) roda `bash -n` em todos os scripts Shell; (4) valida o manifesto Composer e as extensões exigidas; (5) roda as suítes que existem (`tests/smoke.php`, `tests/phase2.php`, `tests/phase3.php`, `tests/phase4.php`, `tests/phase6.php`, `tests/deploy.php`, `tests/proxy.php`) e `bin/verify-phase1.php`; (6) se `visudo` e a configuração instalada existirem, roda `visudo -cf`. **Atenção:** `release.md:11` diz "executa os verificadores das Fases 2–11" — esses verificadores **não existem** em `main` (só `bin/verify-phase1.php`); ou o texto é corrigido, ou os verificadores são criados.
- **Dependências:** nenhuma externa — é o único bloco do plano 100% local.
- **Esforço:** M.

### W4 — Hardening: mensagens de erro, logs e caminhos internos

- **Itens reconciliados:** Fase 12 `:648` (sanitizar mensagens de erro HTTP, SSE, WebSocket e CLI), `:650` (impedir exposição de caminhos internos e de `Config.Env`), `:655` (logs de falha sem mensagens sensíveis).
- **Arquivos:** `public/index.php:22-37`; `bin/panel-cli.php:81`, `:128`, `:208`, `:276`; `src/Security/EnvStore.php:296`; `src/Deploy/DeployService.php:227` e `:246`; `src/Telemetry/MetricsStream.php`.
- **O que implementar/decidir:** um único caminho de tratamento de erro (hoje cada um escreve a exceção por conta própria). Decidir **duas coisas**: (a) o que o usuário vê — mensagem genérica ou com código de erro; (b) o que vai para o log do servidor — hoje a mensagem crua da exceção, que pode conter caminho interno (`public/index.php:27-31`). O `Config.Env` não aparece em `src/` (nenhuma ocorrência), então esse ponto do item já está satisfied; o que falta é o caminho interno nas mensagens.
- **Dependências:** decisão D2 (escopo do hardening).
- **Esforço:** M.

### W5 — Hardening: permissões do banco, WAL/SHM, chave e backups

- **Itens reconciliados:** Fase 12 `:653`.
- **Arquivos:** `src/Database/Database.php:138-158`; `src/Security/EnvCipher.php:121` e `:130`; `src/Security/EnvStore.php:321` e `:354`; `src/Deploy/DeployService.php:230` e `:272`.
- **O que implementar:** definir um alvo único de permissão por tipo de arquivo e aplicá-lo também ao arquivo `.sqlite` e aos arquivos `-wal`/`-shm`, que o SQLite cria sozinho com a umask do processo (hoje só o **diretório** recebe `0750`, em `src/Database/Database.php:141`). O backup ainda não existe como artefato do painel — entra junto de W15 (manutenção).
- **Dependências:** só tem efeito no Linux; o teste precisa de um host real.
- **Esforço:** P.

### W6 — Hardening: limite de tentativas de emissão de certificado

- **Itens reconciliados:** Fase 12 `:659`.
- **Arquivos:** `src/Proxy/ProxyService.php` (estado de renovação, `:469-470`, janela de tolerância em `:55`); `src/Proxy/ProxySite.php`; tabela `proxy_renewals`.
- **O que implementar/decidir:** hoje existe recusa de **renovação concorrente**, que não é a mesma coisa que limitar **tentativas**. Falta: contador por domínio (e por origem) de pedidos de emissão e renovação, janela de tempo, recusa auditada e aviso na tela. Decidir os limites (por exemplo: poucas tentativas por hora por domínio).
- **Dependências:** decisão do dono sobre os números; o `ACME` é do Caddy, então o limite é do painel, não do emissor.
- **Esforço:** M.

### W7 — Hardening: migrar `.env` em texto claro de deploys existentes

- **Itens reconciliados:** Fase 12 `:656`.
- **Arquivos:** `src/Security/EnvStore.php`; `src/Deploy/DeployService.php:242-247`; `bin/panel-cli.php`.
- **O que implementar:** rotina que lê o `.env` de um deploy antigo, grava cifrado no `EnvStore`, apaga o arquivo em texto claro e reinicia o container **sem derrubar o serviço** de forma perceptível. Hoje o que existe é só a remoção do `.env` na publicação de **novos** deploys.
- **Dependências:** acesso ao diretório do app no host; precisa conviver com o deploy (W12/W13) sem rodar ao mesmo tempo no mesmo diretório.
- **Esforço:** M.

### W8 — Restringir o painel ao IP do administrador

- **Itens reconciliados:** Fase 8 `:555` (allowlist de origem), Fase 11 `:610` (ação rápida "restringir ao meu IP").
- **Arquivos:** `bin/panel-wrapper.sh` (novo subcomando); `deploy/install.sh:627-633` (o `sudoers`); `src/Telemetry/ServiceStatus.php:187-203` (hoje só **lê** o UFW); `docs/release.md:63` (hoje promete a ação que não existe).
- **O que implementar:** subcomando no wrapper que aplica, lista e remove uma regra UFW de origem, com allowlist estrita de argumento (o mesmo padrão de `validate_port`/`validate_domain` do wrapper), botão na tela de Domínios e leitura do estado. **Exige decisão de segurança:** a regra não pode ser a única forma de entrar — é preciso um caminho de emergência (sessão do provedor ou uma regra com prazo).
- **Dependências:** wrapper privilegiado já instalado; o `sudoers` precisa ser atualizado e revalidado com `visudo -cf`.
- **Esforço:** M.

### W9 — Propagação de DNS com re-tentativa automática

- **Itens reconciliados:** Fase 11 `:604` (wizard com verificação de propagação em tempo real), `:616` (estado "aguardando propagação" com re-tentativa).
- **Arquivos:** `src/Proxy/ProxyService.php:169-177` (hoje é um aviso estático no plano); `src/Http/Pages.php` (tela de domínios); `src/System/Application.php` (rota de status do proxy, já existe `GET /api/proxy/renewal`).
- **O que implementar:** rechecagem periódica do DNS enquanto o estado for `pending` (o estado já existe no modelo, `src/Proxy/ProxySite.php:23`), com re-tentativa da emissão e sem recarregar a página à mão. Decidir o intervalo e o número máximo de tentativas.
- **Dependências:** nenhuma externa (só DNS do usuário).
- **Esforço:** M.

### W10 — TLS por IP e perfil de exposição persistido

- **Itens reconciliados:** Fase 11 `:611` (TLS por IP com SAN de IP), `:627` (persistir perfil e porta em `settings`).
- **Arquivos:** `src/Proxy/ProxySite.php:19-21` (modos `auto`, `internal`, `none`); `src/Proxy/ProxyService.php:43` e `:193` (hoje só o cache do IP público é gravado em `settings`); `config/Caddyfile:10` (perfil IP `:8080`).
- **O que implementar:** (a) um quarto modo de TLS que emita certificado **com SAN de IP** a partir da CA interna do proxy, como opt-in explícito; (b) gravar o perfil de exposição (IP ou domínio) e a porta em `settings`, para que a interface e o instalador saibam o que está valendo sem perguntar de novo.
- **Dependências:** proxy gerenciado e Caddy 2.11+; muda o arquivo de proxy.
- **Esforço:** M.

### W11 — Verificador da Fase 11 (`bin/verify-phase11.php`)

- **Itens reconciliados:** Fase 11 `:634`.
- **Arquivos:** novo `bin/verify-phase11.php` (no padrão de `bin/verify-phase1.php`).
- **O que implementar:** verificador que cobre o caminho de exposição de ponta a ponta: perfil por IP, publicação, estado do certificado, remoção que devolve o acesso por IP, renovação e persistência do perfil.
- **Dependências:** W9 e W10, se o verificador quiser cobrir o estado final.
- **Esforço:** P.

### W12 — Preset `static_php`

- **Itens reconciliados:** Fase 6 `:206`.
- **Arquivos:** `src/Deploy/Preset.php:16-22` (hoje há exatamente quatro presets); `src/Deploy/ComposeBuilder.php`; tela do wizard (`src/Http/Pages.php`); `tests/deploy.php`.
- **O que decidir/implementar:** o nome "static_php" é ambíguo e a decisão é do dono: (a) site estático puro servido por um container leve (sem PHP), (b) site PHP com build de assets e sem servidor de aplicação, ou (c) site PHP servido por um container próprio. A opção escolhida define imagem, comando, porta interna e o que entra no `compose.yaml`.
- **Dependências:** Docker no host para validar; o `compose.yaml` gerado não pode levar valor de variável.
- **Esforço:** M.

### W13 — Provisionamento de bancos (Fase 7, 12 itens)

- **Itens reconciliados:** Fase 7 inteira — provisionamento de PostgreSQL, MySQL e Redis, senha aleatória, volume persistente, isolamento em `panel_internal_net`, credencial cifrada em repouso, iniciar/parar/reiniciar, remoção com confirmação, inspeção de container, auditoria das ações e registro de erro sem expor segredos.
- **Arquivos:** novo `src/Docker/` (hoje vazio); `src/Security/EnvStore.php` (para a credencial cifrada); `bin/panel-wrapper.sh` (novo subcomando de ciclo de vida); `src/Deploy/ComposeBuilder.php:100-109` (rede `panel_internal_net`); `src/Security/GateService.php` (permissão nova).
- **O que decidir:** quais bancos entram primeiro, como a senha é gerada e entregue, e qual o limite de memória/CPU por serviço.
- **Dependências:** Docker + root; o usuário do painel **não** entra no grupo `docker` (decisão já tomada, `deploy/install.sh:139-141`) — todo acesso passa pelo wrapper.
- **Esforço:** G.

### W14 — Firewall e chaves SSH (Fase 8, 10 itens restantes)

- **Itens reconciliados:** Fase 8 — regras `allow`, `deny` e `delete`, detecção de porta SSH ativa, bloqueio de regra que afete a porta SSH, cadastro de chave pública, validação de formato, revogação, auditoria de firewall e auditoria de chave SSH (a allowlist de origem de W8 entra aqui).
- **Arquivos:** `bin/panel-wrapper.sh`; `deploy/install.sh:627-633`; novo `src/Firewall/` e novo `src/Ssh/` (ambos vazios hoje); `src/Security/GateService.php`; `src/System/Navigation.php:44` (o item `ssh` aparece desabilitado com o selo "EM BREVE").
- **O que decidir:** quem pode alterar o firewall (papel e permissão) e se o painel pode, em algum momento, mexer na porta SSH — a resposta recomendada é nunca, bloqueando a operação no próprio wrapper.
- **Dependências:** root no host; W8 precisa ser resolvido **antes** para não haver duas regras UFW concorrentes.
- **Esforço:** G.

### W15 — Logs e manutenção (Fase 9, 17 itens)

- **Itens reconciliados:** Fase 9 inteira — visualizadores de syslog, auth e logs do Docker, filtro textual, endpoint SSE de logs, `bin/maintenance-cli.php` com `--backup`, `--prune` e `--all`, dump SQL comprimido, dump Redis `.rdb`, retenção de 7 dias, remoção de containers parados, remoção de imagens dangling, registro em `audit_logs`, execução fora do ciclo web e agendamento por cron.
- **Arquivos:** novo `src/Logs/` (vazio hoje); `src/Telemetry/MetricsStream.php` (é o modelo do SSE já pronto, com heartbeat e limite de assinantes); novo `bin/maintenance-cli.php`; `src/System/Application.php` (rotas de SSE de logs).
- **O que decidir:** a retenção de 7 dias vale para logs do sistema, do Docker e backups; e o que exatamente "manutenção" pode apagar.
- **Dependências:** Docker e root; a parte de dump de Redis pressupõe que W13 exista.
- **Esforço:** G.

### W16 — Console WebSocket (Fase 10, 15 itens)

- **Itens reconciliados:** Fase 10 inteira — xterm.js local, WebSocket isolado atrás do Caddy, reautenticação, validade de 15 minutos, restrição ao `admin`, lista branca de comandos somente leitura, rejeição de comando não permitido **sem executar shell**, validação de origin e sessão, limites de conexão/payload/entrada/saída/duração, encerramento após logout, auditoria de início, comandos e fim de sessão, verificador e validação em VPS.
- **Arquivos:** novo `src/Console/` (vazio hoje); `public/assets/` (xterm.js ainda não está lá); `config/Caddyfile:56` (a CSP já permite `ws:`/`wss:`); `src/Security/Reauth.php:16` (validade de 900 s); `config/systemd/` (a unidade `tinypanel-console.service`, citada em `release.md:56` e `:87`, **não existe**); novo `bin/verify-phase10.php`.
- **O que decidir:** **D4** — o console fica em `/console/ws` (mesmo host, mesmo certificado, herda a sessão do painel) ou em um subdomínio próprio (ex.: `console.exemplo.com`, que exige DNS, certificado e uma unidade separada)?
- **Dependências:** D4 precisa estar decidida **antes** do primeiro release, porque a escolha muda o Caddyfile, as unidades systemd e a documentação de rollback.
- **Esforço:** G.

### W17 — UI que o checklist ainda dá como pendente (Fase 4, 6 itens)

- **Itens reconciliados:** Fase 4 — drawer de inspeção (`:117`), modal de deploy (`:118`), estado de sucesso (`:120`), tabela com ordenação, ações por linha e paginação (`:124`), formulário de dois campos por linha com campo somente leitura copiável (`:125`), chips de seleção com contador, pills de status e badge de contagem (`:126`).
- **Arquivos:** `src/Http/Pages.php` (componentes), `src/Http/View.php` (shell), `docs/ui-reference.md:214-216` (a referência que ainda marca esses três como abertos).
- **O que decidir:** o que é "modal de deploy" — o wizard de deploy hoje é uma **página** em quatro etapas (`/apps/nova`), não um modal; e se a ordenação/paginação vale para as tabelas que já existem ou espera telas com volume de dados.
- **Dependências:** tela de logs (W15) e lista de bancos (W13) são as que dão volume real para ordenação e paginação.
- **Esforço:** M.

### W18 — Validações de plataforma (host Linux)

- **Itens reconciliados:** Fase 1 `:24` (Ubuntu 22.04), `:25` (Ubuntu 24.04); Fase 13 `:681` (instalação por `curl`), `:682`, `:683` (Ubuntu), `:685` (reexecução idempotente), `:700` (instalação sem PHP-FPM) e o ensaio de rollback de `:699`.
- **Arquivos:** `deploy/install.sh`; `docs/release.md:44-70`; `bin/verify-memory.php`; `bin/verify-deploy.sh`.
- **O que fazer:** em um host Linux real (ou uma VM/imagem das três distribuições), instalar por `curl` com `PANEL_REF=v0.1.0`, confirmar `systemctl status tinypanel.service` e `curl -I http://127.0.0.1:8080/health`, **rodar o instalador uma segunda vez** para provar idempotência, confirmar que não há PHP-FPM no caminho, e ensaiar atualização e rollback. O instalador já detecta e recusa distribuições fora da lista (`deploy/install.sh:66-82`).
- **Dependências:** acesso a host Linux — é o único caminho para fechar esses itens; nada disso é simulável nesta máquina Windows.
- **Esforço:** M (trabalho) + logística de três ambientes.

### W19 — Concorrência e crescimento do banco (Fase 3 e Fase 13)

- **Itens reconciliados:** Fase 3 `:94` (teste de concorrência de leitura e escrita), `:96` (crescimento do banco durante polling/SSE); Fase 13 `:689` (ausência de crescimento contínuo do SQLite).
- **Arquivos:** `src/Database/Database.php:153-158` (WAL, `synchronous`, `busy_timeout`); `src/Telemetry/MetricStore.php:90-99` (poda de 24 h); suíte de testes (o `tests/phase3.php` atual cobre assets e interface, então o teste de banco precisa de um lugar próprio ou de acréscimo ao `tests/phase2.php`).
- **O que implementar:** abrir leitura e escrita simultâneas sobre o mesmo arquivo e provar que o WAL não trava; medir o tamanho do `.sqlite` antes e depois de uma janela com SSE ativo e provar que a poda segura o crescimento.
- **Dependências:** nenhuma externa; roda no Windows.
- **Esforço:** P.

### W20 — Corrigir os documentos que prometem o que não existe

- **Itens reconciliados:** Fase 11 `:610` e Fase 4 (`:117`-`:126`) no texto; além disso, três divergências fora do checklist — `docs/release.md:56` e `:87` mandam parar/iniciar `tinypanel-console.service`, que **não existe** (só há `tinypanel.service` e `tinypanel-proxy.service`); `docs/release.md:11` fala em "verificadores das Fases 2–11", que não existem em `main`; e `docs/release.md:63` promete "Restringir ao meu IP", que não foi implementado.
- **Arquivos:** `docs/release.md`; `docs/ui-reference.md`; `docs/prd.md`.
- **O que decidir/implementar:** para cada promessa, ou implementar (W8, W16, W3) ou corrigir o texto. Recomenda-se decidir item a item, porque um documento que promete o que não existe faz o dono (e o operador) acreditar num estado que não existe.
- **Dependências:** nenhuma.
- **Esforço:** P.

---

## 4. Caminho de release reconstruído

### 4.1 O que `bin/verify-release.sh` precisa fazer

O script **não existe** em `main` (`git ls-tree -r main` mostra apenas `bin/verify-phase1.php` entre os verificadores). O contrato está em `docs/release.md:8-25`:

1. Exigir PHP 8.6 da série 8.x, com o escape `PANEL_ALLOW_UNSUPPORTED_PHP=1` **só** para teste local (`release.md:13-17`) — nunca num release.
2. Sintaxe de todos os arquivos PHP (`php -l`).
3. Sintaxe de todos os scripts Shell (`bash -n`).
4. Validar o manifesto Composer e auditar dependências.
5. Executar os verificadores das fases — **adaptado à realidade de `main`**: `bin/verify-phase1.php` e as suítes `tests/*.php` existem; os verificadores das Fases 2–11 não.
6. Se `visudo` e a configuração instalada existirem, rodar `visudo -cf` (`release.md:11`).

### 4.2 O que `bin/build-release.sh` precisa fazer

Também **não existe** em `main`. O contrato está em `docs/release.md:29-40`:

1. Receber **uma** tag no formato `vMAJOR.MINOR.PATCH` e recusar qualquer outra (`release.md:29`).
2. Confirmar que a tag existe e aponta para o commit pretendido.
3. Gerar `dist/tinypanel-vX.Y.Z.tar.gz` a partir da tag — **o nome tem de ser `tinypanel-<ref>.tar.gz`**, porque é o que o instalador procura (`deploy/install.sh:240`).
4. Gerar `dist/SHA256SUMS` ao lado.
5. Ser conferível com `cd dist && sha256sum -c SHA256SUMS` (`release.md:37-40`).
6. O `VERSION` do repositório (`0.1.0`) deve bater com a tag — no `main` o arquivo `VERSION` existe, e o script deve recusar a divergência.

### 4.3 O que precisa existir antes da primeira tag

| Pré-requisito | Porquê | Onde está o item |
| :--- | :--- | :--- |
| `bin/build-release.sh` funcionando | Sem ele não há artefato | W1 |
| `bin/verify-release.sh` funcionando | Sem ele não há validação | W3 |
| Suíte verde (756 verificações, 0 falhas) | É o que o verificador executa | — |
| Decisão D2 (escopo do hardening) | Define o que entra no primeiro release | seção 5 |
| Decisão D3 (primeira tag e `VERSION`) | Define o nome do artefato | seção 5 |
| Decisão D4 (console: caminho ou subdomínio) | Muda Caddyfile, unidades systemd e rollback | seção 5 |
| Credencial de escrita no repositório `edsongalvao/painel` | Sem ela a tag e o release não existem | seção 4.4 |
| `visudo -cf` validado em Linux | O instalador aborta se o `sudoers` for inválido | W18 |
| Ensaio de atualização e rollback | `release.md:93` diz que nunca foi feito | W18 |
| Notas de release escritas | `release.md:42` exige | W2 |

### 4.4 Credenciais e decisões do dono

- **Escrita no repositório `edsongalvao/painel`** — o instalador baixa o `install.sh` de `raw.githubusercontent.com/edsongalvao/painel` (`deploy/install.sh:21`) e o artefato do release correspondente; sem permissão de escrita não há tag nem release.
- **Publicação do artefato no GitHub Releases** — `tinypanel-vX.Y.Z.tar.gz` e `SHA256SUMS` têm de ser publicados **juntos** (`release.md:42`).
- **Ambiente Linux** — Ubuntu 22.04, Ubuntu 24.04 e Debian 12, para o ensaio de instalação, idempotência e rollback (W18).
- **Decisões D1 a D4** (seção 5) — e, para W16, a decisão de produto sobre o console.

### 4.5 O que é aproveitável de `origin/archive/vps-panel` (`931dd31`)

**O que existe lá e serve de referência:** `bin/verify-release.sh` (69 linhas) e `bin/build-release.sh` (34 linhas) mostram a *lógica* do processo — ordem das checagens, validação do formato da tag, uso de `git archive`, geração do `SHA256SUMS`. O `build-release.sh` do archive valida a tag com `git rev-parse --verify "refs/tags/${VERSION}^{commit}"`, o que é exatamente a checagem que falta.

**Aviso importante:** `git merge-base main origin/archive/vps-panel` devolve **vazio** — as duas linhas **não têm ancestral comum**. Não é um cherry-pick: o arquivo precisa ser **reescrito** para `main`, não mesclado.

**Três incompatibilidades concretas, que precisam ser corrigidas na reescrita:**

1. **Versão de PHP.** O `verify-release.sh` do archive aceita `PHP_VERSION_ID >= 80400` (8.4). O `main` exige `^8.6` (`composer.json`). Copiar o gate como está deixa passar um release num runtime que o produto não suporta.
2. **Verificadores inexistentes.** O `verify-release.sh` do archive itera `bin/verify-phase2.php` até `bin/verify-phase11.php`. Em `main` só existe `bin/verify-phase1.php` (`git ls-tree -r main`) — o script falharia de cara, ou precisa ser apontado para as suítes `tests/*.php` e para `bin/verify-sse.php`, `bin/verify-memory.php` e `bin/verify-deploy.sh`.
3. **Nome do artefato.** O `build-release.sh` do archive gera `vpsadmin-${VERSION}.tar.gz` com prefixo interno `vpsadmin-${VERSION}/`. O instalador do `main` procura `tinypanel-${PANEL_REF}.tar.gz` + `SHA256SUMS` (`deploy/install.sh:236-271`). Com o nome do archive, a instalação de produção **não acha o artefato** e cai no ramo sem checksum (`deploy/install.sh:272-280`), que baixa o tarball de código-fonte — exatamente o que o plano e o PRD proíbem em produção.
4. **O archive não tem arquivo `VERSION`** (`git show origin/archive/vps-panel:VERSION` → não existe). No `main` o `VERSION` existe e vale `0.1.0`; a reescrita precisa cruzá-lo com o argumento da tag.

**Resumo:** aproveite a **lógica**; reescreva os **contratos** (versão de PHP, lista de verificadores, nome do artefato, conferência do `VERSION`).

---

## 5. Decisões do dono

Nenhuma destas decisões é técnica; todas mudam o que o produto é. As duas primeiras estão detalhadas na seção 2 com o mesmo peso.

| # | Decisão | Opções | O que cada opção implica | Precisa estar decidida |
| :--- | :--- | :--- | :--- | :--- |
| **D1** | **Ordem do trabalho: A ou B** | (A) seguir o relatório anterior; (B) acelerar para produção com hardening + release mínimo | A: primeiro release mais endurecido, mas só depois de bancos, firewall/SSH e logs/manutenção. B: release utilizável antes, com uma dívida de hardening conhecida (limite de ACME, migração de `.env`) e as fases de produto depois | Antes de começar a executar |
| **D2** | **Escopo do hardening: mínimo ou completo** | (mínimo) W4 + W5 — só o que impede publicar; (completo) W4 + W5 + W6 + W7 | Mínimo: release mais rápido, com `docs/todo.md:659` (limite de ACME) e `:656` (migração de `.env`) como dívida conhecida e anotada nas notas de release. Completo: nenhuma dívida de hardening na primeira publicação | Junto com D1 |
| **D3** | **Primeira tag e política de `VERSION`** | (a) `v0.1.0` já, com `VERSION` governando a tag; (b) primeira tag depois de fechar as fases de produto; (c) `VERSION` e tag independentes, com revisão manual | (a) publica um produto honesto mas incompleto; (b) adia o primeiro uso real; (c) permite correção de emergência, mas exige procedimento explícito (a tag publicada não se move) | Antes de W1/W2 |
| **D4** | **Console: `/console/ws` ou subdomínio** (`docs/prd.md:142`) | (a) `/console/ws`, no mesmo host e certificado, herdando a sessão do painel; (b) subdomínio próprio (ex.: `console.exemplo.com`) | (a) mais simples e sem DNS extra, mas o console compartilha origem, cookie e superfície com o painel; (b) isola melhor e permite certificado próprio, mas exige DNS, uma unidade systemd nova (`tinypanel-console.service`, citada em `release.md:56` e `:87` e que não existe) e uma linha a mais no rollback | Antes do primeiro release (muda Caddyfile, unidades e rollback) |
| D5 | **O que "static_php" significa** (W12) | (a) site estático puro, sem PHP; (b) site PHP com build de assets, sem servidor de aplicação; (c) site PHP com container próprio | Define a imagem, o comando e o `compose.yaml` do preset; hoje a lista de presets tem quatro entradas e nenhum deles é esse | Antes de W12 |
| D6 | **Nível de detalhe do CLI e do log** (W4) | (a) detalhe só no log do servidor; (b) detalhe também na tela, com código de erro | (a) o administrador precisa ir ao log para entender o erro; (b) o erro é visível, mas o caminho interno não pode vazar | Junto com D2 |
| D7 | **Quem pode alterar o firewall e o SSH** (W14) | (a) só `admin`; (b) `admin` e `operator`; (c) papel novo | Amplia a superfície privilegiada do painel; com (b) ou (c), a permissão precisa entrar no `GateService` e na auditoria | Antes de W14 |

---

## 6. Riscos

### 6.1 O que quebra

| Situação | O que acontece | Onde |
| :--- | :--- | :--- |
| Publicar uma tag sem `bin/build-release.sh` pronto | O instalador cai no ramo sem checksum, baixa o tarball de código-fonte e o usuário acredita que a instalação foi verificada | `deploy/install.sh:272-280` |
| O artefato sair com outro nome | A instalação de produção não acha o arquivo; o erro aparece no momento da instalação, no servidor do cliente | `deploy/install.sh:236-271` |
| `VERSION` e a tag divergirem | O instalador procura um artefato que não existe | W1, D3 |
| Mudança no `sudoers` sem revalidar | O instalador aborta no meio, com o painel parcialmente instalado | `deploy/install.sh:632-633` |
| W8 (restringir ao IP) sem caminho de emergência | O administrador tranca o próprio acesso ao painel; a recuperação é pelo console do provedor | W8 |
| W7 (migrar `.env`) com um deploy rodando | O container reinicia sem control; o painel continua no ar, mas a aplicação cai | W7 |
| Console em subdomínio depois do release | Caddyfile, unidade systemd e documentação de rollback mudam; exige novo release | D4 |
| Seguir `release.md:87` ao pé da letra | O operador para `tinypanel-console.service`, que não existe, e pode não reiniciar o que existe | `release.md:56` e `:87` |
| Escrever regra de UFW enquanto outra fase mexe no firewall | Regras conflitantes e um estado de firewall diferente do esperado | W8, W14 |
| Cuidar do crescimento do banco depois de já ter publicado | O `.sqlite` cresce sem teto em instalações de uso intenso; a poda de 24 h só limita o histórico de métricas | `src/Telemetry/MetricStore.php:90-99` |

### 6.2 O que não tem rollback

- **O procedimento de rollback nunca foi ensaiado numa VPS Linux** — está escrito em `release.md:85-91` e declarado como não testado em `release.md:93`. É a lacuna mais grave deste plano.
- **A chave de criptografia.** `release.md:89` manda nunca substituir a chave sem restaurar o estado cifrado correspondente. Perder `/etc/tinypanel/env.key` deixa **todas** as variáveis guardadas ilegíveis, sem recuperação.
- **O esquema do banco.** O aviso de `release.md:93` proíbe restaurar só o banco de uma versão anterior quando houve mudança de esquema ou de chave: o estado fica inconsistente com o código.
- **O artefato publicado.** O checksum detecta corrupção, não build ruim. Um artefato defeituoso sob uma tag publicada exige mover a tag ou aposentar a versão.
- **A regra de firewall que autoinstala o bloqueio.** O painel não tem botão de volta; a recuperação é manual, por outra sessão.
- **O registro de auditoria.** Não há como apagar uma auditoria — é o comportamento correto, mas significa que uma operação errada fica registrada para sempre.

### 6.3 O que não pode ser paralelo

- **W3 depende da suíte estável.** Se uma suíte está sendo reescrita enquanto o verificador de release a executa, o resultado do verificador não significa nada.
- **W1 depende de W2**, e **W2 depende de W1 e W3**: a tag nasce depois que o artefato e o verificador existem; depois de publicada, a tag é imutável.
- **W8 e W14 não podem correr juntos** — os dois escrevem no mesmo UFW.
- **W9 e W10** precisam ser feitos antes de W11, se o verificador da Fase 11 quiser cobrir o estado final.
- **W16 depende de D4**, e D4 depende do primeiro release: mudar a decisão depois obriga a rever Caddyfile, unidade systemd, rollback e notas.
- **W7 e W12/W13 não podem rodar ao mesmo tempo no mesmo diretório de app** — um lê e apaga o `.env`, o outro publica.
- **Tudo que muda o esquema (W7, W10, W13) deve entrar antes do primeiro release**; depois, cada mudança vira migração no caminho de rollback, que é justamente o que ainda não foi testado.

---

## 7. Como medir progresso

Cada bloco tem um **critério de pronto** verificável por um comando que **já existe** no repositório. Os comandos marcados "a criar" são os scripts que este plano precisa escrever e que ainda não existem (`bin/verify-release.sh`, `bin/build-release.sh`, `bin/verify-phase11.php`, `bin/maintenance-cli.php` e `bin/verify-phase10.php` — W1, W3, W11, W15 e W16). Nenhum teste novo é inventado aqui.

| Bloco | "Pronto" significa | Comando | Onde roda | O que prova |
| :--- | :--- | :--- | :--- | :--- |
| **Documentação reconciliada** | `todo.md` com 210 `[x]`, 19 `[?]` e 75 `[ ]`, cada um com nota | `git diff --stat docs/` | local | A lista de pendências passou a refletir o código |
| **Sintaxe** | 0 erros de sintaxe | `php -l` em `src/`, `bin/`, `tests/`, `config/`, `public/`; `bash -n` em `deploy/install.sh` e `bin/*.sh` | local | O código carrega |
| **Suíte local** | 756 verificações, 0 falhas | `php tests/smoke.php` (13), `tests/phase2.php` (70), `tests/phase3.php` (110), `tests/phase4.php` (119), `tests/phase6.php` (131), `tests/deploy.php` (118), `tests/proxy.php` (195) | local (com `PANEL_ALLOW_UNSUPPORTED_PHP=1` se o PHP local for < 8.6) | Auth, RBAC, CSRF, sessão, WAL, SSE, Compose e proxy continuam funcionando |
| **Fase 1** | 40 verificações, 0 falhas | `php bin/verify-phase1.php` | local | Estrutura, runtime e front controller |
| **Deploy com stub** | 26 verificações | `bash bin/verify-deploy.sh --com-stub` | local, com Docker | Navegador → painel → wrapper → Compose, sem segredo em lugar nenhum |
| **Deploy real** | 32 verificações | `bash bin/verify-deploy.sh --real` | host Linux, com Docker | Container real sobe e recebe a variável com o valor exato |
| **SSE e memória** | 14 verificações no stream; RSS sem crescimento contínuo | `php bin/verify-sse.php`; `php bin/verify-memory.php --minutes=20` | host Linux, com o painel no ar | Stream, heartbeat, limite de assinantes e consumo de memória |
| **Release validado** | Verificador completo verde | `bash bin/verify-release.sh` (**a criar**, W3) | local e Linux | Sintaxe, manifesto, auditoria e as suítes, num comando só |
| **Artefato íntegro** | `SHA256SUMS` confere | `bash bin/build-release.sh v0.1.0` (**a criar**, W1) → `cd dist && sha256sum -c SHA256SUMS` | local | O artefato que o instalador vai baixar é o que foi conferido |
| **Instalação real** | Painel responde na porta do perfil IP | `curl -fsSL "https://raw.githubusercontent.com/edsongalvao/painel/v0.1.0/deploy/install.sh" \| sudo -E env PANEL_REF=v0.1.0 bash` → `systemctl status tinypanel.service` → `curl -I http://127.0.0.1:8080/health` | Ubuntu 22.04, 24.04 e Debian 12 | O caminho de produção funciona nas três distribuições |
| **Idempotência** | Segunda execução sem duplicar usuário, `sudoers` nem unit | o mesmo comando de instalação, executado duas vezes | host Linux | O instalador pode ser reexecutado |
| **Privilégio validado** | `visudo -cf` sem erro | `visudo -cf /etc/sudoers.d/panel-wrapper` | host Linux | O `sudoers` do wrapper é válido |
| **Exposição por domínio** | Certificado emitido, remoção sem derrubar o acesso por IP | publicar um domínio de teste na tela, verificar o estado, remover o domínio e reconferir `curl -I http://127.0.0.1:8080/health` | host Linux, com DNS | O caminho de proxy gerenciado funciona de ponta a ponta |
| **Rollback** | Versão anterior volta e o painel responde | instalar `v0.1.0`, aplicar uma atualização, reexecutar o instalador com a tag anterior e restaurar o backup de `data/` | host Linux | O caminho de recuperação funciona — hoje **não** verificado (`release.md:93`) |
| **Console (se existir)** | Conexão real com lista branca de comandos | `php bin/verify-phase10.php` (**a criar**, W16) | host Linux | O console não executa comando fora da lista |
| **Escopo do repositório** | Nenhuma alteração fora de `docs/` | `git status --porcelain` | local | A regra desta etapa: só documentação mudou |

**Regra de acompanhamento:** um bloco só passa a "pronto" quando o comando da linha correspondente existe **e** a decisão do dono que ele depende está escrita na seção 5. Nenhum item do `todo.md` passa de `[?]` para `[x]` sem o comando correspondente — a regra que esta reconciliação aplicou vale para as próximas etapas.

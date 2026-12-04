# PRD: Painel Administrativo Single-Node de VPS Linux (Estilo Runway)

**Versão:** 1.4  
**Última atualização:** 2026-12-04  
**Público-alvo:** Engenharia, Produto e Agentes de Desenvolvimento  
**Arquitetura definida:** Single-node instalado na própria VPS Linux. O painel usa PHP 8.6 ou superior na série 8.x, executado pelo FrankenPHP em Worker mode, com Caddy integrado para servir a aplicação; SQLite em WAL mode; Tailwind CSS, DaisyUI, Alpine.js, HTMX e xterm.js; SSE para métricas/logs e WebSocket isolado para o console; e Docker (`/var/run/docker.sock`) para cargas gerenciadas. Sistemas-alvo: Ubuntu 22.04/24.04 LTS ou Debian 12. Os assets serão distribuídos compilados no release, sem Node.js no host.

**Reconciliação aplicada nesta versão:** o baseline de PHP passa a ser `^8.6`; o Worker mode é o modo oficial do runtime, com o modo clássico mantido apenas como mitigação documentada; SSE é o transporte das métricas (HTMX permanece para navegação parcial e formulários, sem polling de métricas); e a exposição passa a ter dois perfis — acesso direto pelo IP da VPS (padrão de instalação) e domínio gerenciado pelo próprio painel.

---

## 1. Problema e Visão do Produto

### O Problema

Gerenciar uma VPS Linux enxuta (1 GB a 4 GB de RAM) obriga a escolher entre:

1. **Terminal puro (SSH):** rápido para tarefas pontuais, mas exige memorizar comandos de Docker, proxy reverso, UFW e permissões, sem visibilidade consolidada.
2. **Painéis tradicionais ou pesados:** podem consumir muitos recursos em idle, exigir builds pesados de Node.js/SPA e adicionar serviços desnecessários.

### A Visão

Entregar um painel de controle single-node, ultraleve, dark-first e estilo Runway, implementado em PHP 8.6 ou superior na série 8.x e servido pelo **FrankenPHP em Worker mode**, com SQLite, Tailwind CSS, Alpine.js, HTMX e Docker. O runtime próprio do painel é FrankenPHP; o preset `php-frankenphp` para aplicações de usuários é uma capacidade separada de deploy e não define o runtime do painel.

O painel opera diretamente na VPS com baixo consumo de memória. Deve permitir autenticação com RBAC (`admin` / `operator`), telemetria com histórico, deploy via Docker Compose com presets, configuração de proxy reverso/SSL, gestão de `.env` criptografado (AES-256-GCM), bancos de dados em Docker, firewall UFW, chaves SSH, logs, rotinas agendadas via CLI e console web com reautenticação.

**Exposição:** a instalação publica o painel imediatamente no IP público da VPS, sem depender de DNS ou de certificado. O painel é acessível por `http://<ip-publico>:<porta>` desde o primeiro acesso e, quando o administrador quiser, passa a ser publicado também em um **domínio gerenciado pela própria interface**, com verificação de DNS e emissão automática de TLS — sem exigir edição manual de arquivos de configuração.

O FrankenPHP será executado em Worker mode sob `systemd`, com usuário sem privilégios de root. Sessões e estado persistente devem residir em SQLite; o código PHP deve reinicializar estado por requisição e não depender de memória global do processo.

---

## 2. Usuários e Jobs-to-be-Done (JTBD)

| Perfil | Objetivo Principal (JTBD) | Dor Atual |
| :--- | :--- | :--- |
| **Administrador / Dev Full-Stack (`admin`)** | Instalar o painel de forma idempotente, publicar apps e bancos via Docker com SSL, configurar `.env` criptografado, controlar firewall/chaves SSH, rodar backups/limpeza e acessar o console web auditado. | Sobrecarga de memória de painéis pesados e risco de bloqueio acidental da porta SSH ou exposição de segredos. |
| **Administrador — exposição (`admin`)** | Acessar o painel pelo IP assim que a instalação termina e, depois, trocar para um domínio próprio com TLS válido sem editar arquivos na VPS. | Instalação que termina sem URL utilizável e exposição manual do painel via proxy. |
| **Operador (`operator`)** | Acompanhar métricas e alertas, consultar logs, publicar/atualizar aplicações e executar rotinas de manutenção sem alterar firewall, chaves SSH, usuários, exposição ou console. | Necessidade de delegar operação diária sem conceder privilégios administrativos irrestritos. |

---

## 3. Requisitos Funcionais

### 3.1. Autenticação, Sessão, RBAC e Auditoria

* **RF-01 (Setup e Login):** Criação inicial da conta `admin` quando não há usuários cadastrados — pelo instalador, que gera a senha e a exibe uma única vez, ou pela rota `/setup`, disponível apenas enquanto não existir usuário e apenas para requisições de loopback. Autenticação por sessão persistida em SQLite (`users`, `sessions`) com `password_hash` e cookie `HttpOnly` / `SameSite=Lax` / `Secure` sob HTTPS. O cookie carrega um token opaco e o banco guarda apenas seu SHA-256; a sessão tem validade absoluta e expiração por inatividade, e pode ser revogada. A persistência de sessão deve funcionar sob o modelo de processos do FrankenPHP e não pode depender de estado mantido apenas em memória do processo.
* **RF-02 (Perfis `admin` e `operator`):** Controle de acesso baseado em papel (`GateService`), permitindo ao `admin` gerenciar usuários, firewall, chaves SSH, bancos, exportação de diagnóstico, console web e **exposição/domínio do painel**, e restringindo o `operator` às operações permitidas (`telemetry.view`, `logs.view`, `app.save`, `container.control`, `maintenance.run`).
* **RF-03 (CSRF e Audit Log):** Validação obrigatória de token CSRF (`hash_equals`) em mutações (`POST`) e registro em `audit_logs` (`user_id`, `action`, `target`, `ip_address`, `details_json`, `created_at`).

### 3.2. Telemetria, Alertas, Histórico e Exportação

* **RF-04 (Métricas do Host e Streaming SSE):** Leitura de CPU (`%`), Memória RAM (`MB` e `%`), Swap (`MB` e `%`), Disco (`GB` e `%`) e Load Average (`1m`, `5m`, `15m`) com atualização contínua via **SSE** (`text/event-stream`), com heartbeat e reconexão com backoff. HTMX fica restrito a navegação parcial e formulários; não há polling HTTP de métricas a cada 4 segundos. As respostas parciais devem ser servidas pelo mesmo runtime FrankenPHP sem recarregar a página inteira.
* **RF-05 (Status de Serviços Core):** Verificação do estado do FrankenPHP/painel, Docker Engine, proxy reverso configurado para aplicações (`caddy` ou `nginx`) e firewall (`ufw`). O status do servidor web do painel não deve ser confundido com o proxy opcional usado por aplicações hospedadas.
* **RF-06 (Alertas, Histórico 24h e Exportação):** Exibição de alertas visuais quando RAM ou disco atingem `>= 80%`, registro compacto de amostras no SQLite (`metric_samples`, máx. 1 amostra/min, retenção de 24h) e exportação de diagnóstico em JSON.

### 3.3. Aplicações, Presets Docker Compose, Proxy/SSL e `.env`

* **RF-07 (Wizard e Presets Compose):** Fluxo em etapas (`Alpine.js`) para `proxy`, `compose` e `static_php`, com presets prontos (`php-frankenphp`, `node-api`, `python-asgi`, `queue-worker`) conectados à rede interna `panel_internal_net`. O preset `php-frankenphp` executa a aplicação do usuário em seu próprio container e configuração, isolados do runtime do painel.
* **RF-08 (Proxy Reverso e SSL das Aplicações):** Geração de configuração de proxy por aplicação com suporte a domínio e SSL automático. O provisionamento deve detectar conflitos nas portas de entrada e não substituir, recarregar ou reconfigurar silenciosamente o Caddy integrado do painel nem um proxy já instalado. O painel escreve **apenas** no seu próprio arquivo Caddy gerenciado; um Caddy ou Nginx de host é detectado e preservado.
* **RF-09 (`.env` Criptografado):** Criptografia simétrica **AES-256-GCM** (`EnvCipher`) em repouso com chave fora do webroot (`0600`) e máscara/revelação sob clique na interface.

### 3.4. Bancos Docker, Firewall UFW, Chaves SSH, Logs e Console Web

* **RF-10 (Bancos em Docker):** Provisionamento em 1 clique de **PostgreSQL**, **MySQL** e **Redis** na rede interna isolada (`panel_internal_net`) com senha aleatória gerada, volume persistente e credenciais criptografadas.
* **RF-11 (Firewall UFW com Trava SSH):** Gerenciamento de regras (`allow`, `deny`, `delete`) via `bin/panel-wrapper.sh` com trava que impede bloquear ou remover a porta SSH ativa.
* **RF-12 (Chaves SSH, Logs e Console Web):** Cadastro e revogação de chaves públicas em `authorized_keys`; visualizador de logs (`syslog`, `auth` e containers Docker) com filtro textual; console web (`xterm.js`) com reautenticação de senha (validade de 15 minutos) e lista branca de comandos auditados.

### 3.5. Instalação Idempotente e Manutenção Agendada

* **RF-13 (Instalador Idempotente `install.sh`):** Script para Ubuntu 22.04/24.04 LTS e Debian 12 que instala dependências de sistema (`sqlite3`, `ufw`, `docker` e `docker-compose-plugin`), instala uma versão fixada do FrankenPHP com PHP 8.6 ou superior na série 8.x em Worker mode, valida as extensões necessárias (incluindo `PDO_SQLite`, `OpenSSL`, `cURL` e `mbstring`), cria o usuário não privilegiado (`panel-user`), configura `/etc/sudoers.d/panel-wrapper` (`visudo -cf`) e registra a unidade `systemd` (`tinypanel.service`). O instalador deve falhar com mensagem acionável se não puder obter ou validar o runtime e suas extensões; não deve recorrer silenciosamente a PHP-FPM ou a outro servidor. Ao final, exibe a URL de acesso por IP e as instruções para anexar um domínio.
* **RF-14 (Manutenção via CLI `bin/maintenance-cli.php`):** Execução manual ou via `cron` (`--backup`, `--prune`, `--all`) para dumps de bancos (`.sql.gz` / `.rdb`) com retenção de 7 dias e limpeza de containers parados (`> 24h`) e imagens órfãs (`dangling`). As rotinas CLI devem usar a mesma versão de PHP compatível com a aplicação e não depender do ciclo de vida de uma requisição web.

### 3.6. Exposição por IP e Domínio Gerenciado pelo Painel

* **RF-15 (Perfil de Exposição por IP):** A instalação publica o painel em `http://<ip-publico>:<porta>` (porta padrão `8080`; `80`/`443` somente se livres e com consentimento explícito), sem exigir DNS ou certificado na instalação. O painel:
  * detecta e exibe o IP público da VPS (consulta externa com fallback para o IP observado na requisição e para as interfaces locais), bem como a URL de acesso atual;
  * mantém um aviso permanente de que o acesso por IP trafega em texto claro;
  * oferece **restrição de origem** ("restringir ao meu IP") aplicada como regra UFW de origem, e **TLS por IP opcional** via certificado autoassinado com SAN de IP, sempre como opt-in explícito.
* **RF-16 (Domínio Gerenciado pelo Painel):** O `admin` cadastra um domínio FQDN próprio em `Domínios → Domínios personalizados`, sem editar arquivos na VPS:
  * **Normalização e validação:** lowercase, conversão IDN→punycode, validação de FQDN e rejeição de entradas duplicadas.
  * **Verificação de DNS:** resolução de `A`/`AAAA` do domínio e comparação com o IP público detectado da VPS; estado "aguardando propagação" enquanto divergente, com re-tentativa automática e limite de tempo visível na interface.
  * **Emissão de TLS:** o Caddy integrado ao FrankenPHP emite o certificado via ACME (HTTP-01/TLS-ALPN-01) a partir do site block gravado no **arquivo Caddy gerenciado pelo painel**; a interface exibe status (pendente/emitido/erro), prazo de validade erenewal (renovação) sob demanda.
  * **Persistência e auditoria:** domínio, finalidade, status e validade em `panel_domains`; perfil de exposição e porta em `settings`; toda criação, remoção, renovação e falha de emissão em `audit_logs`.
  * **Remoção:** excluir o domínio remove o site block do arquivo gerenciado e devolve o painel ao perfil por IP **sem interromper o acesso atual**; os certificados existentes são preservados e a remoção é reversível pela recadastro.
  * **Conflitos e segurança:** se as portas `80`/`443` estiverem ocupadas por outro processo, o painel não emite e informa o processo em conflito, exigindo ação explícita; o painel jamais sobrescreve Caddy/Nginx de host nem certificados preexistentes.
  * A alteração de exposição ou domínio exige CSRF válido, permissão de `admin` e **reautenticação por senha** (mesma mecânica do console web).

---

## 4. Requisitos Não-Funcionais e Padrões Técnicos

* **RNF-01 (FrankenPHP e PHP):** FrankenPHP é o runtime obrigatório do painel, usando Caddy integrado e Worker mode para servir a aplicação em PHP 8.6 ou superior na série 8.x. Todos os arquivos `.php` devem usar `declare(strict_types=1);` e PSR-4 (`Panel\`). O instalador deve fixar/registrar a versão utilizada e validar a compatibilidade com `^8.6`. Não usar PHP-FPM como runtime alternativo implícito.
* **RNF-02 (Frontend sem build):** Sem Node.js/NPM/Webpack/Vite/SPA no processo de build ou instalação do painel. Tailwind CSS, DaisyUI, Alpine.js e HTMX são servidos a partir de assets compilados no release, sem CDN obrigatória em produção. Tokens, anatomia do shell e padrões de tela seguem o contrato de layout definido em [ui-reference.md](./ui-reference.md).
* **RNF-03 (SQLite Limpo):** Tabelas sem prefixo (`users`, `sessions`, `audit_logs`, `apps`, `databases`, `firewall_rules`, `metric_samples`, `panel_domains`, `settings`) acessadas via PDO com prepared statements. O arquivo do banco e seus diretórios devem ter permissões restritas ao usuário do painel.
* **RNF-04 (Segurança de Execução):** Processo FrankenPHP/web sem privilégios de `root`; comunicação com Docker via `/var/run/docker.sock` e wrapper de comandos com privilégio mínimo; sem concatenação insegura de entrada do usuário em comandos shell. O acesso ao socket Docker deve ser tratado como privilégio elevado e documentado, não como isolamento de segurança.
* **RNF-05 (Portas, TLS e Exposição):** A instalação verifica se as portas necessárias estão disponíveis antes de ativar o Caddy integrado e informa conflitos em vez de sobrescrever. A exposição pública segue uma decisão explícita de implantação com dois perfis: **perfil IP** (padrão, sem TLS, com aviso e allowlist de origem) e **perfil domínio** (TLS válido via ACME, emitido pelo painel). O painel gerencia apenas o seu próprio arquivo Caddy, mantido fora do webroot, e nunca substitui proxy, certificados ou arquivos de configuração preexistentes do host.
* **RNF-06 (Baixo Consumo em VPS Enxuta):** O painel deve operar em instâncias de 1 GB de RAM sem sobrecarga desnecessária de processos ou crescimento descontrolado do SQLite. O consumo do runtime FrankenPHP deverá ser medido em idle, sob streaming SSE e sob console WebSocket; os resultados e ambiente de teste devem ser registrados antes do aceite de desempenho.
* **RNF-07 (Configuração do servidor):** Configuração do Caddy/FrankenPHP deve ser mantida fora do webroot, com diretório público restrito aos assets e front controller necessários. Respostas de erro não devem expor stack traces, segredos, caminhos internos ou conteúdo do `.env` em produção.
* **RNF-08 (Superfície de Exposição Mínima):** O painel não expõe endpoints administrativos sem sessão válida e CSRF; a emissão de certificado e a alteração do perfil de exposição exigem `admin` e reautenticação; tokens de provedores DNS (quando suportados) são criptografados em repouso; a instalação falha de forma segura quando não consegue garantir o perfil de exposição escolhido.

---

## 5. Fora de Escopo

* Gerenciamento multi-servidor ou cluster/orquestração multi-nó.
* Servidor de e-mail completo (SMTP/IMAP/Webmail) ou DNS autoritativo.
* Cobrança/faturamento de hospedagem ou revenda.
* Substituição ou adoção automática de proxy/Caddy já configurado na VPS.
* Painel multi-tenant/SaaS com cobrança, CDN, object storage e snapshots — esses recursos pertencem ao produto Discloud e não ao painel single-node.

---

## 6. Critérios de Aceitação (Definition of Done)

1. **Sintaxe e runtime:** Todos os arquivos `.php` passam em `php -l` com a versão PHP do FrankenPHP; os scripts `.sh` passam em `bash -n`; e a configuração de `sudoers` passa em `visudo -cf`. A inicialização de `tinypanel.service` comprova que o painel é atendido pelo FrankenPHP em Worker mode, não por PHP-FPM.
2. **Compatibilidade do runtime:** Em Ubuntu 22.04/24.04 LTS e Debian 12, o instalador fixa e valida o FrankenPHP com PHP `^8.6` e as extensões requeridas, inicia o painel e apresenta erro acionável quando runtime ou extensão estiver ausente ou incompatível.
3. **Controle de acesso e segurança:** Rotas protegidas exigem sessão válida; mutações exigem CSRF válido; `operator` recebe `403` em ações restritas a `admin`; bloqueio ou remoção da porta SSH ativa é rejeitado; e sessão, CSRF e autenticação continuam corretos entre requisições servidas pelo FrankenPHP.
4. **Deploy, bancos e manutenção:** Aplicação com `.env` criptografado e banco Docker são configurados pela interface, e `bin/maintenance-cli.php --all` executa dump e prune registrando o evento em `audit_logs`. O preset `php-frankenphp` de usuário deve ser isolado do processo e dos arquivos do painel.
5. **Portas e proxy:** Se as portas de entrada estiverem ocupadas, o instalador não sobrescreve a configuração existente nem interrompe o proxy ativo; informa o conflito e não declara a instalação pronta para exposição pública.
6. **Idempotência:** Reexecutar `install.sh` em Ubuntu 22.04/24.04 LTS ou Debian 12 conclui sem duplicar usuários, grupos, regras `sudoers` ou unidades `systemd`, e sem substituir configurações de proxy preexistentes.
7. **Recursos:** Teste documentado em VPS de 1 GB mede consumo de memória em idle, durante streaming SSE e com console WebSocket ativo, confirmando que a memória do processo não cresce continuamente durante o período de teste definido pela equipe.
8. **Exposição por IP:** Após a instalação, `http://<ip-publico>:<porta>` responde o painel sem DNS ou certificado, com aviso de tráfego em texto claro e opção de restringir a origem por IP.
9. **Domínio gerenciado:** Com um domínio apontando para o IP da VPS, o painel detecta a propagação, emite o certificado TLS, publica o painel em `https://<dominio>` e permite remover o domínio sem interromper o acesso por IP. A emissão é registrada em `audit_logs` e nenhum Caddy/Nginx de host é alterado.

---

## 7. Decisões Resolvidas

| # | Tema | Decisão |
| :--- | :--- | :--- |
| 1 | Versão do PHP | `^8.6` na série 8.x como baseline único do projeto (FrankenPHP v1.14.1 reporta PHP 8.6). |
| 2 | Modo de execução | Worker mode é o modo oficial do runtime; o modo clássico permanece apenas como mitigação documentada em caso de instabilidade comprovada. |
| 3 | Transporte de métricas | SSE para métricas e logs; HTMX apenas para navegação parcial e formulários. |
| 4 | Exposição e TLS | Perfil duplo: acesso por IP (padrão de instalação) e domínio gerenciado pelo painel com TLS via ACME. |
| 5 | Distribuição do runtime | Binário FrankenPHP fixado por release, com `SHA256SUMS` validado pelo instalador. |
| 6 | Entrega dos assets | Tailwind, DaisyUI, Alpine.js e HTMX compilados e empacotados no release; CDN apenas como fallback opcional. |

## 8. Decisões Pendentes

1. **DNS-01 com token de provedor:** suportar Challenges DNS-01 (ex.: Cloudflare) para domínios sem `A` record ou para certificados curinga; token criptografado em repouso com `EnvCipher`.
2. **Console em subdomínio:** definir se o console WebSocket usa `/console/ws` no host do painel ou um subdomínio dedicado (ex.: `console.<dominio>`), considerando a política de cookies e a allowlist de origem.
3. **Política de atualização do FrankenPHP:** canal e cadência de atualização entre releases (fixar sempre a versão do release e atualizar em major sugerida).
4. **Porta padrão do perfil IP:** confirmar `8080` como padrão ou adotar `80` quando livre, considerando a conveniência de acesso e o ruído em logs de proxy.

## 9. Recomendação Técnica

Para o MVP, executar FrankenPHP em **Worker mode** como unidade `systemd`, com usuário dedicado, configuração Caddy gerenciada pelo painel fora do código público e diretório de dados protegido. O painel publica um arquivo Caddy próprio, com o site block do painel e os site blocks das aplicações, e convive com qualquer Caddy/Nginx de host sem alterá-lo. O modo clássico permanece documentado como plano de contingência para degradação do Worker mode, sem ser o caminho padrão. Tratar o proxy de aplicações e o servidor HTTP do painel como responsabilidades distintas, com verificação explícita de conflito de portas, e tratar o perfil de exposição como decisão explícita: acesso por IP após a instalação, migração para domínio com TLS por ação explícita do `admin`.

## 10. Matriz de Rastreabilidade

Cada eixo de decisão percorre requisito → fase do plano → fase do checklist → evidência de aceite.

| Eixo | Requisitos | Fase do plano | Fase do checklist | Evidência de aceite |
| :--- | :--- | :--- | :--- | :--- |
| **PHP `^8.6` (série 8.x)** | RNF-01, RF-13, DoD 2 | Fase 1 | Fases 1 e 13 | `php -l` com o PHP do binário; instalador fixa e valida `^8.6` antes de ativar o serviço |
| **FrankenPHP Worker mode** | RNF-01, RF-13, DoD 1 | Fase 1 | Fases 1, 2 e 13 | `systemctl start tinypanel.service` sem PHP-FPM; sessão e CSRF corretos entre requisições do mesmo worker |
| **Sessão, RBAC e auditoria persistentes** | RF-01, RF-02, RF-03, RNF-03 | Fase 2 | Fases 2, 3 e 12 | 403 sem sessão, 403 para `operator` em ação de `admin`, evento completo em `audit_logs` |
| **Acesso por IP da VPS** | RF-15, RNF-05, RNF-08, DoD 8 | Fases 1 e 8 | Fases 1, 8, 11 e 13 | `curl -I http://<ip-publico>:8080/health` responde após a instalação, sem DNS e sem certificado |
| **Domínio gerenciado pelo painel** | RF-16, RNF-05, RNF-08, DoD 9 | Fase 8 | Fases 11 e 13 | Emissão real de certificado e `https://<dominio>` respondendo; remoção do domínio sem derrubar o acesso por IP |
| **Telemetria por SSE** | RF-04, RF-06, RNF-06 | Fase 4 | Fases 5 e 13 | Reconexão com backoff, heartbeat, retenção de 24h e sem crescimento do SQLite |
| **Console WebSocket isolado** | RF-12, RNF-04 | Fase 7 | Fases 10 e 13 | Handshake real via Caddy, reautenticação de 15 minutos e auditoria de comandos |
| **Secrets cifrados em repouso** | RF-09, RF-10, RNF-07 | Fases 5 e 6 | Fases 6, 7 e 12 | `EnvCipher` AES-256-GCM, chave `0600` fora do webroot e ausência de segredo em logs, HTML e argumentos de processo |

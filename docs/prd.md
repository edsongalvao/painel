# PRD: Painel Administrativo Single-Node de VPS Linux (Estilo Runway)

**Versão:** 1.3  
**Última atualização:** 2026-12-03  
**Público-alvo:** Engenharia, Produto e Agentes de Desenvolvimento  
**Arquitetura definida:** Single-node instalado na própria VPS Linux. O painel usa PHP 8.4 ou superior (série 8.x) executado pelo FrankenPHP em Worker mode, com Caddy integrado para servir a aplicação; SQLite em WAL mode; Tailwind CSS, DaisyUI, Alpine.js, HTMX e xterm.js; SSE para métricas/logs e WebSocket isolado para o console; e Docker (`/var/run/docker.sock`) para cargas gerenciadas. Sistemas-alvo: Ubuntu 22.04/24.04 LTS ou Debian 12. Os assets serão distribuídos em assets compilados no release, sem Node.js no host.

---

## 1. Problema e Visão do Produto

### O Problema

Gerenciar uma VPS Linux enxuta (1 GB a 4 GB de RAM) obriga a escolher entre:

1. **Terminal puro (SSH):** rápido para tarefas pontuais, mas exige memorizar comandos de Docker, proxy reverso, UFW e permissões, sem visibilidade consolidada.
2. **Painéis tradicionais ou pesados:** podem consumir muitos recursos em idle, exigir builds pesados de Node.js/SPA e adicionar serviços desnecessários.

### A Visão

Entregar um painel de controle single-node, ultraleve, dark-first e estilo Runway, implementado em PHP 8.4 ou superior (série 8.x) e servido pelo **FrankenPHP em Worker mode**, com SQLite, Tailwind CSS, Alpine.js, HTMX e Docker. O runtime próprio do painel é FrankenPHP; o preset `php-frankenphp` para aplicações de usuários é uma capacidade separada de deploy e não define o runtime do painel.

O painel opera diretamente na VPS com baixo consumo de memória. Deve permitir autenticação com RBAC (`admin` / `operator`), telemetria com histórico, deploy via Docker Compose com presets, configuração de proxy reverso/SSL, gestão de `.env` criptografado (AES-256-GCM), bancos de dados em Docker, firewall UFW, chaves SSH, logs, rotinas agendadas via CLI e console web com reautenticação.

O FrankenPHP será executado em Worker mode sob `systemd`, com usuário sem privilégios de root. Sessões e estado persistente devem residir em SQLite; o código PHP deve reinicializar estado por requisição e não depender de memória global do processo.

---

## 2. Usuários e Jobs-to-be-Done (JTBD)

| Perfil | Objetivo Principal (JTBD) | Dor Atual |
| :--- | :--- | :--- |
| **Administrador / Dev Full-Stack (`admin`)** | Instalar o painel de forma idempotente, publicar apps e bancos via Docker com SSL, configurar `.env` criptografado, controlar firewall/chaves SSH, rodar backups/limpeza e acessar o console web auditado. | Sobrecarga de memória de painéis pesados e risco de bloqueio acidental da porta SSH ou exposição de segredos. |
| **Operador (`operator`)** | Acompanhar métricas e alertas, consultar logs, publicar/atualizar aplicações e executar rotinas de manutenção sem alterar firewall, chaves SSH, usuários ou console. | Necessidade de delegar operação diária sem conceder privilégios administrativos irrestritos. |

---

## 3. Requisitos Funcionais

### 3.1. Autenticação, Sessão, RBAC e Auditoria

* **RF-01 (Setup e Login):** Criação inicial da conta `admin` quando não há usuários cadastrados; autenticação por sessão persistida em SQLite (`users`, `sessions`) com `password_hash` e cookie `HttpOnly` / `SameSite=Lax`. A persistência de sessão deve funcionar sob o modelo de processos do FrankenPHP e não pode depender de estado mantido apenas em memória do processo.
* **RF-02 (Perfis `admin` e `operator`):** Controle de acesso baseado em papel (`GateService`), permitindo ao `admin` gerenciar usuários, firewall, chaves SSH, bancos, exportação de diagnóstico e console web, e restringindo o `operator` às operações permitidas (`telemetry.view`, `logs.view`, `app.save`, `container.control`, `maintenance.run`).
* **RF-03 (CSRF e Audit Log):** Validação obrigatória de token CSRF (`hash_equals`) em mutações (`POST`) e registro em `audit_logs` (`user_id`, `action`, `target`, `ip_address`, `details_json`, `created_at`).

### 3.2. Telemetria, Alertas, Histórico e Exportação

* **RF-04 (Métricas do Host e Polling HTMX):** Leitura de CPU (`%`), Memória RAM (`MB` e `%`), Swap (`MB` e `%`), Disco (`GB` e `%`) e Load Average (`1m`, `5m`, `15m`) com atualização automática via HTMX (`hx-get` a cada 4s). As respostas parciais devem ser servidas pelo mesmo runtime FrankenPHP sem recarregar a página inteira.
* **RF-05 (Status de Serviços Core):** Verificação do estado do FrankenPHP/painel, Docker Engine, proxy reverso configurado para aplicações (`caddy` ou `nginx`) e firewall (`ufw`). O status do servidor web do painel não deve ser confundido com o proxy opcional usado por aplicações hospedadas.
* **RF-06 (Alertas, Histórico 24h e Exportação):** Exibição de alertas visuais quando RAM ou disco atingem `>= 80%`, registro compacto de amostras no SQLite (`metric_samples`, máx. 1 amostra/min, retenção de 24h) e exportação de diagnóstico em JSON.

### 3.3. Aplicações, Presets Docker Compose, Proxy/SSL e `.env`

* **RF-07 (Wizard e Presets Compose):** Fluxo em etapas (`Alpine.js`) para `proxy`, `compose` e `static_php`, com presets prontos (`php-frankenphp`, `node-api`, `python-asgi`, `queue-worker`) conectados à rede interna `panel_internal_net`. O preset `php-frankenphp` executa a aplicação do usuário em seu próprio container e configuração, isolados do runtime do painel.
* **RF-08 (Proxy Reverso e SSL):** Geração de configuração de proxy por aplicação com suporte a domínio e SSL automático. O provisionamento deve detectar conflitos nas portas de entrada e não substituir, recarregar ou reconfigurar silenciosamente o Caddy integrado do painel nem um proxy já instalado.
* **RF-09 (`.env` Criptografado):** Criptografia simétrica **AES-256-GCM** (`EnvCipher`) em repouso com chave fora do webroot (`0600`) e máscara/revelação sob clique na interface.

### 3.4. Bancos Docker, Firewall UFW, Chaves SSH, Logs e Console Web

* **RF-10 (Bancos em Docker):** Provisionamento em 1 clique de **PostgreSQL**, **MySQL** e **Redis** na rede interna isolada (`panel_internal_net`) com senha aleatória gerada, volume persistente e credenciais criptografadas.
* **RF-11 (Firewall UFW com Trava SSH):** Gerenciamento de regras (`allow`, `deny`, `delete`) via `bin/panel-wrapper.sh` com trava que impede bloquear ou remover a porta SSH ativa.
* **RF-12 (Chaves SSH, Logs e Console Web):** Cadastro e revogação de chaves públicas em `authorized_keys`; visualizador de logs (`syslog`, `auth` e containers Docker) com filtro textual; console web (`xterm.js`) com reautenticação de senha (validade de 15 minutos) e lista branca de comandos auditados.

### 3.5. Instalação Idempotente e Manutenção Agendada

* **RF-13 (Instalador Idempotente `install.sh`):** Script para Ubuntu 22.04/24.04 LTS e Debian 12 que instala dependências de sistema (`sqlite3`, `ufw`, `docker` e `docker-compose-plugin`), instala uma versão fixada do FrankenPHP com PHP 8.4 ou superior (série 8.x) em Worker mode, valida as extensões necessárias (incluindo `PDO_SQLite`, `OpenSSL`, `cURL` e `mbstring`), cria o usuário não privilegiado (`panel-user`), configura `/etc/sudoers.d/panel-wrapper` (`visudo -cf`) e registra a unidade `systemd` (`vps-panel.service`). O instalador deve falhar com mensagem acionável se não puder obter ou validar o runtime e suas extensões; não deve recorrer silenciosamente a PHP-FPM ou a outro servidor.
* **RF-14 (Manutenção via CLI `bin/maintenance-cli.php`):** Execução manual ou via `cron` (`--backup`, `--prune`, `--all`) para dumps de bancos (`.sql.gz` / `.rdb`) com retenção de 7 dias e limpeza de containers parados (`> 24h`) e imagens órfãs (`dangling`). As rotinas CLI devem usar a mesma versão de PHP compatível com a aplicação e não depender do ciclo de vida de uma requisição web.

---

## 4. Requisitos Não-Funcionais e Padrões Técnicos

* **RNF-01 (FrankenPHP e PHP):** FrankenPHP é o runtime obrigatório do painel, usando Caddy integrado e Worker mode para servir a aplicação em PHP 8.4 ou superior (série 8.x). Todos os arquivos `.php` devem usar `declare(strict_types=1);` e PSR-4 (`Panel\`). O instalador deve fixar/registrar a versão utilizada e validar PHP 8.4 ou superior (série 8.x). Não usar PHP-FPM como runtime alternativo implícito.
* **RNF-02 (Frontend sem build):** Sem Node.js/NPM/Webpack/Vite/SPA no processo de build ou instalação do painel. Tailwind CSS, Alpine.js e HTMX devem ser servidos de forma compatível com a estratégia de assets escolhida para o produto, sem exigir compilação de frontend no host.
* **RNF-03 (SQLite Limpo):** Tabelas sem prefixo (`users`, `sessions`, `audit_logs`, `apps`, `databases`, `firewall_rules`, `metric_samples`) acessadas via PDO com prepared statements. O arquivo do banco e seus diretórios devem ter permissões restritas ao usuário do painel.
* **RNF-04 (Segurança de Execução):** Processo FrankenPHP/web sem privilégios de `root`; comunicação com Docker via `/var/run/docker.sock` e wrapper de comandos com privilégio mínimo; sem concatenação insegura de entrada do usuário em comandos shell. O acesso ao socket Docker deve ser tratado como privilégio elevado e documentado, não como isolamento de segurança.
* **RNF-05 (Portas e TLS):** A instalação deve verificar se as portas necessárias estão disponíveis antes de ativar o Caddy integrado. O painel não pode sobrescrever proxy, certificados ou arquivos de configuração preexistentes. A configuração de exposição pública e terminação TLS deve seguir uma decisão explícita de implantação.
* **RNF-06 (Baixo Consumo em VPS Enxuta):** O painel deve operar em instâncias de 1 GB de RAM sem sobrecarga desnecessária de processos ou crescimento descontrolado do SQLite. O consumo do runtime FrankenPHP deverá ser medido em idle e sob polling HTMX; os resultados e ambiente de teste devem ser registrados antes do aceite de desempenho.
* **RNF-07 (Configuração do servidor):** Configuração do Caddy/FrankenPHP deve ser mantida fora do webroot, com diretório público restrito aos assets e front controller necessários. Respostas de erro não devem expor stack traces, segredos, caminhos internos ou conteúdo do `.env` em produção.

---

## 5. Fora de Escopo

* Gerenciamento multi-servidor ou cluster/orquestração multi-nó.
* Servidor de e-mail completo (SMTP/IMAP/Webmail) ou DNS autoritativo.
* Cobrança/faturamento de hospedagem ou revenda.
* Substituição ou adoção automática de proxy/Caddy já configurado na VPS.

---

## 6. Critérios de Aceitação (Definition of Done)

1. **Sintaxe e runtime:** Todos os arquivos `.php` passam em `php -l` com a versão PHP do FrankenPHP; os scripts `.sh` passam em `bash -n`; e a configuração de `sudoers` passa em `visudo -cf`. A inicialização de `vps-panel.service` comprova que o painel é atendido pelo FrankenPHP, não por PHP-FPM.
2. **Compatibilidade do runtime:** Em Ubuntu 22.04/24.04 LTS e Debian 12, o instalador fixa e valida o FrankenPHP e as extensões requeridas, inicia o painel e apresenta erro acionável quando runtime ou extensão estiver ausente ou incompatível.
3. **Controle de acesso e segurança:** Rotas protegidas exigem sessão válida; mutações exigem CSRF válido; `operator` recebe `403` em ações restritas a `admin`; bloqueio ou remoção da porta SSH ativa é rejeitado; e sessão, CSRF e autenticação continuam corretos entre requisições servidas pelo FrankenPHP.
4. **Deploy, bancos e manutenção:** Aplicação com `.env` criptografado e banco Docker são configurados pela interface, e `bin/maintenance-cli.php --all` executa dump e prune registrando o evento em `audit_logs`. O preset `php-frankenphp` de usuário deve ser isolado do processo e dos arquivos do painel.
5. **Portas e proxy:** Se as portas de entrada estiverem ocupadas, o instalador não sobrescreve a configuração existente nem interrompe o proxy ativo; informa o conflito e não declara a instalação pronta para exposição pública.
6. **Idempotência:** Reexecutar `install.sh` em Ubuntu 22.04/24.04 LTS ou Debian 12 conclui sem duplicar usuários, grupos, regras `sudoers` ou unidades `systemd`, e sem substituir configurações de proxy preexistentes.
7. **Recursos:** Teste documentado em VPS de 1 GB mede consumo de memória em idle e durante polling HTMX a cada 4 segundos, confirmando que a memória do processo não cresce continuamente durante o período de teste definido pela equipe.

---

## 7. Decisões Pendentes

1. **Exposição e TLS do painel:** Decidido que o Caddy integrado do FrankenPHP publica o painel em `0.0.0.0:8080` (HTTP) e que o instalador libera `8080/tcp` no UFW. TLS e portas 80/443 permanecem opcionais e podem ser fornecidos por um proxy reverso confiável; o instalador não substitui proxies existentes.
2. **Distribuição do runtime:** Definir o mecanismo oficial de instalação e atualização do binário/imagem FrankenPHP e a política de atualização de versão. A implementação deve manter versões fixadas e validação de integridade, sem baixar uma versão flutuante em cada inicialização.
3. **Entrega dos assets de frontend:** Definir se Tailwind CSS, Alpine.js e HTMX serão empacotados com o projeto ou servidos por CDN. A escolha deve atender à operação de VPS sem build e considerar disponibilidade sem acesso externo.

---

## 8. Recomendação Técnica

Executar FrankenPHP em Worker mode como unidade `systemd`, com usuário dedicado, configuração Caddy separada do código público e diretório de dados protegido. O front controller não pode usar `exit()`/`die()`, pois em Worker mode isso encerra o processo do worker; o controle é devolvido ao loop com `return` e uma exceção interna de encerramento de requisição. Sessões, CSRF e auditoria são persistidos no SQLite para sobreviver à reutilização do worker. Tratar o proxy de aplicações e o servidor HTTP do painel como responsabilidades distintas, com verificação explícita de conflito de portas.

# TODO — Painel Administrativo da VPS

**Versão:** 1.0
**Data:** 2026-12-03
**Arquitetura:** FrankenPHP PHP 8.4 ou superior (série 8.x) em Worker mode, SQLite WAL, SSE, WebSocket, binário único

---

## Fase 1 — Estrutura e runtime

- [x] Criar estrutura de diretórios do projeto
- [x] Configurar PHP 8.4 ou superior (série 8.x) com `declare(strict_types=1);`
- [x] Configurar PSR-4 no namespace `Panel`
- [x] Criar front controller compatível com Worker mode
- [x] Isolar estado por requisição no worker
- [x] Criar configuração Caddy/FrankenPHP fora do webroot
- [x] Criar unidade `systemd/vps-panel.service`
- [x] Criar usuário `panel-user`
- [x] Criar diretórios protegidos para banco, chave e configuração
- [x] Criar `deploy/install.sh`
- [x] Tornar `deploy/install.sh` idempotente
- [ ] Validar Ubuntu 22.04
- [ ] Validar Ubuntu 24.04
- [ ] Validar Debian 12
- [ ] Validar PHP 8.4 ou superior (série 8.x) e extensões obrigatórias
- [ ] Validar Docker e Docker Compose Plugin
- [x] Fixar versão do FrankenPHP no release
- [x] Validar checksum do runtime
- [ ] Empacotar assets no binário/release
- [x] Documentar rollback do release
- [ ] Conferir a inicialização sem PHP-FPM

## Fase 2 — Sessão, RBAC e auditoria

- [x] Criar migração para `users`
- [x] Criar migração para `sessions`
- [x] Criar migração para `audit_logs`
- [x] Criar setup da conta inicial `admin`
- [x] Implementar `password_hash`
- [x] Implementar login e logout
- [x] Configurar cookie `HttpOnly`
- [x] Configurar cookie `SameSite=Lax`
- [x] Configurar cookie `Secure` quando HTTPS estiver ativo
- [x] Implementar sessão persistida em SQLite
- [x] Implementar expiração e revogação de sessão
- [x] Implementar roles `admin` e `operator`
- [x] Implementar `GateService`
- [x] Implementar permissão `telemetry.view`
- [x] Implementar permissão `logs.view`
- [x] Implementar permissão `app.save`
- [x] Implementar permissão `container.control`
- [x] Implementar permissão `maintenance.run`
- [x] Implementar validação CSRF com `hash_equals`
- [x] Aplicar CSRF em todos os `POST`
- [x] Registrar `audit_logs` em mutações
- [ ] Testar sessão em múltiplas requisições do worker
- [ ] Testar reinício do worker
- [x] Testar 403 do `operator`
- [x] Testar 403 sem sessão

## Fase 3 — Banco SQLite

- [x] Ativar SQLite WAL mode
- [x] Configurar diretório protegido
- [x] Configurar permissões 0600 no banco
- [x] Configurar prepared statements
- [x] Criar tabela `apps`
- [x] Criar tabela `databases`
- [x] Criar tabela `firewall_rules`
- [x] Criar tabela `metric_samples`
- [x] Configurar retenção de amostras de 24 horas
- [x] Configurar limite de uma amostra por minuto
- [ ] Testar concorrência de leitura e escrita
- [x] Definir timeout e transações curtas
- [ ] Verificar crescimento do banco durante polling/SSE

## Fase 4 — Interface

- [x] Criar shell inspirado em Runway
- [x] Implementar layout responsivo
- [x] Implementar alternância claro/escuro
- [x] Compilar Tailwind CSS no release
- [x] Integrar DaisyUI no release
- [x] Integrar Alpine.js
- [x] Integrar HTMX
- [x] Criar navegação desktop
- [x] Criar navegação mobile
- [x] Criar cards de status
- [x] Criar drawer de inspeção
- [x] Criar modal de deploy
- [x] Criar estados de loading
- [x] Criar estados de sucesso
- [x] Criar estados de erro
- [x] Criar estados vazios
- [x] Garantir funcionamento sem Node.js no host
- [x] Garantir assets sem CDN obrigatória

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
- [x] Exibir alerta em RAM >= 80%
- [x] Exibir alerta em disco >= 80%
- [x] Verificar status do FrankenPHP/painel
- [x] Verificar status do Docker Engine
- [x] Verificar status do proxy configurado
- [x] Verificar status do UFW
- [x] Exportar diagnóstico JSON
- [ ] Testar vazamento de memória em 1 GB
- [ ] Testar desconexão/reconexão SSE

## Fase 6 — Deploy e proxy

- [x] Implementar wizard `proxy`
- [x] Implementar wizard `compose`
- [x] Implementar wizard `static_php`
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

## Fase 7 — Docker e bancos

- [x] Implementar provisionamento PostgreSQL
- [x] Implementar provisionamento MySQL
- [x] Implementar provisionamento Redis
- [x] Gerar senhas aleatórias
- [x] Criar volume persistente
- [x] Isolar bancos em `panel_internal_net`
- [x] Criptografar credenciais em repouso
- [x] Implementar iniciar/parar/reiniciar
- [x] Implementar remoção com confirmação
- [x] Implementar inspeção de container
- [x] Auditar ações de containers
- [x] Registrar erro sem expor segredos

## Fase 8 — Firewall e SSH

- [x] Implementar wrapper `bin/panel-wrapper.sh`
- [x] Criar regras `allow`
- [x] Criar regras `deny`
- [x] Criar regras `delete`
- [x] Detectar porta SSH ativa
- [x] Bloquear allowlist ou deny de porta SSH ativa
- [x] Validar argumentos do wrapper
- [x] Aplicar allowlist de comandos privilegiados
- [x] Configurar `/etc/sudoers.d/panel-wrapper`
- [ ] Executar `visudo -cf`
- [x] Implementar cadastro de chave pública
- [x] Validar formato de chave pública
- [x] Implementar revogação de chave
- [x] Auditar alteração de firewall
- [x] Auditar alteração de chave SSH

## Fase 9 — Logs e manutenção

- [x] Implementar visualizador de syslog
- [x] Implementar visualizador de auth
- [x] Implementar visualizador de logs Docker
- [x] Implementar filtro textual
- [x] Implementar endpoint SSE de logs
- [x] Criar `bin/maintenance-cli.php`
- [x] Implementar `--backup`
- [x] Implementar `--prune`
- [x] Implementar `--all`
- [x] Gerar dump SQL comprimido
- [x] Gerar dump Redis `.rdb`
- [x] Aplicar retenção de 7 dias
- [x] Remover containers parados há mais de 24 horas
- [x] Remover imagens Docker dangling
- [x] Registrar manutenção em `audit_logs`
- [ ] Testar execução fora do ciclo web
- [x] Adicionar execução agendada por cron

## Fase 10 — Console WebSocket

- [x] Integrar xterm.js com assets locais
- [x] Implementar WebSocket isolado atrás do Caddy
- [x] Implementar reautenticação por senha
- [x] Aplicar validade de 15 minutos
- [x] Restringir console ao `admin`
- [x] Criar lista branca de comandos somente leitura
- [x] Rejeitar comando não permitido sem executar shell
- [x] Validar origin e sessão/autenticação
- [x] Limitar conexões, payload, entrada, saída e duração de comandos
- [x] Encerrar conexão após logout ou expiração da sessão
- [x] Auditar início e tentativas de autenticação
- [x] Auditar comandos permitidos e rejeitados
- [x] Auditar fim da sessão
- [x] Criar verificador `bin/verify-phase10.php`
- [ ] Validar integração real Caddy/WebSocket/systemd em VPS Linux

## Fase 11 — Segurança e hardening

- [x] Revisar todas as rotas mutáveis e confirmar CSRF em cada POST
- [x] Garantir sessão e RBAC nas rotas protegidas
- [x] Confirmar execução como `panel-user`, sem root
- [x] Confirmar acesso controlado ao Docker.sock via grupo `docker`
- [x] Documentar risco elevado do Docker.sock no README
- [x] Remover concatenação shell de consultas de disponibilidade
- [x] Sanitizar mensagens de erro HTTP, SSE, WebSocket e CLI
- [x] Impedir stack trace e mensagens internas em produção
- [x] Impedir exposição de caminhos internos e dados de `Config.Env`
- [x] Impedir exposição de segredos em arquivos de novos deploys, respostas e argumentos de processo Docker
- [x] Configurar cabeçalhos HTTP de segurança e política CSP compatível com Alpine
- [x] Validar e aplicar permissões privadas no banco, WAL/SHM, chave AES, deploy e backups
- [x] Limitar corpo HTTP a 64 KiB e desativar uploads PHP
- [x] Configurar logs de falha sem mensagens de exceção sensíveis
- [ ] Migrar `.env` em texto claro de deploys existentes para o formato cifrado sem interromper os containers
- [ ] Validar Caddyfile e permissões em VPS Linux

## Fase 12 — Validação e release

- [x] Executar `php -l` em todos os arquivos PHP locais
- [x] Executar `bash -n` em todos os scripts Shell locais
- [ ] Executar `visudo -cf` na configuração
- [x] Executar testes locais de autenticação
- [x] Executar testes locais de RBAC
- [x] Executar testes locais de CSRF
- [ ] Executar testes de sessão no worker
- [x] Executar testes locais de SQLite WAL
- [ ] Executar testes de SSE
- [x] Testar handshake, reautenticação, timeout e auditoria do WebSocket em memória
- [ ] Validar conexão WebSocket real via serviço e Caddy
- [x] Testar geração local de Compose e proteção de segredos
- [ ] Executar deploy real com Docker
- [x] Testar geração local de proxy e detecção de portas
- [ ] Validar Caddyfile e proxy em integração Linux
- [x] Testar regras e persistência de firewall com wrapper simulado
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
- [x] Criar processo de geração de artefato versionado e checksum SHA-256
- [x] Validar checksum do artefato no instalador para tags estáveis
- [ ] Publicar e validar o checksum de um release real
- [ ] Criar notas de release
- [x] Criar template de notas de release
- [x] Documentar instruções de atualização
- [x] Documentar procedimento de rollback
- [ ] Ensaiar atualização e rollback em VPS Linux
- [ ] Confirmar instalação sem PHP-FPM

O verificador local `bin/verify-release.sh` passou em Windows com PHP 8.5 usando `PANEL_RELEASE_ALLOW_NON_84_PHP=1`; isso não substitui a validação de release em PHP 8.4 (versão mínima)/Linux. A geração do artefato foi exercitada em um repositório Git temporário, sem publicar release. Permanecem pendentes os testes de plataforma e integração listados acima.

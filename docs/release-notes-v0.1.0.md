# TinyPanel v0.1.0

## Destaques

- Painel administrativo single-node para VPS Linux enxuta (1–4 GB de RAM), com FrankenPHP em Worker mode sobre PHP 8.6, Caddy integrado no mesmo processo e SQLite em WAL mode.
- Dois perfis de exposição: acesso por IP (padrão, `http://<ip-publico>:8080`) e domínio gerenciado pelo próprio painel, em `Domínios → Domínios personalizados`, com verificação de DNS e emissão de TLS via ACME (HTTP-01/TLS-ALPN-01).
- Instalador idempotente (`deploy/install.sh`) com runtime fixado por versão e checksum (`deploy/runtime.lock`), validado antes de a unidade `systemd` ser ativada.
- Proxy gerenciado que escreve **apenas** no próprio arquivo Caddy: um Caddy ou Nginx já instalado no host nunca é lido, reescrito ou reiniciado (coberto por `tests/proxy.php`).
- Telemetria em tempo real por SSE para métricas e logs (coberto por `tests/phase4.php`).
- Variáveis de ambiente de aplicação gravadas cifradas em repouso; a publicação de um deploy nunca deixa `.env` em disco (`src/Deploy/DeployService.php:242-247`).
- CLI de administração (`bin/panel-cli.php`) e wrapper privilegiado com allowlist de subcomandos (`bin/panel-wrapper.sh`).
- Caminho de release auditável: `bin/build-release.sh` gera `tinypanel-v0.1.0.tar.gz` e o `SHA256SUMS`; `bin/verify-release.sh` confere o código-fonte e o artefato antes da publicação.

## Atualizações e migrações

- Primeira versão publicada: não existe caminho de atualização a partir de uma versão anterior. A instalação é do zero, seguindo [docs/release.md](./release.md).
- Instalações feitas a partir de `main` durante o desenvolvimento podem conter deploys com `.env` em texto claro. A v0.1.0 **não** migra esses arquivos — a remoção do `.env` vale para a publicação de deploys novos, não para arquivos já existentes em disco. Ver "Problemas conhecidos".
- Em qualquer reinstalação ou atualização, faça backup de `$PANEL_DIR/data/` e de `/etc/tinypanel/` antes de executar o instalador, e confirme que o backup pode ser lido ([docs/release.md](./release.md)).

## Segurança

- O processo do painel roda como `panel-user`, sem `root`.
- A chave do ambiente fica em `/etc/tinypanel/env.key`, com permissão `0600` e fora do webroot (`src/Security/EnvCipher.php:121`, `:130`).
- Comandos privilegiados passam por `/usr/local/bin/panel-wrapper`, com allowlist de subcomandos; o instalador valida o `sudoers` com `visudo -cf` e aborta se o arquivo for inválido (`deploy/install.sh:632-633`).
- Cabeçalhos de segurança e CSP no Caddy (`config/Caddyfile:49-57`); corpo HTTP limitado a 64 KiB e uploads PHP desativados (`config/Caddyfile:34-36` e `:45-47`).
- Sessão com validade absoluta de 12 horas e expiração após 2 horas sem atividade (`src/Security/SessionManager.php:21` e `:24`); ações sensíveis — exposição, domínios, usuários, SSH, firewall e console — exigem reautenticação por senha válida por 15 minutos (`src/Security/Reauth.php:16` e `:19-25`).
- Respostas HTTP não expõem stack trace, caminhos internos nem conteúdo do `.env`.
- Para tags estáveis, o instalador baixa o `SHA256SUMS` e confere o SHA-256 do artefato antes de extrair (`deploy/install.sh:250-271`).
- **Aviso:** o acesso ao socket do Docker (`/var/run/docker.sock`) equivale a privilégio de root na máquina. Um comprometimento do processo do painel deve ser tratado como comprometimento total do host.

## Problemas conhecidos

### Dívida de hardening conhecida nesta versão

Estes dois itens são dívida aberta, assumida conscientemente no primeiro release. Ambos estão registrados como pendentes em `docs/todo.md`.

1. **Não há limite de tentativas na emissão de certificado (ACME).** Existe recusa de renovação concorrente (`src/Proxy/ProxyService.php:469-470`) e uma janela de tolerância de 900 s (`src/Proxy/ProxyService.php:55`), mas não há limite de tentativas nem proteção de abuso do caminho ACME. A permissão `exposure.manage` é exclusiva do papel `admin` (`src/Security/GateService.php:41`), e um administrador pode disparar requisições de emissão repetidas sem que o painel limite o número de tentativas.
   *Mitigação:* mantenha o número de contas `admin` sob controle e acompanhe as renovações e as falhas em `Domínios`. A correção entra em uma versão posterior.
2. **Não há migração do `.env` de deploys existentes para o formato cifrado.** O que existe é a remoção do `.env` na publicação de um deploy novo (`src/Deploy/DeployService.php:242-247`); não há rotina que leia, cifre e apague um `.env` em texto claro já presente em um deploy antigo, sem interromper os containers.
   *Mitigação:* revise e apague manualmente os `.env` em texto claro dos deploys criados antes desta versão, depois de mover os valores para a tela de variáveis cifradas do painel.

### Outros itens em aberto nesta versão

- **O console WebSocket não existe nesta versão.** O item de navegação "Console" está desabilitado (`src/System/Navigation.php:41`) e a permissão `console.access` está reservada, sem recurso correspondente (`src/Security/GateService.php:26`). A arquitetura já está decidida — o console usará `/console/ws`, no mesmo host e no mesmo certificado do painel, sem subdomínio próprio — mas a implementação está prevista para uma fase posterior.
- **A ação "Restringir ao meu IP" não existe nesta versão.** O UFW é apenas lido para exibir o estado; não há ação para criar regra de origem. Para restringir a origem agora, use a firewall do provedor ou um proxy no host.
- **O aviso de DNS é estático.** O painel resolve `A`/`AAAA` e compara com o IP público no momento do plano e o reavalia quando o plano é recalculado; não há rechecagem automática em segundo plano nem polling do estado após a publicação.
- **A atualização e o rollback ainda não foram ensaiados em uma VPS Linux.** O caminho está documentado em [docs/release.md](./release.md), mas o ensaio real continua pendente. A validação local não cobre Ubuntu/Debian, Caddy/FrankenPHP reais, instalação real, idempotência, emissão de certificado e consumo de memória.
- **`composer audit` não se aplica.** O repositório não versiona `composer.lock`, portanto a auditoria de dependências é reportada como não aplicável por `bin/verify-release.sh`.

## Instalação e atualização

Use uma tag estável `vX.Y.Z` e siga [docs/release.md](./release.md). Para esta versão:

```bash
PANEL_REF=v0.1.0
curl -fsSL "https://raw.githubusercontent.com/edsongalvao/painel/${PANEL_REF}/deploy/install.sh" |
  sudo -E env PANEL_REF="$PANEL_REF" bash
```

O instalador é idempotente: reexecutá-lo não duplica usuário, diretórios, unidade `systemd` nem regra de `sudoers`. A senha do usuário `admin` é gerada na instalação e exibida uma única vez.

## Integridade

Publique `tinypanel-v0.1.0.tar.gz` e `SHA256SUMS` **juntos** — publicar só um dos dois não funciona. Verifique o artefato antes de usá-lo:

```bash
sha256sum -c SHA256SUMS
```

Para conferir o artefato e o código-fonte de uma vez, a partir do checkout:

```bash
bash bin/verify-release.sh
```

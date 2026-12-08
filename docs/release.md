# Validação, atualização e release

## Validação local

Com PHP 8.6 ou superior na série 8.x e Composer instalados:

```bash
bash bin/verify-release.sh
```

O verificador cobre a sintaxe PHP e Shell, valida o manifesto Composer, audita dependências, executa as suítes de teste existentes em `tests/` e o verificador da Fase 1, e confere o artefato de release quando ele está presente (checksum, conteúdo, ausência de segredos e aceitação pelo instalador). Se encontrar `visudo` e a configuração instalada, também executa `visudo -cf`.

Para testar explicitamente uma versão fora do suporte (não válida para release):

```bash
PANEL_ALLOW_UNSUPPORTED_PHP=1 bash bin/verify-release.sh
```

O mesmo escape vale para o verificador da Fase 1, que também aceita `PANEL_RELEASE_ALLOW_UNSUPPORTED_PHP`:

```bash
PANEL_ALLOW_UNSUPPORTED_PHP=1 php bin/verify-phase1.php
```

Essa opção não substitui a validação em PHP 8.6 (versão mínima) e no PHP distribuído pelo FrankenPHP fixado para o release. Ubuntu 22.04/24.04, Debian 12, Caddy/FrankenPHP, `visudo`, instalação real, idempotência, emissão de certificado e testes de memória precisam ser verificados em hosts Linux compatíveis; a validação local não os simula.

## Preparar artefato

O formato de tag de release é `vMAJOR.MINOR.PATCH`. O arquivo `VERSION` governa a tag: ele vale `0.1.0`, e a tag correspondente é `v0.1.0`. Depois de criar e enviar a tag validada:

```bash
bash bin/build-release.sh
```

O comando gera `dist/tinypanel-v0.1.0.tar.gz` a partir da tag e `dist/SHA256SUMS`. A tag pode ser informada explicitamente (`bash bin/build-release.sh v0.1.0`), mas precisa coincidir com o `VERSION`; o script recusa a divergência. Verifique o artefato com:

```bash
cd dist
sha256sum -c SHA256SUMS
```

O verificador confere o artefato e o resultado local inteiro em um comando:

```bash
bash bin/verify-release.sh
```

Publique o arquivo e `SHA256SUMS` juntos no release correspondente do GitHub. Não publique um artefato sem concluir a validação em Linux e os itens pendentes de `docs/todo.md`. As notas devem registrar mudanças incompatíveis, migrações, problemas conhecidos e instruções de atualização; use [release-notes-template.md](./release-notes-template.md).

## Instalação e atualização

Instalações de desenvolvimento podem continuar usando `PANEL_REF=main`. Para produção, use somente uma tag publicada:

```bash
PANEL_REF=vX.Y.Z
curl -fsSL "https://raw.githubusercontent.com/edsongalvao/painel/${PANEL_REF}/deploy/install.sh" |
  sudo -E env PANEL_REF="$PANEL_REF" bash
```

Para uma tag `vX.Y.Z`, o instalador baixa o artefato `tinypanel-vX.Y.Z.tar.gz` e `SHA256SUMS` do release e valida o SHA-256 antes de extrair. Referências que não são tags estáveis continuam usando o arquivo de origem do GitHub e não têm essa garantia de checksum.

Antes de atualizar, faça backup de `$PANEL_DIR/data/` e de `/etc/tinypanel/` em local restrito e confirme que o backup pode ser lido. O primeiro diretório contém o estado persistente (incluindo as tabelas `panel_domains` e `settings`); o segundo contém a configuração local e a chave de criptografia. Execute a atualização com a versão desejada e confirme o estado de `tinypanel.service`, `tinypanel-proxy.service`, `/health` e os verificadores de fase.

O backup guarda o banco, o store cifrado e a chave de criptografia: ele é um segredo. O comando abaixo cria o diretório e o arquivo com permissão restrita ao root:

```bash
sudo install -d -m 0700 -o root -g root /var/backups/tinypanel
sudo tar -C / -czf "/var/backups/tinypanel/$(date +%Y%m%d-%H%M%S).tgz" \
  opt/tinypanel/data etc/tinypanel
sudo chmod 0600 /var/backups/tinypanel/*.tgz
```

## Primeiro acesso por IP

O instalador publica o painel em `http://<ip-publico>:<porta>` (porta padrão `8080`) e imprime a URL de acesso ao final. Esse é o caminho padrão e não exige DNS, certificado ou configuração manual de proxy.

- O acesso por IP trafega em texto claro: a interface exibe o aviso de forma permanente.
- **Indisponível nesta versão:** a ação "Restringir ao meu IP" (regra UFW de origem) ainda não existe no painel — o UFW é apenas lido para exibir o estado. Para restringir a origem agora, use a própria firewall do provedor ou um proxy no host. O item segue aberto em [todo.md](./todo.md).
- O instalador não sobrescreve proxy, certificado ou configuração preexistentes: se a porta `80`/`443` estiver ocupada, ele informa o conflito e prossegue apenas com a porta do perfil IP.

Confira o estado do serviço antes de abrir o navegador:

```bash
systemctl status tinypanel.service
curl -I http://127.0.0.1:8080/health
```

## Publicar por domínio

O domínio é gerenciado pelo próprio painel, em `Domínios → Domínios personalizados`, e exige conta `admin` com reautenticação por senha.

1. Aponte um registro `A` do domínio para o IP público da VPS (propagação pode levar minutos).
2. Cadastre o domínio na interface. O painel resolve `A`/`AAAA`, compara com o IP público e avisa no plano quando o domínio ainda não resolve ou não aponta para esta VPS. O aviso é estático: a propagação é reavaliada quando o plano é recalculado, não há rechecagem automática em segundo plano.
3. Com o DNS propagado, o painel grava o site block no arquivo Caddy que ele gerencia e solicita o certificado via ACME (HTTP-01/TLS-ALPN-01). O Caddy do host, se existir, não é alterado.
4. Acompanhe o status do certificado (pendente, emitido ou erro), a validade e a renovação sob demanda em `Domínios`.
5. Remover o domínio devolve o painel ao perfil por IP sem derrubar o acesso; a remoção fica registrada em `audit_logs`.

Se as portas `80`/`443` estiverem ocupadas por outro processo, o painel não emite o certificado e informa o conflito em vez de interromper o serviço existente. A emissão de certificado depende de porta `80` livre ou de um proxy de host que encaminhe o desafio ACME.

## Rollback

1. Pare `tinypanel.service` e `tinypanel-proxy.service`.
2. Reinstale a tag anterior usando `PANEL_REF` e o instalador acima.
3. Se a atualização tiver alterado o esquema SQLite ou os dados, restaure o backup de `data/` feito antes da atualização. Restaure também `/etc/tinypanel/` se a configuração ou a chave tiver sido alterada; nunca substitua a chave sem restaurar o estado cifrado correspondente.
4. Inicie os serviços e valide `/health`, o login e os logs do systemd. O console WebSocket não faz parte desta versão.
5. Se a versão anterior não conhece a tabela `panel_domains`, o estado de domínios fica preservado no backup e é restaurado com ele; nenhum domínio é reemitido automaticamente.

Não restaure somente o banco de uma versão anterior quando mudanças de esquema ou chaves tenham sido introduzidas depois do backup. O rollback não foi testado em uma VPS Linux nesta etapa e deve ser ensaiado antes de atualizações de produção.

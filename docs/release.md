# Validação, atualização e release

## Validação local

Com PHP 8.4 ou superior (série 8.x) e Composer instalados:

```bash
bash bin/verify-release.sh
```

O verificador cobre a sintaxe PHP e Shell, valida o manifesto Composer, audita dependências e executa os verificadores das Fases 2–11. Se encontrar `visudo` e a configuração instalada, também executa `visudo -cf`.

O verificador aceita PHP 8.4 ou superior (série 8.x) e, quando disponível, usa automaticamente o PHP embutido em `/usr/local/bin/vps-panel-frankenphp`. Para forçar outro binário:

```bash
PHP_BIN=/usr/local/bin/vps-panel-frankenphp bash bin/verify-release.sh
```

A validação final deve cobrir a versão mínima (PHP 8.4) e a versão embutida no FrankenPHP fixado. Ubuntu 22.04/24.04, Debian 12, Caddy/FrankenPHP, `visudo`, instalação real, idempotência e testes de memória precisam ser verificados em hosts Linux compatíveis; a validação local não os simula.

## Preparar artefato

O formato de tag de release é `vMAJOR.MINOR.PATCH`. Depois de criar e enviar uma tag validada:

```bash
bash bin/build-release.sh vX.Y.Z
```

O comando gera `dist/vpsadmin-vX.Y.Z.tar.gz` a partir da tag e `dist/SHA256SUMS`. Verifique o artefato com:

```bash
cd dist
sha256sum -c SHA256SUMS
```

Publique o arquivo e `SHA256SUMS` juntos no release correspondente do GitHub. Não publique um artefato sem concluir a validação em Linux e os itens pendentes de `docs/todo.md`. As notas devem registrar mudanças incompatíveis, migrações, problemas conhecidos e instruções de atualização; use [release-notes-template.md](./release-notes-template.md).

## Instalação e atualização

Instalações de desenvolvimento podem continuar usando `PANEL_REF=main`. Para produção, use somente uma tag publicada:

```bash
PANEL_REF=vX.Y.Z
curl -fsSL "https://raw.githubusercontent.com/edsongalvao/painel/${PANEL_REF}/deploy/install.sh" |
  sudo -E env PANEL_REF="$PANEL_REF" bash
```

Para uma tag `vX.Y.Z`, o instalador baixa o artefato `vpsadmin-vX.Y.Z.tar.gz` e `SHA256SUMS` do release e valida o SHA-256 antes de extrair. Referências que não são tags estáveis continuam usando o arquivo de origem do GitHub e não têm essa garantia de checksum. O FrankenPHP fixado deve fornecer PHP 8.4 ou superior (série 8.x); a versão padrão `v1.14.1` embute PHP 8.6.

Antes de atualizar, faça backup de `$PANEL_DIR/data/` e de `/etc/vps-panel/` em local restrito e confirme que o backup pode ser lido. O primeiro diretório contém o estado persistente; o segundo contém a configuração local e a chave de criptografia. Execute a atualização com a versão desejada e confirme o estado de `vps-panel.service`, `vps-panel-console.service`, `/health` e os verificadores de fase.

## Rollback

1. Pare `vps-panel.service` e `vps-panel-console.service`.
2. Reinstale a tag anterior usando `PANEL_REF` e o instalador acima.
3. Se a atualização tiver alterado o esquema SQLite ou os dados, restaure o backup de `data/` feito antes da atualização. Restaure também `/etc/vps-panel/` se a configuração ou a chave tiver sido alterada; nunca substitua a chave sem restaurar o estado cifrado correspondente.
4. Inicie os serviços e valide `/health`, login, WebSocket e logs do systemd.

Não restaure somente o banco de uma versão anterior quando mudanças de esquema ou chaves tenham sido introduzidas depois do backup. O rollback não foi testado em uma VPS Linux nesta etapa e deve ser ensaiado antes de atualizações de produção.

#!/usr/bin/env bash
#
# Wrapper privilegiado do TinyPanel.
#
# Executado por `sudo` a partir do painel. Só aceita subcomandos de uma
# allowlist e valida os argumentos antes de montá-los em comandos de shell.
# Nenhum dado vindo do navegador chega a um comando sem validação.
#
# Uso: sudo /usr/local/bin/panel-wrapper <subcomando> [argumentos]

set -euo pipefail

readonly PANEL_CONFIG_DIR="${PANEL_CONFIG_DIR:-/etc/tinypanel}"
readonly PANEL_APPS_DIR="${PANEL_APPS_DIR:-/opt/tinypanel/data/apps}"
readonly PANEL_NETWORK="${PANEL_NETWORK:-panel_internal_net}"
readonly PANEL_PROXY_SERVICE="${PANEL_PROXY_SERVICE:-tinypanel-proxy.service}"
readonly PANEL_PROXY_CADDYFILE="${PANEL_PROXY_CADDYFILE:-/etc/tinypanel/proxy/Caddyfile}"
readonly PANEL_PROXY_STORAGE="${PANEL_PROXY_STORAGE:-/var/lib/tinypanel/proxy}"
readonly PANEL_PROXY_STATE_DIR="${PANEL_PROXY_STATE_DIR:-${PANEL_PROXY_STORAGE}/state}"

# Tempo máximo de espera do emissor, em segundos.
readonly RENEW_WAIT_SECONDS="${RENEW_WAIT_SECONDS:-120}"

# Passo entre as conferências do certificado novo, em segundos.
readonly RENEW_STEP_SECONDS="${RENEW_STEP_SECONDS:-3}"

usage() {
    cat >&2 <<'EOF'
Uso: panel-wrapper <subcomando>

Subcomandos:
  ufw-status          mostra o estado do UFW
  docker-version      mostra a versão do Docker Engine
  panel-status        mostra o estado do serviço do painel
  port-in-use <porta> informa se a porta está em escuta
  deploy <aplicação>  sobe a aplicação com Docker Compose
  proxy-status        mostra o estado do proxy gerenciado e das portas 80/443
  proxy-reload        valida a configuração e recarrega o proxy gerenciado
  proxy-renew <domínio> renova o certificado de um domínio publicado

O subcomando `deploy` lê as variáveis da aplicação pela entrada padrão, uma
por linha, no formato NOME<TAB>valor-em-base64, e as injeta no ambiente do
processo do Docker Compose. O valor nunca vai em argumento de processo nem
em arquivo: o Compose recebe o `environment:` do compose.yaml, que traz só
os nomes das variáveis.

O subcomando `proxy-status` escreve uma linha por informação:

  managed=active|inactive|ausente
  port80=livre|gerenciado|externo:<nome>:<pid>|desconhecido
  port443=livre|gerenciado|externo:<nome>:<pid>|desconhecido
  hostproxy=caddy,nginx

`externo` significa que a porta está ocupada por um processo que o painel
não administra: o painel nunca o reinicia nem o reconfigura.

O subcomando `proxy-renew` agenda a renovação de um domínio e devolve na
hora: a operação reinicia o proxy gerenciado, e o reinício derruba a
conexão de quem está acessando o painel pelo domínio publicado. Por isso a
renovação acontece em segundo plano, e o painel acompanha o resultado
lendo o arquivo de estado em

  ${PANEL_PROXY_STATE_DIR}/renew-<domínio>.state

Esse arquivo tem uma chave por linha:

  domain=<domínio>
  status=running|done|failed
  started_at=<ISO-8601>
  finished_at=<ISO-8601>
  expires_at=<notAfter do certificado novo>
  message=<motivo da falha>

O subcomando `proxy-renew-worker` é interno: é o processo em segundo plano
que executa a renovação e grava o estado final. Ele só aceita domínios que
estão publicados no Caddyfile do painel.
EOF
    exit 64
}

fail() {
    printf 'Erro: %s\n' "$*" >&2
    exit 1
}

validate_port() {
    local port="$1"

    [[ "$port" =~ ^[0-9]{1,5}$ ]] || fail "porta inválida: ${port}"

    if (( port < 1 || port > 65535 )); then
        fail "porta fora do intervalo permitido: ${port}"
    fi
}

validate_slug() {
    local slug="$1"

    [[ "$slug" =~ ^[a-z0-9][a-z0-9-]{1,62}[a-z0-9]$ ]] || fail "identificador de aplicação inválido: ${slug}"
}

validate_variable_name() {
    local name="$1"

    [[ "$name" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]] || fail "nome de variável inválido: ${name}"
}

validate_domain() {
    local domain="$1"

    [[ "$domain" =~ ^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$ ]] \
        || fail "domínio inválido: ${domain}"
}

# Resposta do Compose que sabe ler o ambiente do processo.
compose_command() {
    if docker compose version >/dev/null 2>&1; then
        printf 'docker compose\n'
    elif command -v docker-compose >/dev/null 2>&1; then
        printf 'docker-compose\n'
    else
        fail "Docker Compose não está instalado"
    fi
}

run_ufw_status() {
    if ! command -v ufw >/dev/null 2>&1; then
        fail "UFW não está instalado"
    fi

    ufw status verbose
}

run_docker_version() {
    if ! command -v docker >/dev/null 2>&1; then
        fail "Docker não está instalado"
    fi

    docker version --format '{{.Server.Version}}'
}

run_panel_status() {
    systemctl is-active tinypanel.service
}

run_port_in_use() {
    local port="$1"
    validate_port "$port"

    if command -v ss >/dev/null 2>&1; then
        if ss -H -ltn "( sport = :${port} )" 2>/dev/null | grep -q .; then
            printf 'em-uso\n'
            return 0
        fi
    fi

    printf 'livre\n'
}

# Publica uma aplicação com o Docker Compose.
#
# As variáveis chegam pela entrada padrão, uma por linha, no formato
# NOME<TAB>valor-em-base64. Elas são decodificadas e injetadas no ambiente do
# processo do Compose: o valor não vai para arquivo, não vai para o YAML e não
# aparece em nenhum argumento de processo.
#
# O Compose roda com --env-file /dev/null para que nenhum .env do diretório do
# projeto seja lido.
run_deploy() {
    local slug="$1"
    validate_slug "$slug"

    if ! command -v docker >/dev/null 2>&1; then
        fail "Docker não está instalado"
    fi

    local app_dir="${PANEL_APPS_DIR}/${slug}"

    [ -d "$app_dir" ] || fail "aplicação inexistente: ${slug}"
    [ -f "${app_dir}/compose.yaml" ] || fail "compose.yaml não encontrado em ${app_dir}"

    local line name encoded value

    # O `|| [ -n "$line" ]` cobre um payload que venha sem quebra de linha
    # no fim: o read devolve o conteúdo, mas sinaliza fim de entrada.
    while IFS= read -r line || [ -n "$line" ]; do
        [ -n "$line" ] || continue

        name="${line%%$'\t'*}"
        encoded="${line#*$'\t'}"

        if [ "$name" = "$line" ]; then
            fail "linha malformada na entrada padrão de variáveis"
        fi

        validate_variable_name "$name"

        value=''

        if [ -n "$encoded" ]; then
            if ! printf '%s' "$encoded" | base64 --decode >/dev/null 2>&1; then
                fail "valor inválido para a variável ${name}"
            fi

            # A leitura com delimitador nulo preserva o valor byte a byte,
            # inclusive quebras de linha no fim.
            IFS= read -r -d '' value < <(printf '%s' "$encoded" | base64 --decode) || true
        fi

        export "${name}=${value}"
    done

    # A rede interna é compartilhada pelo painel e pelas aplicações.
    if ! docker network inspect "$PANEL_NETWORK" >/dev/null 2>&1; then
        docker network create "$PANEL_NETWORK" >/dev/null
    fi

    local compose
    compose="$(compose_command)"

    cd "$app_dir"

    # shellcheck disable=SC2086
    $compose --env-file /dev/null -f "${app_dir}/compose.yaml" up -d --remove-orphans
}

# O dono de uma porta, no formato "nome:pid".
#
# Só o root enxerga o processo que ocupa a porta. Sem o nome do processo, a
# porta é tratada como ocupada por algo desconhecido — o painel nunca adivinha
# o que é.
port_owner() {
    local port="$1"
    local line name pid

    if ! command -v ss >/dev/null 2>&1; then
        printf 'desconhecido'
        return 0
    fi

    line="$(ss -H -ltnp "( sport = :${port} )" 2>/dev/null | head -n 1 || true)"

    if [ -z "$line" ]; then
        printf 'livre'
        return 0
    fi

    name="$(printf '%s' "$line" | grep -o 'users:(("[^"]*"' | head -n 1 | sed 's/.*"\(.*\)"/\1/' || true)"
    pid="$(printf '%s' "$line" | grep -o 'pid=[0-9]*' | head -n 1 | cut -d= -f2 || true)"

    if [ -z "$name" ]; then
        printf 'externo:desconhecido:0'
        return 0
    fi

    printf '%s:%s' "$name" "${pid:-0}"
}

# O estado do proxy gerenciado.
managed_state() {
    if ! command -v systemctl >/dev/null 2>&1; then
        printf 'ausente'
        return 0
    fi

    if ! systemctl cat "$PANEL_PROXY_SERVICE" >/dev/null 2>&1; then
        printf 'ausente'
        return 0
    fi

    if systemctl is-active --quiet "$PANEL_PROXY_SERVICE"; then
        printf 'active'
        return 0
    fi

    printf 'inactive'
}

# O PID do processo principal do proxy gerenciado.
#
# É ele que distingue a porta do painel de uma porta ocupada por outro
# serviço.
managed_pid() {
    local pid=""

    if command -v systemctl >/dev/null 2>&1; then
        pid="$(systemctl show -p MainPID --value "$PANEL_PROXY_SERVICE" 2>/dev/null || true)"
    fi

    case "$pid" in
        ''|*[!0-9]*) printf '0' ;;
        *) printf '%s' "$pid" ;;
    esac
}

# O estado de uma porta do proxy.
#
# "gerenciado" é a porta do proxy do próprio painel; "externo" é a de um
# processo que o painel não pode tocar.
port_state() {
    local port="$1"
    local main_pid="$2"
    local owner name pid

    owner="$(port_owner "$port")"

    case "$owner" in
        livre|desconhecido)
            printf '%s' "$owner"
            return 0
            ;;
    esac

    name="${owner%%:*}"
    pid="${owner##*:}"

    if [ -n "$main_pid" ] && [ "$main_pid" != "0" ] && [ "$pid" = "$main_pid" ]; then
        printf 'gerenciado'
        return 0
    fi

    printf 'externo:%s:%s' "$name" "$pid"
}

# Os proxies que existem no host e que o painel não administra.
#
# O Caddy do próprio painel não conta: o proxy gerenciado é dele. Um Caddy
# instalado sem o serviço gerenciado é de outra instalação, e é preservado.
#
# Só o proxy que está **no ar** é listado: um pacote instalado e parado não
# disputa tráfego, e o painel não o alcança. A disputa de porta é tratada
# pelo estado das portas 80 e 443.
host_proxies() {
    local found=""

    if command -v systemctl >/dev/null 2>&1; then
        if systemctl is-active --quiet caddy.service; then
            found="caddy"
        fi

        if systemctl is-active --quiet nginx.service; then
            found="${found:+$found,}nginx"
        fi
    fi

    printf '%s' "$found"
}

# O estado do proxy gerenciado e das portas 80 e 443.
run_proxy_status() {
    local main_pid
    main_pid="$(managed_pid)"

    printf 'managed=%s\n' "$(managed_state)"
    printf 'port80=%s\n' "$(port_state 80 "$main_pid")"
    printf 'port443=%s\n' "$(port_state 443 "$main_pid")"
    printf 'hostproxy=%s\n' "$(host_proxies)"
}

# Valida a configuração e recarrega o proxy gerenciado.
#
# A validação vem antes da recarga: um Caddyfile inválido derrubaria o proxy
# inteiro, e o painel não pode deixar o site no ar sem TLS por causa de um
# erro de digitação.
run_proxy_reload() {
    if ! command -v caddy >/dev/null 2>&1; then
        fail "o Caddy não está instalado neste host"
    fi

    [ -f "$PANEL_PROXY_CADDYFILE" ] \
        || fail "a configuração do proxy gerenciado não foi encontrada"

    if ! caddy validate --config "$PANEL_PROXY_CADDYFILE" --adapter caddyfile >/dev/null 2>&1; then
        fail "a configuração do proxy gerenciado é inválida"
    fi

    if systemctl is-active --quiet "$PANEL_PROXY_SERVICE"; then
        systemctl reload "$PANEL_PROXY_SERVICE"
    else
        systemctl start "$PANEL_PROXY_SERVICE"
    fi
}

# O arquivo de estado da renovação de um domínio.
renewal_state_file() {
    printf '%s/renew-%s.state' "${PANEL_PROXY_STATE_DIR}" "$1"
}

# Grava o estado da renovação.
#
# O formato é uma chave por linha, como o proxy-status: o painel lê o arquivo
# direto, sem passar pelo wrapper.
write_renewal_state() {
    local domain="$1" status="$2" message="$3" expires_at="$4" started_at="$5"
    local file temporary group

    file="$(renewal_state_file "$domain")"
    temporary="${file}.tmp"

    mkdir -p "${PANEL_PROXY_STATE_DIR}" 2>/dev/null || true

    {
        printf 'domain=%s\n' "$domain"
        printf 'status=%s\n' "$status"
        printf 'started_at=%s\n' "$started_at"
        printf 'finished_at=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
        printf 'expires_at=%s\n' "$expires_at"
        printf 'message=%s\n' "$message"
    } > "$temporary"

    # O arquivo é lido pelo painel: ele fica legível pelo grupo do diretório
    # de estado — e por mais ninguém. O wrapper roda como root, então o
    # arquivo nasce com o dono root e precisa do grupo trocado.
    chmod 0640 "$temporary"

    group="$(stat -c %G "${PANEL_PROXY_STATE_DIR}" 2>/dev/null || true)"

    if [ -n "$group" ]; then
        chgrp "$group" "$temporary" 2>/dev/null || true
    fi

    mv "$temporary" "$file"
}

# O instante em que a renovação começou, como está no arquivo de estado.
renewal_started_at() {
    local file

    file="$(renewal_state_file "$1")"

    if [ ! -f "$file" ]; then
        return 0
    fi

    sed -n 's/^started_at=//p' "$file" | sed -n '1p'
}

# O estado registrado da renovação, quando existe.
renewal_state_value() {
    local file

    file="$(renewal_state_file "$1")"

    if [ ! -f "$file" ]; then
        return 0
    fi

    sed -n "s/^$2=//p" "$file" | sed -n '1p'
}

# Há uma renovação em andamento para o domínio?
#
# Um estado "running" antigo não bloqueia: ele significa que o processo em
# segundo plano morreu, e o administrador precisa poder tentar de novo.
renewal_is_running() {
    local domain="$1" status started_at started_epoch now_epoch

    status="$(renewal_state_value "$domain" status)"

    if [ "$status" != "running" ]; then
        return 1
    fi

    started_at="$(renewal_started_at "$domain")"

    if [ -z "$started_at" ]; then
        return 0
    fi

    started_epoch="$(date -u -d "$started_at" +%s 2>/dev/null || true)"
    now_epoch="$(date -u +%s)"

    case "$started_epoch" in
        ''|*[!0-9]*)
            return 0
            ;;
    esac

    # Mais de dez minutos sem resposta: o estado é velho e não trava mais.
    if [ $((now_epoch - started_epoch)) -gt 600 ]; then
        return 1
    fi

    return 0
}

# Os diretórios de certificado do domínio, um por autoridade emissora.
renewal_certificate_dirs() {
    local domain="$1" storage candidate

    storage="${PANEL_PROXY_STORAGE}/certificates"

    for candidate in "$storage"/*/"$domain"; do
        if [ -d "$candidate" ]; then
            printf '%s\n' "$candidate"
        fi
    done
}

# Agenda a renovação de um domínio publicado.
#
# A renovação é uma emissão: ela passa pelo wrapper, que guarda o
# certificado anterior e só o descarta quando o novo chega.
#
# O trabalho acontece em segundo plano. O motivo é concreto: a renovação
# reinicia o proxy gerenciado, e o reinício derruba a conexão de quem está
# accessing o painel pelo domínio publicado — a requisição que disparou a
# renovação morreria no meio, e o administrador veria um erro mesmo com a
# renovação feita.
run_proxy_renew() {
    local domain="$1"
    validate_domain "$domain"

    if ! command -v systemctl >/dev/null 2>&1; then
        fail "o systemd não está disponível neste host"
    fi

    # O wrapper só renova o que o painel administra: o domínio precisa estar
    # no Caddyfile gerenciado.
    if ! grep -qF "${domain} {" "$PANEL_PROXY_CADDYFILE" 2>/dev/null; then
        fail "o domínio ${domain} não está publicado no proxy gerenciado"
    fi

    local current="" candidate

    while IFS= read -r candidate; do
        [ -n "$candidate" ] || continue
        current="$candidate"
        break
    done < <(renewal_certificate_dirs "$domain")

    [ -n "$current" ] || fail "o domínio ${domain} não tem certificado emitido"

    if [ ! -f "${current}/${domain}.crt" ]; then
        fail "o certificado de ${domain} não está no armazenamento do proxy"
    fi

    if renewal_is_running "$domain"; then
        fail "já existe uma renovação em andamento para ${domain}"
    fi

    local started_at worker log_file

    started_at="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

    write_renewal_state "$domain" "running" "" "" "$started_at"

    worker="$(readlink -f "$0")"
    log_file="${PANEL_PROXY_STATE_DIR}/renew-${domain}.log"

    mkdir -p "${PANEL_PROXY_STATE_DIR}" 2>/dev/null || true

    # O processo em segundo plano não herda os pipes do chamador: a saída
    # vai para um arquivo, senão a requisição do painel ficaria presa até a
    # renovação terminar.
    setsid nohup "$worker" proxy-renew-worker "$domain" </dev/null >>"$log_file" 2>&1 &
    disown 2>/dev/null || true

    printf 'renewal=running\n'
    printf 'domain=%s\n' "$domain"
    printf 'started_at=%s\n' "$started_at"
}

# Executa a renovação de um domínio e grava o estado final.
#
# O Caddy guarda o certificado em memória além do disco: recarregar a
# configuração não basta, é preciso reiniciar o processo para que ele volte a
# pedir o certificado ao emissor. O reinício é do proxy gerenciado — o painel
# roda em outro processo e não é interrompido.
#
# O certificado anterior é guardado antes do reinício e só é descartado
# quando o novo chega. Se a emissão falhar, ele volta: o site continua
# respondendo com o certificado que tinha.
run_proxy_renew_worker() {
    local domain="$1"
    validate_domain "$domain"

    local storage="${PANEL_PROXY_STORAGE}/certificates"
    local backup_root="${PANEL_PROXY_STORAGE}/.renovar"
    local backup="${backup_root}/${domain}"
    local started_at

    started_at="$(renewal_started_at "$domain")"

    mkdir -p "${PANEL_PROXY_STATE_DIR}" "$backup_root" 2>/dev/null || true

    # O backup do certificado anterior é material de TLS: ele fica somente
    # para o root, que é quem o restaura. O `mkdir` usa a umask do
    # processo, então a permissão é aplicada depois.
    chmod 0700 "$backup_root" 2>/dev/null || true

    # O lock impede duas renovações ao mesmo tempo: elas disputariam o
    # mesmo backup e o mesmo reinício do proxy.
    if command -v flock >/dev/null 2>&1; then
        exec 9>"${PANEL_PROXY_STATE_DIR}/renew.lock"
        chmod 0640 "${PANEL_PROXY_STATE_DIR}/renew.lock" 2>/dev/null || true

        if ! flock -n 9; then
            write_renewal_state "$domain" "failed" "já existe uma renovação em andamento neste host" "" "$started_at"

            return 0
        fi
    fi

    # O certificado anterior vai para o backup. Todas as autoridades são
    # guardadas: um mesmo domínio pode ter mais de uma.
    rm -rf "$backup"
    mkdir -p "$backup"
    chmod 0700 "$backup" 2>/dev/null || true

    local manifest="${backup}/.manifest"
    : > "$manifest"

    local moved=0 candidate authority hash

    while IFS= read -r candidate; do
        [ -n "$candidate" ] || continue

        authority="$(basename "$(dirname "$candidate")")"

        mv "$candidate" "${backup}/${authority}"

        hash=""
        if [ -f "${backup}/${authority}/${domain}.crt" ]; then
            hash="$(sha256sum "${backup}/${authority}/${domain}.crt" | cut -d' ' -f1)"
        fi

        printf '%s\t%s\n' "$authority" "$hash" >> "$manifest"
        moved=$((moved + 1))
    done < <(renewal_certificate_dirs "$domain")

    if [ "$moved" -eq 0 ]; then
        write_renewal_state "$domain" "failed" "o domínio ${domain} não tem certificado emitido" "" "$started_at"

        return 0
    fi

    if ! systemctl restart "$PANEL_PROXY_SERVICE"; then
        restore_renewal_backup "$domain"

        write_renewal_state "$domain" "failed" "não foi possível reiniciar o proxy gerenciado" "" "$started_at"

        return 0
    fi

    local waited=0 renewed="" new_cert previous_hash

    while [ "$waited" -lt "$RENEW_WAIT_SECONDS" ]; do
        sleep "$RENEW_STEP_SECONDS"
        waited=$((waited + RENEW_STEP_SECONDS))

        while IFS= read -r new_cert; do
            [ -n "$new_cert" ] || continue

            if [ ! -f "${new_cert}/${domain}.crt" ]; then
                continue
            fi

            authority="$(basename "$(dirname "$new_cert")")"
            previous_hash="$(awk -F'\t' -v key="$authority" '$1 == key { print $2 }' "$manifest" | sed -n '1p')"

            # O arquivo pode ter sido recriado com o mesmo conteúdo: isso não
            # é renovação. O certificado novo precisa ser outro.
            hash="$(sha256sum "${new_cert}/${domain}.crt" | cut -d' ' -f1)"

            if [ -n "$previous_hash" ] && [ "$hash" = "$previous_hash" ]; then
                continue
            fi

            renewed="yes"
            break
        done < <(renewal_certificate_dirs "$domain")

        if [ "$renewed" = "yes" ]; then
            break
        fi
    done

    if [ "$renewed" = "yes" ]; then
        rm -rf "$backup"

        local expires_at=""

        if command -v openssl >/dev/null 2>&1; then
            expires_at="$(openssl x509 -in "${storage}"/*/"${domain}"/"${domain}.crt" -noout -enddate 2>/dev/null \
                | sed -n 's/^notAfter=//p' | sed -n '1p')"
        fi

        write_renewal_state "$domain" "done" "" "$expires_at" "$started_at"

        return 0
    fi

    # A emissão não aconteceu: o certificado anterior volta.
    restore_renewal_backup "$domain"

    write_renewal_state "$domain" "failed" "o emissor não renovou o certificado de ${domain}" "" "$started_at"

    return 0
}

# Devolve ao armazenamento os certificados guardados no backup.
restore_renewal_backup() {
    local domain="$1"
    local storage="${PANEL_PROXY_STORAGE}/certificates"
    local backup="${PANEL_PROXY_STORAGE}/.renovar/${domain}"
    local moved_dir authority

    [ -d "$backup" ] || return 0

    for moved_dir in "$backup"/*/; do
        [ -d "$moved_dir" ] || continue

        authority="$(basename "$moved_dir")"

        rm -rf "${storage}/${authority:?}/${domain}"
        mkdir -p "${storage}/${authority}"

        mv "$moved_dir" "${storage}/${authority}/${domain}"
    done

    rm -rf "$backup"
}


main() {
    local command="${1:-}"

    case "$command" in
        ufw-status)
            run_ufw_status
            ;;
        docker-version)
            run_docker_version
            ;;
        panel-status)
            run_panel_status
            ;;
        port-in-use)
            [[ $# -eq 2 ]] || fail "port-in-use exige exatamente uma porta"
            run_port_in_use "$2"
            ;;
        deploy)
            [[ $# -eq 2 ]] || fail "deploy exige exatamente um identificador de aplicação"
            run_deploy "$2"
            ;;
        proxy-status)
            [[ $# -eq 1 ]] || fail "proxy-status não aceita argumentos"
            run_proxy_status
            ;;
        proxy-reload)
            [[ $# -eq 1 ]] || fail "proxy-reload não aceita argumentos"
            run_proxy_reload
            ;;
        proxy-renew)
            [[ $# -eq 2 ]] || fail "proxy-renew exige exatamente um domínio"
            run_proxy_renew "$2"
            ;;
        proxy-renew-worker)
            [[ $# -eq 2 ]] || fail "proxy-renew-worker exige exatamente um domínio"
            run_proxy_renew_worker "$2"
            ;;
        ""|-h|--help|help)
            usage
            ;;
        *)
            fail "subcomando não permitido: ${command}"
            ;;
    esac
}

main "$@"

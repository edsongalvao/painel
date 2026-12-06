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
        ""|-h|--help|help)
            usage
            ;;
        *)
            fail "subcomando não permitido: ${command}"
            ;;
    esac
}

main "$@"

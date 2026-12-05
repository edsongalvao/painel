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

usage() {
    cat >&2 <<'EOF'
Uso: panel-wrapper <subcomando>

Subcomandos:
  ufw-status          mostra o estado do UFW
  docker-version      mostra a versão do Docker Engine
  panel-status        mostra o estado do serviço do painel
  port-in-use <porta> informa se a porta está em escuta
  deploy <aplicação>  sobe a aplicação com Docker Compose

O subcomando `deploy` lê as variáveis da aplicação pela entrada padrão, uma
por linha, no formato NOME<TAB>valor-em-base64, e as injeta no ambiente do
processo do Docker Compose. O valor nunca vai em argumento de processo nem
em arquivo: o Compose recebe o `environment:` do compose.yaml, que traz só
os nomes das variáveis.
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
        ""|-h|--help|help)
            usage
            ;;
        *)
            fail "subcomando não permitido: ${command}"
            ;;
    esac
}

main "$@"

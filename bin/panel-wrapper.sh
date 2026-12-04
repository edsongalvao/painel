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

usage() {
    cat >&2 <<'EOF'
Uso: panel-wrapper <subcomando>

Subcomandos:
  ufw-status          mostra o estado do UFW
  docker-version      mostra a versão do Docker Engine
  panel-status        mostra o estado do serviço do painel
  port-in-use <porta> informa se a porta está em escuta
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
        ""|-h|--help|help)
            usage
            ;;
        *)
            fail "subcomando não permitido: ${command}"
            ;;
    esac
}

main "$@"

#!/usr/bin/env bash
set -euo pipefail

readonly CONFIG_DIR="/etc/vps-panel"
readonly SSH_USER_FILE="$CONFIG_DIR/ssh-user"

usage() {
    echo "Uso: panel-wrapper docker-status|ufw|ssh-key-add|ssh-key-revoke|ssh-key-list" >&2
    exit 64
}

fail() {
    echo "Erro: $*" >&2
    exit 1
}

validate_port() {
    local port="$1"
    [[ "$port" =~ ^[0-9]{1,5}$ ]] || fail "porta inválida"
    (( port >= 1 && port <= 65535 )) || fail "porta fora do intervalo permitido"
}

validate_protocol() {
    [[ "$1" == "tcp" || "$1" == "udp" ]] || fail "protocolo inválido"
}

ssh_ports() {
    local ports=""
    if command -v /usr/sbin/sshd >/dev/null 2>&1; then
        ports="$(/usr/sbin/sshd -T 2>/dev/null | awk '$1 == "port" { print $2 }' | sort -u)"
    fi
    if command -v /usr/bin/ss >/dev/null 2>&1; then
        local listening
        listening="$(/usr/bin/ss -ltnp 2>/dev/null | awk '/sshd/ { split($4, address, ":"); print address[length(address)] }')"
        if [[ -n "$listening" ]]; then
            ports="$(printf '%s\n%s\n' "$ports" "$listening" | awk 'NF { print }' | sort -nu)"
        fi
    fi
    if [[ -z "$ports" ]]; then
        ports="22"
    fi
    printf '%s\n' "$ports"
}

guard_ssh_port() {
    local port="$1"
    local ssh_port
    while IFS= read -r ssh_port; do
        [[ -n "$ssh_port" ]] || continue
        if [[ "$port" == "$ssh_port" ]]; then
            fail "operação recusada: a porta SSH ativa (${port}/tcp) deve permanecer permitida"
        fi
    done < <(ssh_ports)
}

run_ufw() {
    local action="${1:-}"
    local port="${2:-}"
    local protocol="${3:-tcp}"
    if [[ "$action" == "delete" ]]; then
        [[ "$#" -eq 4 ]] || usage
    else
        [[ "$#" -eq 3 ]] || usage
    fi
    validate_port "$port"
    validate_protocol "$protocol"

    case "$action" in
        allow)
            exec /usr/sbin/ufw allow "$port/$protocol"
            ;;
        deny)
            [[ "$protocol" != "tcp" || -z "$port" ]] || guard_ssh_port "$port"
            exec /usr/sbin/ufw deny "$port/$protocol"
            ;;
        delete)
            local rule_action="${4:-}"
            [[ "$rule_action" == "allow" || "$rule_action" == "deny" ]] || fail "ação de regra inválida"
            if [[ "$protocol" == "tcp" ]]; then
                guard_ssh_port "$port"
            fi
            exec /usr/sbin/ufw --force delete "$rule_action" "$port/$protocol"
            ;;
        *)
            fail "ação UFW inválida"
            ;;
    esac
}

authorized_keys_path() {
    [[ -r "$SSH_USER_FILE" ]] || fail "usuário-alvo SSH não configurado em $SSH_USER_FILE"
    local user
    user="$(<"$SSH_USER_FILE")"
    [[ "$user" =~ ^[a-z_][a-z0-9_-]*\$?$ ]] || fail "usuário SSH configurado inválido"
    local entry
    entry="$(getent passwd "$user")"
    [[ -n "$entry" ]] || fail "usuário SSH não existe"
    local home
    home="$(cut -d: -f6 <<<"$entry")"
    [[ "$home" == /* && "$home" != "/" ]] || fail "home SSH inválido"
    printf '%s\n' "$home/.ssh/authorized_keys"
}

key_fingerprint() {
    local key_file="$1"
    /usr/bin/ssh-keygen -lf "$key_file" -E sha256 2>/dev/null | awk 'NR == 1 { print $2 }'
}

add_ssh_key() {
    local key="${1:-}"
    [[ -n "$key" && ${#key} -le 16384 ]] || fail "chave pública ausente ou muito longa"
    [[ "$key" != *$'\n'* && "$key" != *$'\r'* ]] || fail "informe uma única chave por operação"

    local key_type key_data
    read -r key_type key_data _ <<<"$key"
    case "$key_type" in
        ssh-ed25519|ecdsa-sha2-nistp256|ecdsa-sha2-nistp384|ecdsa-sha2-nistp521|ssh-rsa)
            ;;
        *)
            fail "tipo de chave não suportado"
            ;;
    esac
    [[ "$key_data" =~ ^[A-Za-z0-9+/]+={0,2}$ ]] || fail "formato da chave pública inválido"

    local target temp_key fingerprint user
    target="$(authorized_keys_path)"
    user="$(<"$SSH_USER_FILE")"
    temp_key="$(mktemp)"
    trap 'rm -f "$temp_key"' RETURN
    printf '%s\n' "$key" > "$temp_key"
    fingerprint="$(key_fingerprint "$temp_key")"
    [[ "$fingerprint" == SHA256:* ]] || fail "ssh-keygen rejeitou a chave pública"

    runuser -u "$user" -- install -d -m 0700 "$(dirname "$target")"
    runuser -u "$user" -- touch "$target"
    runuser -u "$user" -- chmod 0600 "$target"

    local existing
    while IFS= read -r existing; do
        [[ -n "$existing" ]] || continue
        printf '%s\n' "$existing" > "$temp_key"
        if [[ "$(key_fingerprint "$temp_key")" == "$fingerprint" ]]; then
            printf '%s\n' "$fingerprint"
            return 0
        fi
    done < "$target"

    printf '%s\n' "$key" | runuser -u "$user" -- tee -a "$target" >/dev/null
    runuser -u "$user" -- chmod 0600 "$target"
    printf '%s\n' "$fingerprint"
}

revoke_ssh_key() {
    local fingerprint="${1:-}"
    [[ "$fingerprint" =~ ^SHA256:[A-Za-z0-9+/]+$ ]] || fail "fingerprint inválido"

    local target user temp_file temp_key line
    target="$(authorized_keys_path)"
    user="$(<"$SSH_USER_FILE")"
    [[ -f "$target" ]] || fail "authorized_keys não existe"
    temp_file="$(runuser -u "$user" -- mktemp "$(dirname "$target")/.authorized_keys.XXXXXX")"
    temp_key="$(mktemp)"
    trap 'rm -f "$temp_key" "$temp_file"' RETURN
    local found=0

    while IFS= read -r line || [[ -n "$line" ]]; do
        printf '%s\n' "$line" > "$temp_key"
        if [[ "$(key_fingerprint "$temp_key")" == "$fingerprint" ]]; then
            found=1
        else
            printf '%s\n' "$line" | runuser -u "$user" -- tee -a "$temp_file" >/dev/null
        fi
    done < "$target"

    [[ "$found" -eq 1 ]] || fail "chave não encontrada"
    runuser -u "$user" -- chmod 0600 "$temp_file"
    runuser -u "$user" -- mv -f "$temp_file" "$target"
    printf '%s\n' "$fingerprint"
}

command_name="${1:-}"
shift || true

case "$command_name" in
    docker-status)
        [[ "$#" -eq 0 ]] || usage
        exec /usr/bin/docker info --format '{{json .ServerVersion}}'
        ;;
    ufw)
        [[ "$#" -ge 2 && "$#" -le 4 ]] || usage
        run_ufw "$@"
        ;;
    ssh-key-add)
        [[ "$#" -eq 1 ]] || usage
        add_ssh_key "$1"
        ;;
    ssh-key-revoke)
        [[ "$#" -eq 1 ]] || usage
        revoke_ssh_key "$1"
        ;;
    ssh-key-list)
        [[ "$#" -eq 0 ]] || usage
        target="$(authorized_keys_path)"
        [[ -f "$target" ]] || exit 0
        temp_key="$(mktemp)"
        trap 'rm -f "$temp_key"' EXIT
        while IFS= read -r line; do
            [[ -n "$line" ]] || continue
            printf '%s\n' "$line" > "$temp_key"
            fingerprint="$(key_fingerprint "$temp_key")"
            [[ "$fingerprint" == SHA256:* ]] && printf '%s\n' "$fingerprint"
        done < "$target"
        ;;
    *)
        usage
        ;;
esac

#!/usr/bin/env bash
set -Eeuo pipefail

readonly PANEL_REPO="${PANEL_REPO:-edsongalvao/painel}"
readonly PANEL_REF="${PANEL_REF:-main}"
readonly PANEL_DIR="${PANEL_DIR:-/opt/vps-panel}"
readonly PANEL_CONFIG_DIR="/etc/vps-panel"
readonly PANEL_USER="panel-user"
readonly FRANKENPHP_VERSION="${FRANKENPHP_VERSION:-v1.14.1}"
readonly FRANKENPHP_X86_SHA256="${FRANKENPHP_X86_SHA256:-}"
readonly FRANKENPHP_ARM_SHA256="${FRANKENPHP_ARM_SHA256:-}"
readonly PANEL_PORT="${PANEL_PORT:-8080}"

if [[ ! "$PANEL_PORT" =~ ^[0-9]+$ ]] || (( 10#$PANEL_PORT < 1 || 10#$PANEL_PORT > 65535 )); then
    echo "Erro: PANEL_PORT inválida: $PANEL_PORT" >&2
    exit 1
fi

die() {
    echo "Erro: $*" >&2
    exit 1
}

require_root() {
    if [[ "$(id -u)" -ne 0 ]]; then
        die "execute com sudo -E bash"
    fi
}

detect_os() {
    if [[ ! -r /etc/os-release ]]; then
        die "não foi possível detectar o sistema operacional"
    fi
    # shellcheck disable=SC1091
    source /etc/os-release
    if [[ "$ID" != "ubuntu" && "$ID" != "debian" ]]; then
        die "distribuição não suportada: ${PRETTY_NAME:-$ID}"
    fi
    if [[ "$ID" == "ubuntu" && "$VERSION_ID" != "22.04" && "$VERSION_ID" != "24.04" ]]; then
        die "Ubuntu suportado: 22.04 ou 24.04 (detectado $VERSION_ID)"
    fi
    if [[ "$ID" == "debian" && "$VERSION_ID" != "12" ]]; then
        die "Debian suportado: 12 (detectado $VERSION_ID)"
    fi
}

install_packages() {
    export DEBIAN_FRONTEND=noninteractive
    apt-get update
    apt-get install -y ca-certificates curl git sqlite3 ufw tar jq rsync cron util-linux iproute2 composer unzip openssh-client

    if ! command -v docker >/dev/null 2>&1; then
        apt-get install -y docker.io
    fi
    if ! docker compose version >/dev/null 2>&1; then
        apt-get install -y docker-compose-plugin || true
    fi
}

ensure_user() {
    if ! getent group "$PANEL_USER" >/dev/null; then
        groupadd --system "$PANEL_USER"
    fi
    if ! id "$PANEL_USER" >/dev/null 2>&1; then
        useradd --system --gid "$PANEL_USER" --home-dir "$PANEL_DIR" --shell /usr/sbin/nologin "$PANEL_USER"
    fi
    if getent group docker >/dev/null; then
        usermod -aG docker "$PANEL_USER"
    fi
}

ensure_directories() {
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR"
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR/data"
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR/config"
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR/public"
    install -d -m 0750 -o root -g "$PANEL_USER" "$PANEL_CONFIG_DIR"
}

set_panel_permissions() {
    chown -R "$PANEL_USER:$PANEL_USER" "$PANEL_DIR"
    chmod 0750 "$PANEL_DIR" "$PANEL_DIR/data" "$PANEL_DIR/config" "$PANEL_DIR/public"
}

ensure_secret_key() {
    local key_path="$PANEL_CONFIG_DIR/env.key"
    if [[ ! -e "$key_path" ]]; then
        local temporary
        temporary="$(mktemp)"
        head -c 32 /dev/urandom > "$temporary"
        [[ "$(wc -c < "$temporary")" -eq 32 ]] || die "não foi possível gerar a chave de ambiente"
        install -m 0600 -o "$PANEL_USER" -g "$PANEL_USER" "$temporary" "$key_path"
        rm -f "$temporary"
    else
        [[ -f "$key_path" && ! -L "$key_path" ]] || die "caminho da chave de ambiente inválido"
        [[ "$(wc -c < "$key_path")" -eq 32 ]] || die "chave de ambiente existente tem tamanho inválido"
        chown "$PANEL_USER:$PANEL_USER" "$key_path"
        chmod 0600 "$key_path"
    fi
}

download_panel() {
    local work_dir archive archive_name url extract_dir
    work_dir="$(mktemp -d)"

    if [[ "$PANEL_REF" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
        archive_name="vpsadmin-${PANEL_REF}.tar.gz"
        url="https://github.com/${PANEL_REPO}/releases/download/${PANEL_REF}"
        archive="$work_dir/$archive_name"
        if ! curl -fsSL --retry 3 --retry-delay 2 "$url/$archive_name" -o "$archive"; then
            rm -rf "$work_dir"
            die "não foi possível baixar o artefato do release ${PANEL_REF}"
        fi
        if ! curl -fsSL --retry 3 --retry-delay 2 "$url/SHA256SUMS" -o "$work_dir/SHA256SUMS"; then
            rm -rf "$work_dir"
            die "não foi possível baixar o checksum do release ${PANEL_REF}"
        fi

        local expected actual
        expected="$(awk -v name="$archive_name" '$2 == name { print $1; found = 1 } END { if (!found) exit 1 }' "$work_dir/SHA256SUMS")" || {
            rm -rf "$work_dir"
            die "checksum ausente para $archive_name"
        }
        [[ "$expected" =~ ^[[:xdigit:]]{64}$ ]] || {
            rm -rf "$work_dir"
            die "checksum inválido para $archive_name"
        }
        actual="$(sha256sum "$archive" | awk '{print $1}')"
        [[ "$actual" == "$expected" ]] || {
            rm -rf "$work_dir"
            die "checksum inválido do release (esperado $expected, obtido $actual)"
        }
    else
        archive="$work_dir/source.tar.gz"
        url="https://github.com/${PANEL_REPO}/archive/${PANEL_REF}.tar.gz"
        if ! curl -fsSL --retry 3 --retry-delay 2 "$url" -o "$archive"; then
            rm -rf "$work_dir"
            die "não foi possível baixar o código na referência ${PANEL_REF}"
        fi
    fi

    if ! tar -tzf "$archive" >/dev/null; then
        rm -rf "$work_dir"
        die "arquivo de instalação inválido"
    fi

    extract_dir="$work_dir/extracted"
    mkdir "$extract_dir"
    if ! tar -xzf "$archive" -C "$extract_dir" --strip-components=1; then
        rm -rf "$work_dir"
        die "não foi possível extrair o arquivo de instalação"
    fi

    if [[ ! -f "$extract_dir/composer.json" ]]; then
        rm -rf "$work_dir"
        die "o artefato de ${PANEL_REPO}@${PANEL_REF} não contém composer.json; verifique PANEL_REPO e PANEL_REF"
    fi

    rsync_available=false
    if command -v rsync >/dev/null 2>&1; then
        rsync_available=true
    fi

    if [[ "$rsync_available" == true ]]; then
        rsync -a --delete \
            --exclude '.git' --exclude 'docs' --exclude 'data/' \
            "$extract_dir/" "$PANEL_DIR/"
    else
        cp -a "$extract_dir/." "$PANEL_DIR/"
    fi

    rm -rf "$work_dir"
}

release_asset_digest() {
    local asset="$1"
    local api_url="https://api.github.com/repos/php/frankenphp/releases/tags/${FRANKENPHP_VERSION}"
    local api_json digest
    api_json="$(mktemp)"
    if ! curl -fsSL --retry 3 --retry-delay 2 \
        -H 'Accept: application/vnd.github+json' \
        "$api_url" -o "$api_json"; then
        rm -f "$api_json"
        return 1
    fi
    digest="$(jq -r --arg name "$asset" \
        '[.assets[] | select(.name == $name) | .digest // empty][0] // empty' \
        "$api_json" 2>/dev/null || true)"
    rm -f "$api_json"
    printf '%s\n' "${digest#sha256:}"
}

download_frankenphp() {
    local arch asset expected
    arch="$(dpkg --print-architecture)"
    case "$arch" in
        amd64)
            asset="frankenphp-linux-x86_64"
            expected="$FRANKENPHP_X86_SHA256"
            ;;
        arm64)
            asset="frankenphp-linux-aarch64"
            expected="$FRANKENPHP_ARM_SHA256"
            ;;
        *)
            die "arquitetura não suportada: $arch"
            ;;
    esac

    if [[ -z "$expected" ]]; then
        expected="$(release_asset_digest "$asset" || true)"
    fi
    if [[ ! "$expected" =~ ^[0-9a-f]{64}$ ]]; then
        die "não foi possível obter o checksum de $asset; defina FRANKENPHP_X86_SHA256 ou FRANKENPHP_ARM_SHA256"
    fi

    local target="/usr/local/bin/vps-panel-frankenphp"
    local temporary
    temporary="$(mktemp)"
    local url="https://github.com/php/frankenphp/releases/download/${FRANKENPHP_VERSION}/${asset}"

    curl -fsSL --retry 3 --retry-delay 2 "$url" -o "$temporary"
    chmod 0755 "$temporary"

    local actual
    actual="$(sha256sum "$temporary" | awk '{print $1}')"
    [[ "$actual" == "$expected" ]] || die "checksum inválido do FrankenPHP (esperado $expected, obtido $actual); o release pode ter sido substituído, defina FRANKENPHP_X86_SHA256 ou FRANKENPHP_ARM_SHA256"

    install -m 0755 -o root -g root "$temporary" "$target"
    rm -f "$temporary"

    # O FrankenPHP mais recente embute PHP 8.6; o projeto exige ^8.4 (>= 8.4 e < 9.0).
    local php_version
    php_version="$("$target" php-cli -r 'echo PHP_VERSION;')" \
        || die "não foi possível executar o PHP embutido no FrankenPHP"
    if ! "$target" php-cli -r 'exit(PHP_VERSION_ID >= 80400 && PHP_VERSION_ID < 90000 ? 0 : 1);'; then
        die "o binário não fornece PHP >= 8.4 e < 9.0 (versão: ${php_version})"
    fi
    "$target" php-cli -r 'exit(function_exists("proc_open") ? 0 : 1);' \
        || die "o FrankenPHP precisa disponibilizar proc_open para o console restrito"
}

stop_panel_services() {
    # Uma reinstalação encontra as próprias portas ocupadas; parar os serviços
    # do painel antes da checagem mantém o instalador idempotente sem mascarar
    # conflitos com outros processos.
    systemctl stop vps-panel-console.service vps-panel.service 2>/dev/null || true
}

check_port() {
    local port="$1"
    if command -v ss >/dev/null 2>&1 && ss -H -ltn "( sport = :${port} )" | grep -q .; then
        die "porta ${port} ocupada; a instalação não irá substituir o proxy existente"
    fi
}

configure_firewall() {
    if ! command -v ufw >/dev/null 2>&1; then
        return
    fi
    if ufw allow "${PANEL_PORT}/tcp" >/dev/null 2>&1; then
        echo "UFW: porta ${PANEL_PORT}/tcp liberada"
    else
        echo "Aviso: não foi possível liberar a porta ${PANEL_PORT}/tcp no UFW." >&2
    fi
}

wait_for_panel() {
    local url="http://127.0.0.1:${PANEL_PORT}/health"
    local attempts=30
    while (( attempts > 0 )); do
        if curl -fsS --max-time 2 "$url" >/dev/null 2>&1; then
            return 0
        fi
        sleep 1
        attempts=$((attempts - 1))
    done
    echo "Erro: o painel não respondeu em ${url}." >&2
    systemctl --no-pager --lines=80 status vps-panel.service >&2 || true
    journalctl -u vps-panel.service -n 80 --no-pager >&2 || true
    return 1
}

install_config() {
    local caddyfile service_file console_service_file
    caddyfile="$(mktemp)"
    service_file="$(mktemp)"
    console_service_file="$(mktemp)"

    sed \
        -e "s|^:8080 |:${PANEL_PORT} |" \
        -e "s|/opt/vps-panel|$PANEL_DIR|g" \
        "$PANEL_DIR/config/Caddyfile" > "$caddyfile"

    sed \
        -e "s|^WorkingDirectory=/opt/vps-panel$|WorkingDirectory=$PANEL_DIR|" \
        -e "s|^ReadWritePaths=/opt/vps-panel/data|ReadWritePaths=$PANEL_DIR/data|" \
        "$PANEL_DIR/config/systemd/vps-panel.service" > "$service_file"

    sed \
        -e "s|^WorkingDirectory=/opt/vps-panel$|WorkingDirectory=$PANEL_DIR|" \
        -e "s|/opt/vps-panel|$PANEL_DIR|g" \
        "$PANEL_DIR/config/systemd/vps-panel-console.service" > "$console_service_file"

    install -m 0640 -o root -g "$PANEL_USER" "$caddyfile" "$PANEL_CONFIG_DIR/Caddyfile"
    install -m 0644 -o root -g root "$service_file" /etc/systemd/system/vps-panel.service
    install -m 0644 -o root -g root "$console_service_file" /etc/systemd/system/vps-panel-console.service
    rm -f "$caddyfile" "$service_file" "$console_service_file"
}

install_composer_dependencies() {
    local frankenphp="/usr/local/bin/vps-panel-frankenphp"
    local composer_bin="/usr/bin/composer"
    if [[ ! -f "$composer_bin" ]]; then
        composer_bin="$(command -v composer || true)"
    fi
    [[ -n "$composer_bin" ]] || die "Composer não encontrado; instale o pacote composer"
    set_panel_permissions
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR/vendor"
    runuser -u "$PANEL_USER" -- test -w "$PANEL_DIR/vendor" \
        || die "o usuário $PANEL_USER não pode escrever em $PANEL_DIR/vendor"
    runuser -u "$PANEL_USER" -- env HOME="$PANEL_DIR" \
        "$frankenphp" php-cli "$composer_bin" \
        --working-dir="$PANEL_DIR" install --no-dev --no-interaction --prefer-dist --optimize-autoloader
}

install_wrapper() {
    install -m 0750 -o root -g root "$PANEL_DIR/bin/panel-wrapper.sh" /usr/local/bin/panel-wrapper

    local ssh_user=""
    if [[ -n "${PANEL_SSH_USER:-}" ]]; then
        ssh_user="$PANEL_SSH_USER"
        getent passwd "$ssh_user" >/dev/null \
            || die "PANEL_SSH_USER não existe: $ssh_user"
    elif [[ -n "${SUDO_USER:-}" && "${SUDO_USER}" != "root" ]]; then
        ssh_user="$SUDO_USER"
    else
        # Instalações feitas diretamente como root não têm SUDO_USER. Usa o
        # primeiro usuário humano com shell válido; em último caso, root.
        ssh_user="$(awk -F: '$3 >= 1000 && $3 < 65534 && $7 !~ /(nologin|false)$/ { print $1; exit }' /etc/passwd)"
        ssh_user="${ssh_user:-root}"
    fi

    if [[ -n "$ssh_user" ]] && getent passwd "$ssh_user" >/dev/null; then
        printf '%s\n' "$ssh_user" > "$PANEL_CONFIG_DIR/ssh-user"
        chmod 0640 "$PANEL_CONFIG_DIR/ssh-user"
        chown root:"$PANEL_USER" "$PANEL_CONFIG_DIR/ssh-user"
        echo "Gerenciamento de chaves SSH habilitado para o usuário: $ssh_user"
    fi

    cat > /etc/sudoers.d/panel-wrapper <<'EOF'
panel-user ALL=(root) NOPASSWD: /usr/local/bin/panel-wrapper *
EOF
    chmod 0440 /etc/sudoers.d/panel-wrapper
    visudo -cf /etc/sudoers.d/panel-wrapper
}

install_maintenance_cron() {
    cat > /etc/cron.d/vps-panel-maintenance <<EOF
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
15 3 * * * panel-user /usr/bin/flock -n $PANEL_DIR/data/maintenance.lock /usr/local/bin/vps-panel-frankenphp php-cli $PANEL_DIR/bin/maintenance-cli.php --all 2>&1 | /usr/bin/logger -t vps-panel-maintenance
EOF
    chmod 0644 /etc/cron.d/vps-panel-maintenance
    systemctl enable --now cron
}

main() {
    require_root
    detect_os
    install_packages
    ensure_user
    ensure_directories
    ensure_secret_key
    download_panel
    set_panel_permissions
    download_frankenphp
    install_composer_dependencies
    stop_panel_services
    check_port "$PANEL_PORT"
    check_port 8081
    install_config
    install_wrapper
    install_maintenance_cron
    configure_firewall

    systemctl daemon-reload
    systemctl enable --now vps-panel.service
    systemctl enable --now vps-panel-console.service
    wait_for_panel

    local primary_ip
    primary_ip="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i = 1; i <= NF; i++) if ($i == "src") { print $(i + 1); exit }}')"

    echo "VPS Admin instalado em $PANEL_DIR"
    echo "Painel disponível em http://${primary_ip:-127.0.0.1}:${PANEL_PORT}"
    echo "Se houver firewall externo do provedor, libere ${PANEL_PORT}/tcp para acesso público."
}

main "$@"

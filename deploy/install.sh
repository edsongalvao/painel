#!/usr/bin/env bash
#
# Instalador idempotente do TinyPanel.
#
# Executa em Ubuntu 22.04/24.04 LTS e Debian 12, instala o FrankenPHP fixado
# (PHP 8.6) em Worker mode e publica o painel no perfil de exposição por IP.
# Reexecutar o script não duplica usuário, diretório, unidade ou regra de
# sudoers.
#
# Uso:
#   curl -fsSL https://raw.githubusercontent.com/edsongalvao/painel/main/deploy/install.sh | sudo -E bash
#
# Variáveis de ambiente reconhecidas:
#   PANEL_REF      referência do código (tag vX.Y.Z ou main). Padrão: main
#   PANEL_REPO     repositório de origem. Padrão: edsongalvao/painel
#   PANEL_DIR      diretório de instalação. Padrão: /opt/tinypanel
#   PANEL_PORT     porta do perfil de exposição por IP. Padrão: 8080

set -Eeuo pipefail

PANEL_REPO="${PANEL_REPO:-edsongalvao/painel}"
PANEL_REF="${PANEL_REF:-main}"
PANEL_DIR="${PANEL_DIR:-/opt/tinypanel}"
PANEL_CONFIG_DIR="${PANEL_CONFIG_DIR:-/etc/tinypanel}"
PANEL_STATE_DIR="${PANEL_STATE_DIR:-/var/lib/tinypanel}"
PANEL_USER="${PANEL_USER:-panel-user}"
PANEL_PORT="${PANEL_PORT:-8080}"

# Runtime fixado. O mesmo par versão/checksum fica em deploy/runtime.lock e é
# revalidado por bin/verify-phase1.php.
FRANKENPHP_VERSION="${FRANKENPHP_VERSION:-v1.14.1}"
FRANKENPHP_SHA256_X86_64="${FRANKENPHP_SHA256_X86_64:-8a2823127052d3bc13352fb6a6f3440cf700515d880c1a7e103743e90a716948}"
FRANKENPHP_SHA256_AARCH64="${FRANKENPHP_SHA256_AARCH64:-b1f99abf2971bdf0d1f9d36ec9ad986dbbe07aee3111c98fc0c19c625ad7b536}"
FRANKENPHP_PHP_MIN_ID=80600
FRANKENPHP_PHP_MAX_ID=90000

FRANKENPHP_BINARY="/usr/local/bin/tinypanel-frankenphp"
REQUIRED_EXTENSIONS="pdo pdo_sqlite openssl curl mbstring json"

log() {
    printf '==> %s\n' "$*"
}

warn() {
    printf 'Aviso: %s\n' "$*" >&2
}

die() {
    printf 'Erro: %s\n' "$*" >&2
    exit 1
}

require_root() {
    if [[ "$(id -u)" -ne 0 ]]; then
        die "execute com sudo -E bash"
    fi
}

validate_port() {
    if [[ ! "$PANEL_PORT" =~ ^[0-9]+$ ]] || (( 10#$PANEL_PORT < 1 || 10#$PANEL_PORT > 65535 )); then
        die "PANEL_PORT inválida: ${PANEL_PORT}"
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
        die "Ubuntu suportado: 22.04 ou 24.04 (detectado ${VERSION_ID})"
    fi

    if [[ "$ID" == "debian" && "$VERSION_ID" != "12" ]]; then
        die "Debian suportado: 12 (detectado ${VERSION_ID})"
    fi
}

install_packages() {
    log "instalando dependências do sistema"

    export DEBIAN_FRONTEND=noninteractive

    apt-get update
    apt-get install -y \
        ca-certificates curl git sqlite3 ufw tar rsync cron util-linux iproute2 \
        unzip openssh-client gnupg
}

# O Caddy do proxy gerenciado.
#
# É o repositório oficial do Caddy, e a instalação serve a uma unidade
# própria (tinypanel-proxy.service), separada do runtime do painel. Um Caddy
# ou Nginx já instalado no host não é tocado: o painel apenas o detecta e
# avisa que a porta 80 está ocupada.
install_caddy() {
    if command -v caddy >/dev/null 2>&1; then
        log "caddy já está instalado: o proxy gerenciado passa a usá-lo em uma instância própria"
        CADDY_INSTALLED_BY_PANEL=0
        return 0
    fi

    log "instalando o Caddy do proxy gerenciado"

    # O repositório do Caddy assina com a chave em /usr/share/keyrings — é o
    # caminho que a própria lista de repositório declara. Gravar a chave em
    # outro lugar faz o apt recusar o repositório com "NO_PUBKEY".
    local keyring="/usr/share/keyrings/caddy-stable-archive-keyring.gpg"

    install -m 0755 -d /usr/share/keyrings

    curl -fsSL https://dl.cloudsmith.io/public/caddy/stable/gpg.key \
        | gpg --dearmor --yes -o "$keyring"

    [ -s "$keyring" ] || fail "não foi possível importar a chave do repositório do Caddy"

    chmod 0644 "$keyring"

    curl -fsSL https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt \
        > /etc/apt/sources.list.d/caddy-stable.list

    apt-get update -qq
    apt-get install -y --no-install-recommends caddy

    CADDY_INSTALLED_BY_PANEL=1
}

# O Docker Engine vem do repositório oficial, e não do docker.io do Debian:
# o docker.io do bookworm traz o Compose v1 (Python), que ignora
# deploy.resources.limits e não entende o nome do projeto no compose.yaml.
#
# O grupo docker NÃO recebe o usuário do painel: o acesso privilegiado
# continua passando pelo /usr/local/bin/panel-wrapper, que só aceita
# subcomandos de uma allowlist (RNF-04).
install_docker() {
    if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then
        log "docker já está instalado com o Compose v2"
        return 0
    fi

    log "instalando o Docker Engine e o Compose v2"

    install -m 0755 -d /etc/apt/keyrings

    curl -fsSL https://download.docker.com/linux/debian/gpg -o /etc/apt/keyrings/docker.asc
    chmod a+r /etc/apt/keyrings/docker.asc

    printf '%s\n' \
        "deb [arch=amd64 signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/debian bookworm stable" \
        > /etc/apt/sources.list.d/docker.list

    apt-get update -qq

    apt-get install -y --no-install-recommends \
        docker-ce \
        docker-ce-cli \
        containerd.io \
        docker-buildx-plugin \
        docker-compose-plugin

    systemctl enable --now docker
}

ensure_user() {
    if ! getent group "$PANEL_USER" >/dev/null; then
        groupadd --system "$PANEL_USER"
    fi

    if ! id "$PANEL_USER" >/dev/null 2>&1; then
        useradd --system --gid "$PANEL_USER" --home-dir "$PANEL_DIR" --shell /usr/sbin/nologin "$PANEL_USER"
    fi
}

ensure_directories() {
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR"
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR/data"
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR/data/apps"
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR/data/env"
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR/public"
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR/public/assets"
    install -d -m 0750 -o root -g "$PANEL_USER" "$PANEL_CONFIG_DIR"

    # O Caddy guarda certificados e chaves neste diretório; ele precisa ser
    # gravável para o perfil por domínio (emissão ACME).
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_STATE_DIR"
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_STATE_DIR/caddy"

    # O proxy gerenciado tem o próprio armazenamento de certificados, separado
    # do Caddy do painel: os dois nunca dividem um diretório de chaves.
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_STATE_DIR/proxy"

    # O estado das renovações de certificado. Quem escreve é o wrapper
    # privilegiado, em segundo plano; quem lê é o painel.
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_STATE_DIR/proxy/state"

    # O Caddyfile do proxy gerenciado. O diretório é do usuário do painel,
    # porque é o painel quem reescreve a região dos sites a cada publicação.
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_CONFIG_DIR/proxy"
}

set_panel_permissions() {
    chown -R "$PANEL_USER:$PANEL_USER" "$PANEL_DIR"
    chmod 0750 "$PANEL_DIR" "$PANEL_DIR/data" "$PANEL_DIR/public" "$PANEL_DIR/public/assets"
}

ensure_secret_key() {
    local key_path="$PANEL_CONFIG_DIR/env.key"

    if [[ ! -e "$key_path" ]]; then
        local temporary
        temporary="$(mktemp)"
        head -c 32 /dev/urandom > "$temporary"

        if [[ "$(wc -c < "$temporary")" -ne 32 ]]; then
            rm -f "$temporary"
            die "não foi possível gerar a chave de ambiente"
        fi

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
        archive_name="tinypanel-${PANEL_REF}.tar.gz"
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
            die "checksum ausente para ${archive_name}"
        }

        [[ "$expected" =~ ^[[:xdigit:]]{64}$ ]] || {
            rm -rf "$work_dir"
            die "checksum inválido para ${archive_name}"
        }

        actual="$(sha256sum "$archive" | awk '{print $1}')"

        [[ "$actual" == "$expected" ]] || {
            rm -rf "$work_dir"
            die "checksum inválido do release (esperado ${expected}, obtido ${actual})"
        }
    else
        archive="$work_dir/source.tar.gz"
        url="https://github.com/${PANEL_REPO}/archive/${PANEL_REF}.tar.gz"

        if ! curl -fsSL --retry 3 --retry-delay 2 "$url" -o "$archive"; then
            rm -rf "$work_dir"
            die "não foi possível baixar o código na referência ${PANEL_REF}"
        fi
    fi

    if ! tar -tzf "$archive" >/dev/null 2>&1; then
        rm -rf "$work_dir"
        die "arquivo de instalação inválido"
    fi

    extract_dir="$work_dir/extracted"
    mkdir -p "$extract_dir"

    if ! tar -xzf "$archive" -C "$extract_dir" --strip-components=1; then
        rm -rf "$work_dir"
        die "não foi possível extrair o arquivo de instalação"
    fi

    if [[ ! -f "$extract_dir/composer.json" ]]; then
        rm -rf "$work_dir"
        die "o artefato de ${PANEL_REPO}@${PANEL_REF} não contém composer.json; verifique PANEL_REPO e PANEL_REF"
    fi

    if command -v rsync >/dev/null 2>&1; then
        rsync -a --delete \
            --exclude '.git' --exclude 'docs' --exclude 'data/' --exclude 'prints/' \
            "$extract_dir/" "$PANEL_DIR/"
    else
        cp -a "$extract_dir/." "$PANEL_DIR/"
    fi

    rm -rf "$work_dir"
}

load_runtime_lock() {
    local lock_file="$PANEL_DIR/deploy/runtime.lock"

    if [[ ! -f "$lock_file" ]]; then
        return 0
    fi

    local version checksum_x86 checksum_arm php_min

    version="$(awk -F= '$1 == "FRANKENPHP_VERSION" { print $2 }' "$lock_file")"
    checksum_x86="$(awk -F= '$1 == "FRANKENPHP_SHA256_X86_64" { print $2 }' "$lock_file")"
    checksum_arm="$(awk -F= '$1 == "FRANKENPHP_SHA256_AARCH64" { print $2 }' "$lock_file")"
    php_min="$(awk -F= '$1 == "FRANKENPHP_PHP_MIN" { print $2 }' "$lock_file")"

    [[ -n "$version" ]] && FRANKENPHP_VERSION="$version"
    [[ -n "$checksum_x86" ]] && FRANKENPHP_SHA256_X86_64="$checksum_x86"
    [[ -n "$checksum_arm" ]] && FRANKENPHP_SHA256_AARCH64="$checksum_arm"

    if [[ "$php_min" =~ ^([0-9]+)\.([0-9]+)$ ]]; then
        FRANKENPHP_PHP_MIN_ID=$(( 10#${BASH_REMATCH[1]} * 10000 + 10#${BASH_REMATCH[2]} * 100 ))
    fi

    export FRANKENPHP_VERSION FRANKENPHP_SHA256_X86_64 FRANKENPHP_SHA256_AARCH64 FRANKENPHP_PHP_MIN_ID
}

download_frankenphp() {
    local arch asset expected

    arch="$(dpkg --print-architecture)"

    case "$arch" in
        amd64)
            asset="frankenphp-linux-x86_64"
            expected="$FRANKENPHP_SHA256_X86_64"
            ;;
        arm64)
            asset="frankenphp-linux-aarch64"
            expected="$FRANKENPHP_SHA256_AARCH64"
            ;;
        *)
            die "arquitetura não suportada: ${arch}"
            ;;
    esac

    [[ "$expected" =~ ^[0-9a-f]{64}$ ]] \
        || die "checksum de ${asset} inválido; defina FRANKENPHP_SHA256_X86_64 ou FRANKENPHP_SHA256_AARCH64"

    # O binário já instalado, com o checksum esperado, não precisa ser
    # baixado de novo: a atualização é do código do painel, e o runtime
    # continua igual.
    if [[ -x "$FRANKENPHP_BINARY" ]]; then
        local installed
        installed="$(sha256sum "$FRANKENPHP_BINARY" 2>/dev/null | awk '{print $1}')"

        if [[ "$installed" == "$expected" ]]; then
            log "FrankenPHP ${FRANKENPHP_VERSION} já instalado com o checksum esperado"
            return 0
        fi
    fi

    local temporary url
    temporary="$(mktemp)"
    url="https://github.com/php/frankenphp/releases/download/${FRANKENPHP_VERSION}/${asset}"

    log "baixando FrankenPHP ${FRANKENPHP_VERSION} (${asset})"

    if ! curl -fsSL --retry 3 --retry-delay 2 "$url" -o "$temporary"; then
        rm -f "$temporary"
        die "não foi possível baixar o FrankenPHP ${FRANKENPHP_VERSION}"
    fi

    chmod 0755 "$temporary"

    local actual
    actual="$(sha256sum "$temporary" | awk '{print $1}')"

    if [[ "$actual" != "$expected" ]]; then
        rm -f "$temporary"
        die "checksum inválido do FrankenPHP (esperado ${expected}, obtido ${actual}); o artefato pode ter sido substituído"
    fi

    install -m 0755 -o root -g root "$temporary" "$FRANKENPHP_BINARY"
    rm -f "$temporary"

    validate_runtime
}

validate_runtime() {
    local php_version

    php_version="$("$FRANKENPHP_BINARY" php-cli -r 'echo PHP_VERSION;')" \
        || die "não foi possível executar o PHP embutido no FrankenPHP"

    if ! "$FRANKENPHP_BINARY" php-cli -r "exit(PHP_VERSION_ID >= ${FRANKENPHP_PHP_MIN_ID} && PHP_VERSION_ID < ${FRANKENPHP_PHP_MAX_ID} ? 0 : 1);"; then
        die "o binário fixado não embute PHP 8.6 (obtido: ${php_version}); o painel exige PHP >= 8.6 e < 9.0"
    fi

    local missing=""
    local extension

    for extension in $REQUIRED_EXTENSIONS; do
        if ! "$FRANKENPHP_BINARY" php-cli -r "exit(extension_loaded('${extension}') ? 0 : 1);"; then
            missing="${missing} ${extension}"
        fi
    done

    if [[ -n "$missing" ]]; then
        die "o FrankenPHP ${FRANKENPHP_VERSION} não expõe as extensões obrigatórias:${missing}. Use a imagem dunglas/frankenphp:${FRANKENPHP_VERSION#v}-php8.6 ou um binário com essas extensões."
    fi

    if ! "$FRANKENPHP_BINARY" php-cli -r 'exit(function_exists("proc_open") ? 0 : 1);'; then
        die "o FrankenPHP precisa disponibilizar proc_open para o console restrito"
    fi

    log "runtime validado: FrankenPHP ${FRANKENPHP_VERSION} com PHP ${php_version}"
}

install_composer_dependencies() {
    local composer_bin

    composer_bin="$(command -v composer || true)"

    if [[ -z "$composer_bin" ]]; then
        # O Composer roda com o próprio PHP do FrankenPHP, garantindo a mesma
        # versão do runtime de produção.
        composer_bin="$PANEL_DIR/bin/composer.phar"

        if [[ ! -f "$composer_bin" ]]; then
            curl -fsSL --retry 3 --retry-delay 2 \
                https://getcomposer.org/download/latest-stable/composer.phar \
                -o "$composer_bin"
            chmod 0755 "$composer_bin"
        fi
    fi

    set_panel_permissions
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$PANEL_DIR/vendor"

    runuser -u "$PANEL_USER" -- test -w "$PANEL_DIR/vendor" \
        || die "o usuário ${PANEL_USER} não pode escrever em ${PANEL_DIR}/vendor"

    runuser -u "$PANEL_USER" -- env HOME="$PANEL_DIR" \
        "$FRANKENPHP_BINARY" php-cli "$composer_bin" \
        --working-dir="$PANEL_DIR" install --no-dev --no-interaction --prefer-dist --optimize-autoloader
}

create_initial_admin() {
    local email name output

    email="${PANEL_ADMIN_EMAIL:-}"

    if [[ -z "$email" ]]; then
        local short_host
        short_host="$(hostname -f 2>/dev/null || hostname 2>/dev/null || echo localhost)"
        short_host="${short_host%%.*}"
        email="admin@${short_host}"
    fi

    name="${PANEL_ADMIN_NAME:-Administrador}"

    if [[ -n "$(runuser -u "$PANEL_USER" -- env HOME="$PANEL_DIR" PANEL_DATA_DIR="$PANEL_DIR/data" \
        "$FRANKENPHP_BINARY" php-cli "$PANEL_DIR/bin/panel-cli.php" user:list)" ]]; then
        log "usuários já existentes: a conta administrativa foi preservada"
        return 0
    fi

    output="$(runuser -u "$PANEL_USER" -- env HOME="$PANEL_DIR" PANEL_DATA_DIR="$PANEL_DIR/data" \
        "$FRANKENPHP_BINARY" php-cli "$PANEL_DIR/bin/panel-cli.php" user:create \
        --email="$email" --name="$name" --role=admin)" || die "não foi possível criar a conta administrativa"

    printf '%s\n' "$output"

    ADMIN_EMAIL="$email"
    ADMIN_PASSWORD="$(printf '%s\n' "$output" | awk -F': ' '/^Senha gerada: / { print $2 }')"
}

# O banco e seus arquivos auxiliares ficam restritos ao usuário do painel.
#
# A permissão é aplicada em toda instalação — inclusive na atualização, em
# que a conta administrativa já existe e a criação dela é pulada: é
# exatamente na atualização que um banco criado com uma umask mais aberta
# precisa ser fechado.
restrict_data_permissions() {
    chmod 0600 "$PANEL_DIR/data"/panel.sqlite* 2>/dev/null || true
    chmod 0700 "$PANEL_DIR/data/env" 2>/dev/null || true
    chmod 0600 "$PANEL_DIR/data/env"/* 2>/dev/null || true
}

stop_panel_service() {
    # Uma reinstalação encontra a própria porta ocupada; parar o serviço do
    # painel antes da checagem mantém o instalador idempotente sem mascarar
    # conflitos com outros processos.
    systemctl stop tinypanel.service 2>/dev/null || true
}

port_in_use() {
    local port="$1"

    if command -v ss >/dev/null 2>&1; then
        ss -H -ltn "( sport = :${port} )" 2>/dev/null | grep -q . && return 0
    fi

    return 1
}

check_panel_port() {
    if port_in_use "$PANEL_PORT"; then
        die "porta ${PANEL_PORT} ocupada por outro processo; o instalador não substitui serviços existentes. Defina PANEL_PORT com outra porta."
    fi
}

report_tls_ports() {
    local port

    for port in 80 443; do
        if port_in_use "$port"; then
            warn "porta ${port} já está em uso: o perfil por IP continua ativo e nenhum proxy existente foi alterado. O perfil por domínio (TLS automático) exigirá essa porta livre."
        fi
    done
}

install_environment_file() {
    local env_file="$PANEL_CONFIG_DIR/env"

    install -m 0640 -o root -g "$PANEL_USER" /dev/null "$env_file"

    {
        printf 'PANEL_DIR=%s\n' "$PANEL_DIR"
        printf 'PANEL_CONFIG_DIR=%s\n' "$PANEL_CONFIG_DIR"
        printf 'PANEL_DATA_DIR=%s\n' "$PANEL_DIR/data"
        printf 'PANEL_PORT=%s\n' "$PANEL_PORT"
        printf 'SERVER_NAME=:%s\n' "$PANEL_PORT"
        printf 'SERVER_ROOT=%s\n' "$PANEL_DIR/public"
        printf 'XDG_DATA_HOME=%s\n' "$PANEL_STATE_DIR"
        printf 'XDG_CONFIG_HOME=%s\n' "$PANEL_STATE_DIR"
        printf 'PANEL_PROXY_CADDYFILE=%s\n' "$PANEL_CONFIG_DIR/proxy/Caddyfile"
        printf 'PANEL_PROXY_STORAGE=%s\n' "$PANEL_STATE_DIR/proxy"

        # O e-mail do ACME é opcional: sem ele o Caddy emite o certificado do
        # jeito mesmo, apenas sem avisos de expiração.
        if [ -n "${PANEL_ACME_EMAIL:-}" ]; then
            printf 'PANEL_ACME_EMAIL=%s\n' "$PANEL_ACME_EMAIL"
        fi
    } > "$env_file"

    chmod 0640 "$env_file"
    chown root:"$PANEL_USER" "$env_file"
}

install_config() {
    log "instalando configuração do serviço"

    install -m 0640 -o root -g "$PANEL_USER" \
        "$PANEL_DIR/config/Caddyfile" "$PANEL_CONFIG_DIR/Caddyfile"

    local service_file
    service_file="$(mktemp)"

    sed -e "s|/opt/tinypanel|${PANEL_DIR}|g" -e "s|/var/lib/tinypanel|${PANEL_STATE_DIR}|g" \
        "$PANEL_DIR/config/systemd/tinypanel.service" > "$service_file"

    install -m 0644 -o root -g root "$service_file" /etc/systemd/system/tinypanel.service
    rm -f "$service_file"

    install_environment_file
}

# O proxy gerenciado.
#
# É uma unidade própria, com o próprio Caddyfile e o próprio armazenamento de
# certificados. O serviço do painel e o proxy não compartilham processo nem
# arquivo de configuração.
install_proxy_service() {
    log "instalando o proxy gerenciado"

    local service_file
    service_file="$(mktemp)"

    sed -e "s|/opt/tinypanel|${PANEL_DIR}|g" -e "s|/var/lib/tinypanel|${PANEL_STATE_DIR}|g" \
        "$PANEL_DIR/config/systemd/tinypanel-proxy.service" > "$service_file"

    install -m 0644 -o root -g root "$service_file" /etc/systemd/system/tinypanel-proxy.service
    rm -f "$service_file"

    systemctl daemon-reload

    # O serviço padrão do pacote do Caddy escuta as portas 80 e 443 com a
    # configuração de fábrica. Ele só é desligado quando foi o próprio
    # instalador a trazer o Caddy: um Caddy que já estava no host é
    # preservado, e o painel apenas avisa do conflito.
    if [ "${CADDY_INSTALLED_BY_PANEL:-0}" = "1" ]; then
        systemctl disable --now caddy.service >/dev/null 2>&1 || true
    fi

    # A configuração inicial é escrita pelo próprio painel, para que o
    # arquivo nasça no mesmo formato que o painel reescreve a cada publicação.
    runuser -u "$PANEL_USER" -- env HOME="$PANEL_DIR" \
        PANEL_CONFIG_DIR="$PANEL_CONFIG_DIR" PANEL_DATA_DIR="$PANEL_DIR/data" \
        "$FRANKENPHP_BINARY" php-cli "$PANEL_DIR/bin/panel-cli.php" proxy:init >/dev/null \
        || warn "não foi possível escrever a configuração inicial do proxy gerenciado"

    systemctl enable tinypanel-proxy.service >/dev/null 2>&1 \
        || warn "não foi possível habilitar o proxy gerenciado"

    # Um serviço já em execução precisa ser reiniciado: o `start` de um
    # serviço ativo não recarrega a configuração nova.
    if systemctl is-active --quiet tinypanel-proxy.service; then
        if ! systemctl restart tinypanel-proxy.service >/dev/null 2>&1; then
            warn "não foi possível reiniciar o proxy gerenciado"
        fi
    elif ! systemctl start tinypanel-proxy.service >/dev/null 2>&1; then
        warn "o proxy gerenciado não subiu: as portas 80 e 443 podem estar ocupadas por outro serviço"
    fi
}

install_wrapper() {
    log "instalando wrapper privilegiado"

    install -m 0750 -o root -g root \
        "$PANEL_DIR/bin/panel-wrapper.sh" /usr/local/bin/panel-wrapper

    # O `!use_pty` desliga o pseudo-terminal do sudo para este comando: as
    # variáveis da aplicação chegam pela entrada padrão e precisam passar sem
    # eco, sem modo de linha e sem alteração de bytes.
    {
        printf '%s\n' "Defaults!/usr/local/bin/panel-wrapper !use_pty"
        printf '%s\n' "${PANEL_USER} ALL=(root) NOPASSWD: /usr/local/bin/panel-wrapper *"
    } > /etc/sudoers.d/panel-wrapper

    chmod 0440 /etc/sudoers.d/panel-wrapper
    visudo -cf /etc/sudoers.d/panel-wrapper >/dev/null \
        || die "a configuração de sudoers é inválida"
}

configure_firewall() {
    if ! command -v ufw >/dev/null 2>&1; then
        return 0
    fi

    if ufw status 2>/dev/null | grep -q '^Status: active'; then
        if ufw allow "${PANEL_PORT}/tcp" >/dev/null 2>&1; then
            log "UFW: porta ${PANEL_PORT}/tcp liberada"
        else
            warn "não foi possível liberar a porta ${PANEL_PORT}/tcp no UFW"
        fi

        # As portas do proxy: elas são liberadas para que o perfil por domínio
        # funcione. Um proxy já instalado no host continua com as suas
        # próprias regras — o painel não as altera.
        local port

        for port in 80 443; do
            if ufw allow "${port}/tcp" >/dev/null 2>&1; then
                log "UFW: porta ${port}/tcp liberada para o proxy"
            else
                warn "não foi possível liberar a porta ${port}/tcp no UFW"
            fi
        done
    else
        warn "UFW inativo: a porta ${PANEL_PORT}/tcp permanece bloqueada até a ativação do firewall"
    fi
}

detect_public_ip() {
    local ip=""

    ip="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i = 1; i <= NF; i++) if ($i == "src") { print $(i + 1); exit }}')" || true

    printf '%s\n' "$ip"
}

detect_local_addresses() {
    ip -4 -o addr show scope global 2>/dev/null \
        | awk '{ split($4, address, "/"); print address[1] }' \
        | sort -u
}

wait_for_panel() {
    local url="http://127.0.0.1:${PANEL_PORT}/health"
    local attempts=30

    while (( attempts > 0 )); do
        if curl -fsS --max-time 2 "$url" >/dev/null 2>&1; then
            return 0
        fi

        sleep 1
        attempts=$(( attempts - 1 ))
    done

    printf 'Erro: o painel não respondeu em %s.\n' "$url" >&2
    systemctl --no-pager --lines=80 status tinypanel.service >&2 || true
    journalctl -u tinypanel.service -n 80 --no-pager >&2 || true

    return 1
}

main() {
    require_root
    validate_port
    detect_os

    install_packages
    install_docker
    install_caddy
    ensure_user
    ensure_directories
    ensure_secret_key
    download_panel
    load_runtime_lock
    set_panel_permissions
    download_frankenphp
    install_composer_dependencies
    create_initial_admin
    restrict_data_permissions
    stop_panel_service
    check_panel_port
    report_tls_ports
    install_config
    install_wrapper
    install_proxy_service
    configure_firewall

    systemctl daemon-reload
    systemctl enable tinypanel.service >/dev/null 2>&1 || true

    # O serviço é reiniciado, e não apenas habilitado: sem o reinício, o
    # painel continuaria servindo em memória o código antigo, e a
    # atualização ficaria só no disco.
    systemctl restart tinypanel.service
    wait_for_panel

    local public_ip local_addresses
    public_ip="$(detect_public_ip)"
    local_addresses="$(detect_local_addresses)"

    printf '\n'
    log "TinyPanel instalado em ${PANEL_DIR}"
    printf 'Perfil de exposição: IP (sem TLS) — porta %s\n' "$PANEL_PORT"
    printf 'Acesso local:   http://127.0.0.1:%s\n' "$PANEL_PORT"

    if [[ -n "$public_ip" ]]; then
        printf 'Acesso público: http://%s:%s\n' "$public_ip" "$PANEL_PORT"
    fi

    if [[ -n "$local_addresses" ]]; then
        printf 'Endereços locais: %s\n' "$(printf '%s' "$local_addresses" | paste -sd, -)"
    fi

    if [[ -n "${ADMIN_EMAIL:-}" ]]; then
        printf '\n'
        printf 'Acesso administrativo:\n'
        printf '  E-mail: %s\n' "$ADMIN_EMAIL"

        if [[ -n "${ADMIN_PASSWORD:-}" ]]; then
            printf '  Senha:  %s\n' "$ADMIN_PASSWORD"
            printf '  (exibida uma única vez — troque-a no primeiro acesso)\n'
        fi
    fi

    printf '\n'
    warn "o acesso por IP trafega em texto claro; o painel sugere restringir a origem ao seu IP"
    printf 'Para publicar em um domínio com TLS, cadastre o domínio em "Domínios → Domínios personalizados".\n'
}

main "$@"

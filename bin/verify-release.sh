#!/usr/bin/env bash
#
# verify-release.sh — verificador de release do TinyPanel.
#
# O que este script verifica
# --------------------------
# Código-fonte (o contrato de docs/release.md, seção "Validação local"):
#   1. Versão do PHP: exige PHP 8.6 ou superior na série 8.x. Versão fora do
#      suporte aborta o script, a menos que PANEL_ALLOW_UNSUPPORTED_PHP=1
#      (ou PANEL_RELEASE_ALLOW_UNSUPPORTED_PHP=1) esteja no ambiente — nesse
#      caso o PHP é aceito com aviso, e o resultado NÃO vale para release.
#   2. Sintaxe de todos os arquivos PHP (`php -l`).
#   3. Sintaxe de todos os scripts Shell (`bash -n`).
#   4. Manifesto Composer: JSON válido, PSR-4 `Panel\` → `src/`, `php ^8.6` e
#      extensões obrigatórias declaradas; `composer validate` e
#      `composer audit` rodam quando o Composer está instalado.
#   5. Suítes de teste existentes (`tests/*.php`) e `bin/verify-phase1.php`.
#   6. `visudo -cf` na configuração instalada, quando `visudo` e o arquivo
#      existirem no host.
#
# Artefato (o que precisa estar correto antes de publicar):
#   7. O tarball existe e o `SHA256SUMS` confere com ele.
#   8. O conteúdo é o esperado: `VERSION`, a tag, o manifesto interno com os
#      checksums de cada arquivo e o código do painel (incluindo os
#      gabaritos de `config/` que o instalador consome).
#   9. Não há arquivos proibidos (segredos, chaves, dumps de banco,
#      credenciais) nem segredos no conteúdo do tarball.
#  10. O instalador aceitaria o artefato: nome, formato do `SHA256SUMS`,
#      integridade do tarball, diretório único de raiz (o instalador extrai
#      com `--strip-components=1`) e presença de `composer.json` e dos
#      arquivos que o instalador usa depois de extrair.
#
# Uso
# ---
#   bash bin/verify-release.sh [caminho-do-tarball] [--skip-tests] [--skip-source]
#
# Sem argumentos, o verificador procura `dist/tinypanel-<tag>.tar.gz`, onde a
# tag vem do arquivo `VERSION`.
#
# Sai com código 0 quando tudo passa e com código diferente de zero quando
# qualquer item falha.

set -Eeuo pipefail

readonly ROOT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"

declare -a FAILURES=()
declare -a WARNINGS=()
declare CHECKS=0

# ------------------------------------------------------------------ saída

section() {
    printf '\n%s\n' "$1"
}

pass() {
    CHECKS=$((CHECKS + 1))
    printf '  ok    %s\n' "$1"
}

fail() {
    CHECKS=$((CHECKS + 1))
    FAILURES+=("$1")
    printf '  FALHA %s — %s\n' "$1" "${2:-sem detalhes}"
}

warn() {
    WARNINGS+=("$1")
    printf '  aviso %s — %s\n' "$1" "${2:-}"
}

die() {
    printf 'Erro: %s\n' "$*" >&2
    exit 1
}

require_cmd() {
    command -v "$1" >/dev/null 2>&1 || die "comando necessário não encontrado: $1"
}

sha256_of() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | awk '{print $1}'
    elif command -v shasum >/dev/null 2>&1; then
        shasum -a 256 "$1" | awk '{print $1}'
    else
        die "nenhum utilitário de SHA-256 disponível (sha256sum ou shasum)"
    fi
}

# ---------------------------------------------------------------- opções

declare artifact_argument=""
declare skip_tests=0
declare skip_source=0

while [[ $# -gt 0 ]]; do
    case "$1" in
        --skip-tests) skip_tests=1; shift ;;
        --skip-source) skip_source=1; shift ;;
        -h|--help)
            sed -n '3,40p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        -*)
            die "opção desconhecida: $1"
            ;;
        *)
            [[ -z "$artifact_argument" ]] || die "apenas um artefato pode ser informado"
            artifact_argument="$1"
            shift
            ;;
    esac
done

cd "$ROOT_DIR"

require_cmd tar
require_cmd awk
require_cmd find
require_cmd sed
require_cmd grep

# -------------------------------------------------------------- versão

[[ -f VERSION ]] || die "arquivo VERSION não encontrado em ${ROOT_DIR}"
version="$(tr -d '[:space:]' < VERSION)"
[[ -n "$version" ]] || die "arquivo VERSION está vazio"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] \
    || die "VERSION inválido: '${version}' (esperado MAJOR.MINOR.PATCH)"

expected_tag="v${version}"

# -------------------------------------------------------------- runtime

PHP_BIN="${PHP_BIN:-}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"

if [[ -z "$PHP_BIN" ]]; then
    if [[ -x /usr/local/bin/tinypanel-frankenphp ]]; then
        PHP_BIN="/usr/local/bin/tinypanel-frankenphp"
    elif command -v php >/dev/null 2>&1; then
        PHP_BIN="php"
    else
        die "PHP não encontrado; defina PHP_BIN"
    fi
fi

command -v "$PHP_BIN" >/dev/null 2>&1 || die "PHP não encontrado: ${PHP_BIN}"

php_run() {
    if [[ "$PHP_BIN" == *frankenphp* ]]; then
        "$PHP_BIN" php-cli "$@"
    else
        "$PHP_BIN" "$@"
    fi
}

# O escape é o mesmo aceito por src/bootstrap.php e por bin/verify-phase1.php.
allow_unsupported_php=0
for variable in PANEL_ALLOW_UNSUPPORTED_PHP PANEL_RELEASE_ALLOW_UNSUPPORTED_PHP; do
    case "${!variable:-}" in
        1|true) allow_unsupported_php=1 ;;
    esac
done

php_version="$(php_run -r 'printf("%d.%d.%d", PHP_MAJOR_VERSION, PHP_MINOR_VERSION, PHP_RELEASE_VERSION);')"

# ------------------------------------------------------------ artefato

declare -a REQUIRED_ENTRIES=(
    VERSION
    composer.json
    src/bootstrap.php
    src/autoload.php
    src/System/Application.php
    public/index.php
    config/Caddyfile
    config/systemd/tinypanel.service
    config/systemd/tinypanel-proxy.service
    bin/panel-cli.php
    bin/panel-wrapper.sh
    deploy/install.sh
    deploy/runtime.lock
)

declare -a FORBIDDEN_PATTERNS=(
    '.env'
    '.env.*'
    '*.key'
    '*.pem'
    '*.pfx'
    '*.p12'
    '*.sqlite'
    '*.sqlite-wal'
    '*.sqlite-shm'
    '*.db'
    '*.sql'
    '*.dump'
    '*.rdb'
    'id_rsa'
    'id_dsa'
    'id_ecdsa'
    'id_ed25519'
    '*.bak'
    '*.orig'
    '*.rej'
    '*~'
)

declare -a FORBIDDEN_DIRS=(
    'vendor'
    'node_modules'
    '.git'
    'data'
    'prints'
)

declare -a SECRET_PATTERNS=(
    '-----BEGIN [A-Z ]*PRIVATE KEY-----'
    'AKIA[0-9A-Z]{16}'
    'ghp_[A-Za-z0-9]{30,}'
    'xox[baprs]-[A-Za-z0-9-]{10,}'
    '(PANEL_ADMIN_PASSWORD|PANEL_ENCRYPTION_KEY|AWS_SECRET_ACCESS_KEY|MYSQL_ROOT_PASSWORD|DB_PASSWORD|REDIS_PASSWORD)=[^$"'\''[:space:]][^[:space:]]{4,}'
)

work_dir="$(mktemp -d)" || die "não foi possível criar o diretório temporário"
trap 'rm -rf -- "$work_dir"' EXIT

extract_dir="${work_dir}/extracted"

# =========================================================== código-fonte

if [[ "$skip_source" -eq 0 ]]; then
    section "Validação local — código-fonte"

    if php_run -r 'exit(PHP_VERSION_ID >= 80600 && PHP_VERSION_ID < 90000 ? 0 : 1);'; then
        pass "PHP ${php_version} (8.6+ na série 8.x)"
    elif [[ "$allow_unsupported_php" -eq 1 ]]; then
        warn "PHP ${php_version} está fora do suporte" \
            "escape PANEL_ALLOW_UNSUPPORTED_PHP=1 ativo: este resultado NÃO é válido para release"
    else
        fail "PHP ${php_version} está fora do suporte" \
            "esperado 8.6 ou superior na série 8.x; para teste local use PANEL_ALLOW_UNSUPPORTED_PHP=1"
    fi

    syntax_failures=0
    php_file_count=0
    while IFS= read -r -d '' file; do
        php_file_count=$((php_file_count + 1))
        if ! php_run -l "$file" >/dev/null 2>&1; then
            printf '  FALHA sintaxe PHP inválida: %s\n' "$file"
            syntax_failures=$((syntax_failures + 1))
        fi
    done < <(find src bin tests config public -type f -name '*.php' -print0 2>/dev/null)

    if [[ "$syntax_failures" -eq 0 ]]; then
        pass "sintaxe PHP (php -l em ${php_file_count} arquivos)"
    else
        fail "sintaxe PHP (php -l em ${php_file_count} arquivos)" \
            "${syntax_failures} arquivo(s) com sintaxe inválida"
    fi

    shell_failures=0
    shell_file_count=0
    while IFS= read -r -d '' file; do
        shell_file_count=$((shell_file_count + 1))
        if ! bash -n "$file" 2>/dev/null; then
            printf '  FALHA sintaxe Shell inválida: %s\n' "$file"
            shell_failures=$((shell_failures + 1))
        fi
    done < <(find bin deploy -type f -name '*.sh' -print0 2>/dev/null)

    if [[ "$shell_failures" -eq 0 ]]; then
        pass "sintaxe Shell (bash -n em ${shell_file_count} scripts)"
    else
        fail "sintaxe Shell (bash -n em ${shell_file_count} scripts)" \
            "${shell_failures} script(s) com sintaxe inválida"
    fi

    manifest_check="${work_dir}/composer-check.php"
    cat > "$manifest_check" <<'PHP_MANIFEST_CHECK'
<?php

declare(strict_types=1);

$path = $argv[1] ?? '';
$raw = is_file($path) ? (string) file_get_contents($path) : '';
$data = json_decode($raw, true);

if (!is_array($data)) {
    fwrite(STDERR, "composer.json ausente ou não é um JSON válido\n");
    exit(1);
}

$errors = [];

if (($data['name'] ?? '') !== 'edsongalvao/tinypanel') {
    $errors[] = 'name';
}

if (($data['autoload']['psr-4']['Panel\\'] ?? '') !== 'src/') {
    $errors[] = 'psr-4';
}

if (($data['require']['php'] ?? '') !== '^8.6') {
    $errors[] = 'require.php';
}

foreach (['ext-curl', 'ext-json', 'ext-mbstring', 'ext-openssl', 'ext-pdo', 'ext-pdo_sqlite'] as $extension) {
    if (!isset($data['require'][$extension])) {
        $errors[] = $extension;
    }
}

if ($errors !== []) {
    fwrite(STDERR, 'manifesto inconsistente: ' . implode(', ', $errors) . "\n");
    exit(1);
}

echo "ok\n";
PHP_MANIFEST_CHECK

    if manifest_output="$(php_run "$manifest_check" "${ROOT_DIR}/composer.json" 2>&1)"; then
        pass "manifesto Composer (name, PSR-4, php ^8.6 e extensões obrigatórias)"
    else
        fail "manifesto Composer (name, PSR-4, php ^8.6 e extensões obrigatórias)" \
            "$(printf '%s' "$manifest_output" | tr '\n' ' ')"
    fi

    if command -v "$COMPOSER_BIN" >/dev/null 2>&1; then
        # O Composer do host pode ser um phar (executado pelo PHP) ou um
        # launcher de shell (que já encontra o próprio PHP).
        composer_is_php=0
        if [[ "$COMPOSER_BIN" == *.phar ]]; then
            composer_is_php=1
        elif head -c 5 "$COMPOSER_BIN" 2>/dev/null | grep -q '<?php'; then
            composer_is_php=1
        fi

        if [[ "$composer_is_php" -eq 1 ]]; then
            composer_run() { php_run "$COMPOSER_BIN" "$@"; }
        else
            composer_run() { "$COMPOSER_BIN" "$@"; }
        fi

        if composer_output="$(composer_run validate --no-check-publish --no-interaction 2>&1)"; then
            pass "composer validate"
        else
            fail "composer validate" "$(printf '%s' "$composer_output" | tail -n 3 | tr '\n' ' ')"
        fi

        if [[ -f "${ROOT_DIR}/composer.lock" ]]; then
            if composer_output="$(composer_run audit --no-interaction 2>&1)"; then
                pass "composer audit"
            else
                fail "composer audit" "$(printf '%s' "$composer_output" | tail -n 3 | tr '\n' ' ')"
            fi
        else
            warn "composer audit" \
                "sem composer.lock no repositório: não há pacotes instalados para auditar"
        fi
    else
        warn "composer validate e composer audit" \
            "Composer não instalado neste host; a validação do manifesto foi feita pelo próprio verificador"
    fi

    if [[ "$skip_tests" -eq 1 ]]; then
        warn "suítes de teste" "puladas por --skip-tests"
    else
        suite_failures=0
        suite_count=0

        for suite in tests/*.php; do
            [[ -f "$suite" ]] || continue
            suite_count=$((suite_count + 1))
            suite_output="${work_dir}/$(basename "$suite").out"

            if php_run "$suite" >"$suite_output" 2>&1; then
                summary="$(grep -Eo '[0-9]+ verificações.*' "$suite_output" | tail -n 1 || true)"
                pass "${suite} ${summary:+— ${summary}}"
            else
                suite_failures=$((suite_failures + 1))
                printf '  FALHA %s — a suíte falhou\n' "$suite"
                tail -n 5 "$suite_output" | sed 's/^/         /'
            fi
        done

        if [[ "$suite_failures" -eq 0 ]]; then
            pass "suítes de teste (${suite_count} suítes em tests/)"
        else
            fail "suítes de teste (${suite_count} suítes em tests/)" \
                "${suite_failures} suíte(s) falharam"
        fi

        if [[ -f bin/verify-phase1.php ]]; then
            phase_output="${work_dir}/verify-phase1.out"

            if php_run bin/verify-phase1.php >"$phase_output" 2>&1; then
                summary="$(grep -Eo '[0-9]+ verificações.*' "$phase_output" | tail -n 1 || true)"
                pass "bin/verify-phase1.php ${summary:+— ${summary}}"
            else
                fail "bin/verify-phase1.php" \
                    "$(tail -n 3 "$phase_output" | tr '\n' ' ')"
            fi
        else
            fail "bin/verify-phase1.php" "verificador ausente"
        fi
    fi

    sudoers_file="${PANEL_SUDOERS_FILE:-/etc/sudoers.d/panel-wrapper}"

    if command -v visudo >/dev/null 2>&1 && [[ -f "$sudoers_file" ]]; then
        if visudo -cf "$sudoers_file" >/dev/null 2>&1; then
            pass "visudo -cf ${sudoers_file}"
        else
            fail "visudo -cf ${sudoers_file}" "a configuração de sudoers é inválida"
        fi
    else
        warn "visudo -cf ${sudoers_file}" \
            "requer Linux com o sudoers do painel instalado; a validação local não o simula"
    fi
fi

# ============================================================== artefato

section "Validação do artefato de release"

if [[ -n "$artifact_argument" ]]; then
    artifact_path="$(cd -- "$(dirname -- "$artifact_argument")" && pwd)/$(basename -- "$artifact_argument")"
else
    artifact_path="${ROOT_DIR}/dist/tinypanel-${expected_tag}.tar.gz"
fi

if [[ ! -f "$artifact_path" ]]; then
    fail "artefato ${artifact_path}" "arquivo não encontrado; gere-o com bin/build-release.sh"
else
    pass "artefato ${artifact_path}"

    artifact_dir="$(dirname -- "$artifact_path")"
    sums_path="${artifact_dir}/SHA256SUMS"

    artifact_name="$(basename -- "$artifact_path")"

    # O instalador baixa o artefato pelo nome tinypanel-<ref>.tar.gz e procura a
    # entrada correspondente no SHA256SUMS com awk -v name=... '$2 == name'.
    if [[ "$artifact_name" =~ ^tinypanel-v[0-9]+\.[0-9]+\.[0-9]+\.tar\.gz$ ]]; then
        pass "nome do artefato no formato que o instalador procura (${artifact_name})"
    else
        fail "nome do artefato no formato que o instalador procura (${artifact_name})" \
            "esperado tinypanel-vMAJOR.MINOR.PATCH.tar.gz"
    fi

    if [[ ! -f "$sums_path" ]]; then
        fail "SHA256SUMS ao lado do artefato" "arquivo não encontrado: ${sums_path}"
    else
        expected_checksum="$(awk -v name="$artifact_name" '$2 == name { print $1; found = 1 } END { if (!found) exit 1 }' "$sums_path" 2>/dev/null)" \
            || expected_checksum=""

        if [[ -z "$expected_checksum" ]]; then
            fail "SHA256SUMS contém a entrada do artefato" \
                "nenhuma linha com '${artifact_name}' em ${sums_path}; o instalador procura a linha com o nome exato no segundo campo (modo binário, com '*' antes do nome, também não serve)"
        elif [[ ! "$expected_checksum" =~ ^[0-9a-f]{64}$ ]]; then
            fail "SHA256SUMS contém a entrada do artefato" \
                "checksum em formato inválido: ${expected_checksum}"
        else
            actual_checksum="$(sha256_of "$artifact_path")"

            if [[ "$actual_checksum" == "$expected_checksum" ]]; then
                pass "SHA256SUMS confere com o tarball (${actual_checksum})"
            else
                fail "SHA256SUMS confere com o tarball" \
                    "esperado ${expected_checksum}, obtido ${actual_checksum}"
            fi
        fi
    fi

    if tar -tzf "$artifact_path" >/dev/null 2>&1; then
        pass "tarball legível (tar -tzf)"
    else
        fail "tarball legível (tar -tzf)" "o instalador aborta ao extrair um arquivo inválido"
    fi

    top_level_entries="$(tar -tzf "$artifact_path" 2>/dev/null \
        | awk -F/ 'NF > 0 && $1 != "" { print $1 }' \
        | LC_ALL=C sort -u || true)"

    top_level_count="$(printf '%s\n' "$top_level_entries" | grep -c . || true)"

    if [[ "$top_level_count" -eq 1 ]]; then
        pass "diretório único de raiz (${top_level_entries}) — compatível com --strip-components=1"
    else
        fail "diretório único de raiz" \
            "o instalador extrai com --strip-components=1; esperado 1 diretório de raiz, encontrado ${top_level_count}"
    fi

    mkdir -p "$extract_dir"

    if tar -xzf "$artifact_path" -C "$extract_dir" --strip-components=1 2>/dev/null; then
        pass "extração com --strip-components=1 (como o instalador faz)"

        if [[ -f "${extract_dir}/composer.json" ]]; then
            pass "composer.json na raiz do artefato extraído (exigência do instalador)"
        else
            fail "composer.json na raiz do artefato extraído" \
                "o instalador aborta quando o artefato não contém composer.json"
        fi

        missing_entries=()
        for entry in "${REQUIRED_ENTRIES[@]}"; do
            [[ -e "${extract_dir}/${entry}" ]] || missing_entries+=("$entry")
        done

        if [[ "${#missing_entries[@]}" -eq 0 ]]; then
            pass "conteúdo esperado do painel (${#REQUIRED_ENTRIES[@]} entradas conferidas)"
        else
            fail "conteúdo esperado do painel" \
                "ausentes: $(printf '%s' "${missing_entries[*]}")"
        fi

        extracted_version="$(tr -d '[:space:]' < "${extract_dir}/VERSION" 2>/dev/null || printf '')"

        if [[ "$extracted_version" == "$version" ]]; then
            pass "VERSION dentro do artefato (${extracted_version})"
        else
            fail "VERSION dentro do artefato" \
                "esperado '${version}', encontrado '${extracted_version}'"
        fi

        manifest_internal="${extract_dir}/RELEASE-MANIFEST.txt"

        if [[ ! -f "$manifest_internal" ]]; then
            fail "manifesto interno do artefato (RELEASE-MANIFEST.txt)" "arquivo não encontrado"
        else
            manifest_tag="$(sed -n 's/^tag:[[:space:]]*//p' "$manifest_internal" | head -n 1 || true)"
            manifest_version="$(sed -n 's/^version:[[:space:]]*//p' "$manifest_internal" | head -n 1 || true)"

            if [[ "$manifest_tag" == "$expected_tag" ]]; then
                pass "tag gravada dentro do artefato (${manifest_tag})"
            else
                fail "tag gravada dentro do artefato" \
                    "esperado '${expected_tag}', encontrado '${manifest_tag}'"
            fi

            if [[ "$manifest_version" == "$version" ]]; then
                pass "versão gravada dentro do artefato (${manifest_version})"
            else
                fail "versão gravada dentro do artefato" \
                    "esperado '${version}', encontrado '${manifest_version}'"
            fi

            manifest_failures=0
            manifest_entries=0

            while IFS= read -r line; do
                [[ -n "$line" ]] || continue
                manifest_entries=$((manifest_entries + 1))
                expected_hash="$(printf '%s' "$line" | awk '{print $1}')"
                file_name="$(printf '%s' "$line" | awk '{print $2}')"

                if [[ ! -f "${extract_dir}/${file_name}" ]]; then
                    printf '  FALHA manifesto interno: %s não existe no artefato\n' "$file_name"
                    manifest_failures=$((manifest_failures + 1))
                    continue
                fi

                real_hash="$(sha256_of "${extract_dir}/${file_name}")"

                if [[ "$real_hash" != "$expected_hash" ]]; then
                    printf '  FALHA manifesto interno: %s não confere\n' "$file_name"
                    manifest_failures=$((manifest_failures + 1))
                fi
            done < <(sed -n '/^---$/,$p' "$manifest_internal" | tail -n +2)

            if [[ "$manifest_failures" -eq 0 ]]; then
                pass "checksums internos do artefato (${manifest_entries} arquivos conferidos)"
            else
                fail "checksums internos do artefato" \
                    "${manifest_failures} arquivo(s) não conferem com o manifesto"
            fi
        fi

        declare -a find_args=()
        first=1

        for pattern in "${FORBIDDEN_PATTERNS[@]}"; do
            if [[ "$first" -eq 1 ]]; then
                find_args+=(\( -name "$pattern")
            else
                find_args+=(-o -name "$pattern")
            fi
            first=0
        done

        for directory in "${FORBIDDEN_DIRS[@]}"; do
            find_args+=(-o -type d -name "$directory")
        done

        find_args+=(\))

        offenders="$(cd "$extract_dir" && find . "${find_args[@]}" -print 2>/dev/null | sed 's|^\./||' | LC_ALL=C sort)"

        if [[ -z "$offenders" ]]; then
            pass "nenhum arquivo proibido no artefato (segredos, chaves, dumps ou artefatos de build)"
        else
            fail "nenhum arquivo proibido no artefato" \
                "encontrados: $(printf '%s' "$offenders" | tr '\n' ' ')"
        fi

        # Cada padrão vai em um -e: um padrão que começa com "-" seria
        # interpretado como opção pelo grep. O -E habilita a alternância.
        secret_grep_args=(-E)
        for pattern in "${SECRET_PATTERNS[@]}"; do
            secret_grep_args+=(-e "$pattern")
        done

        secret_hits="$(cd "$extract_dir" && grep -rIl "${secret_grep_args[@]}" . 2>/dev/null | sed 's|^\./||' | LC_ALL=C sort || true)"

        if [[ -z "$secret_hits" ]]; then
            pass "nenhum segredo no conteúdo do artefato"
        else
            fail "nenhum segredo no conteúdo do artefato" \
                "encontrados em: $(printf '%s' "$secret_hits" | tr '\n' ' ')"
        fi
    else
        fail "extração com --strip-components=1 (como o instalador faz)" \
            "o instalador aborta quando não consegue extrair o arquivo"
    fi
fi

# =============================================================== resumo

section "Resultado"

printf '%d verificações, %d falhas, %d avisos\n' "$CHECKS" "${#FAILURES[@]}" "${#WARNINGS[@]}"

if [[ "${#FAILURES[@]}" -gt 0 ]]; then
    printf '\nVerificação de release REPROVADA:\n'
    for failure in "${FAILURES[@]}"; do
        printf '  - %s\n' "$failure"
    done
    exit 1
fi

if [[ "$allow_unsupported_php" -eq 1 ]]; then
    printf '\nAviso: o escape PANEL_ALLOW_UNSUPPORTED_PHP=1 estava ativo — este resultado NÃO é válido para release.\n'
fi

printf '\nVerificação de release aprovada.\n'
exit 0

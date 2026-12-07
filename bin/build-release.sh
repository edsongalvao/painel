#!/usr/bin/env bash
#
# build-release.sh — gera o artefato de release do TinyPanel.
#
# O que este script faz
# ---------------------
# 1. Lê a versão do arquivo `VERSION` (sem barra final) e deriva a tag
#    `vMAJOR.MINOR.PATCH`. A tag informada na linha de comando precisa ser
#    igual à derivada: o arquivo `VERSION` governa a tag, e divergência
#    aborta o build.
# 2. Confere a tag no Git. Se a tag existe, o `VERSION` dentro dela precisa
#    bater com o `VERSION` do repositório e o artefato é montado a partir da
#    árvore da tag (é o conteúdo que será publicado). Se a tag ainda não
#    existe, o build só prossegue com `--allow-untagged`: nesse modo de
#    ensaio o artefato sai da árvore de trabalho e fica marcado como não
#    publicável.
# 3. Monta `tinypanel-<tag>/` com o conteúdo distribuível do painel:
#    `VERSION`, `composer.json`, `README.md`, `src/`, `public/`, `config/`,
#    `bin/` e `deploy/` — exatamente o que o instalador consome, incluindo
#    os gabaritos de `config/` (Caddyfile e unidades systemd).
# 4. Grava `RELEASE-MANIFEST.txt` na raiz do artefato com a tag, a versão, o
#    commit de origem e o SHA-256 de cada arquivo, para que o conteúdo do
#    tarball seja conferível de dentro dele.
# 5. Empacota em `<saida>/tinypanel-<tag>.tar.gz` com um único diretório de
#    raiz — o instalador extrai com `--strip-components=1` — e escreve
#    `<saida>/SHA256SUMS` com o checksum do tarball, no formato que o
#    instalador valida (`<hash>  <nome-do-arquivo>`).
#
# Uso
# ---
#   bash bin/build-release.sh [vX.Y.Z] [--output-dir DIR] [--allow-untagged]
#
# Saída padrão
# ------------
#   dist/tinypanel-v0.1.0.tar.gz
#   dist/SHA256SUMS
#
# O diretório de saída precisa estar ignorado pelo Git; o script se recusa a
# escrever dentro do repositório em um diretório rastreado.

set -Eeuo pipefail

readonly ROOT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
readonly MANIFEST_NAME="RELEASE-MANIFEST.txt"

# Conteúdo distribuível do painel. A ordem não importa para o instalador;
# a lista é explícita para que nada entre no artefato por acidente.
readonly CONTENT_PATHS=(
    VERSION
    composer.json
    README.md
    src
    public
    config
    bin
    deploy
)

die() {
    printf 'Erro: %s\n' "$*" >&2
    exit 1
}

log() {
    printf '%s\n' "$*"
}

require_cmd() {
    command -v "$1" >/dev/null 2>&1 || die "comando necessário não encontrado: $1"
}

# Checksum SHA-256 de um arquivo. `sha256sum` é o mesmo comando que o
# instalador usa; `shasum` cobre sistemas sem coreutils.
sha256_of() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | awk '{print $1}'
    elif command -v shasum >/dev/null 2>&1; then
        shasum -a 256 "$1" | awk '{print $1}'
    else
        die "nenhum utilitário de SHA-256 disponível (sha256sum ou shasum)"
    fi
}

usage() {
    sed -n '3,38p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

# ---------------------------------------------------------------- argumentos

declare tag_argument=""
declare output_dir="${ROOT_DIR}/dist"
declare allow_untagged=0

while [[ $# -gt 0 ]]; do
    case "$1" in
        --output-dir)
            [[ $# -ge 2 ]] || die "--output-dir exige um diretório"
            output_dir="$2"
            shift 2
            ;;
        --output-dir=*)
            output_dir="${1#*=}"
            shift
            ;;
        --allow-untagged)
            allow_untagged=1
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        -*)
            die "opção desconhecida: $1"
            ;;
        *)
            [[ -z "$tag_argument" ]] || die "apenas uma tag pode ser informada"
            tag_argument="$1"
            shift
            ;;
    esac
done

# ------------------------------------------------------------------- versão

require_cmd git
require_cmd tar
require_cmd awk
require_cmd sed

cd "$ROOT_DIR"

[[ -f VERSION ]] || die "arquivo VERSION não encontrado em ${ROOT_DIR}"
version="$(tr -d '[:space:]' < VERSION)"
[[ -n "$version" ]] || die "arquivo VERSION está vazio"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] \
    || die "VERSION inválido: '${version}' (esperado MAJOR.MINOR.PATCH)"

tag="v${version}"

if [[ -n "$tag_argument" ]]; then
    [[ "$tag_argument" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] \
        || die "tag inválida: '${tag_argument}' (esperado vMAJOR.MINOR.PATCH)"
    [[ "$tag_argument" == "$tag" ]] \
        || die "a tag informada (${tag_argument}) não corresponde ao VERSION (${version}); a tag é governada pelo arquivo VERSION"
fi

log "Versão: ${version} (tag ${tag})"

# --------------------------------------------------------------------- git

git rev-parse --is-inside-work-tree >/dev/null 2>&1 \
    || die "o diretório atual não é um repositório Git: ${ROOT_DIR}"

source_mode="git-tag"
commit=""

if git rev-parse --verify --quiet "refs/tags/${tag}^{commit}" >/dev/null 2>&1; then
    commit="$(git rev-parse --verify "refs/tags/${tag}^{commit}")"
    tag_version="$(git show "${tag}:VERSION" 2>/dev/null | tr -d '[:space:]' || true)"

    [[ -n "$tag_version" ]] \
        || die "a tag ${tag} não contém o arquivo VERSION"
    [[ "$tag_version" == "$version" ]] \
        || die "a tag ${tag} aponta para um VERSION '${tag_version}' diferente do VERSION do repositório ('${version}')"

    log "Origem: tag ${tag} (commit ${commit})"
else
    [[ "$allow_untagged" -eq 1 ]] \
        || die "a tag ${tag} ainda não existe no repositório; crie e envie a tag antes de gerar o artefato, ou use --allow-untagged para um ensaio local"

    source_mode="worktree"
    commit="$(git rev-parse --verify HEAD 2>/dev/null || echo 'desconhecido')"
    log "Origem: árvore de trabalho (ensaio — a tag ${tag} ainda não existe)"
fi

# --------------------------------------------------------- diretório de saída

mkdir -p "$output_dir" || die "não foi possível criar o diretório de saída: ${output_dir}"
output_dir="$(cd -- "$output_dir" && pwd)"

case "$output_dir" in
    "${ROOT_DIR}"/*)
        if ! git check-ignore --quiet -- "$output_dir" 2>/dev/null; then
            die "o diretório de saída '${output_dir}' está dentro do repositório e não é ignorado pelo Git; adicione-o ao .gitignore ou use um diretório fora do repositório para não commitar artefatos"
        fi
        ;;
esac

staging_dir="$(mktemp -d)" || die "não foi possível criar o diretório temporário"
trap 'rm -rf -- "$staging_dir"' EXIT

payload_dir="${staging_dir}/tinypanel-${tag}"
mkdir -p "$payload_dir" || die "não foi possível preparar o diretório do artefato"

# ------------------------------------------------------------- montagem

if [[ "$source_mode" == "git-tag" ]]; then
    archive_paths=()
    for path in "${CONTENT_PATHS[@]}"; do
        git cat-file -e "${tag}:${path}" 2>/dev/null \
            || die "a tag ${tag} não contém '${path}', que o instalador precisa"
        archive_paths+=("$path")
    done

    git archive --format=tar --prefix="tinypanel-${tag}/" "$tag" -- "${archive_paths[@]}" \
        | tar -xf - -C "$staging_dir" \
        || die "não foi possível extrair o conteúdo da tag ${tag}"
else
    for path in "${CONTENT_PATHS[@]}"; do
        [[ -e "$path" ]] || die "conteúdo obrigatório ausente: ${path}"
        cp -R "$path" "${payload_dir}/" || die "não foi possível copiar ${path} para o artefato"
    done
fi

[[ -f "${payload_dir}/composer.json" ]] \
    || die "o artefato não contém composer.json, que o instalador exige"
[[ -f "${payload_dir}/VERSION" ]] \
    || die "o artefato não contém VERSION"

# Arquivos que não podem entrar no artefato: segredos, chaves, dumps de
# banco e artefatos de build. O verificador confere de novo, de forma
# independente, sobre o tarball final.
declare -a forbidden_patterns=(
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
declare -a forbidden_dirs=(
    'vendor'
    'node_modules'
    '.git'
    'data'
    'prints'
)

# Sinais de segredo no conteúdo. O verificador refaz essa busca no tarball
# final; aqui ela impede que o artefato seja montado com um segredo dentro.
declare -a secret_patterns=(
    '-----BEGIN [A-Z ]*PRIVATE KEY-----'
    'AKIA[0-9A-Z]{16}'
    'ghp_[A-Za-z0-9]{30,}'
    'xox[baprs]-[A-Za-z0-9-]{10,}'
    '(PANEL_ADMIN_PASSWORD|PANEL_ENCRYPTION_KEY|AWS_SECRET_ACCESS_KEY|MYSQL_ROOT_PASSWORD|DB_PASSWORD|REDIS_PASSWORD)=[^$"'\''[:space:]][^[:space:]]{4,}'
)

# Monta a expressão do find como argumentos separados: o `find` trata uma
# string única como caminho, não como expressão, e o escape de glob quebra
# os curingas.
declare -a find_args=()
first=1

for pattern in "${forbidden_patterns[@]}"; do
    if [[ "$first" -eq 1 ]]; then
        find_args+=(\( -name "$pattern")
    else
        find_args+=(-o -name "$pattern")
    fi
    first=0
done

for directory in "${forbidden_dirs[@]}"; do
    find_args+=(-o -type d -name "$directory")
done

find_args+=(\))

offenders="$(cd "$payload_dir" && find . "${find_args[@]}" -print 2>/dev/null | sed 's|^\./||' | LC_ALL=C sort || true)"

[[ -z "$offenders" ]] \
    || die "o conteúdo a empacotar contém arquivos proibidos (segredos, chaves, dumps ou artefatos de build): $(printf '%s' "$offenders" | tr '\n' ' ')"

secret_grep_args=(-E)
for pattern in "${secret_patterns[@]}"; do
    secret_grep_args+=(-e "$pattern")
done

secret_hits="$(cd "$payload_dir" && grep -rIl "${secret_grep_args[@]}" . 2>/dev/null | sed 's|^\./||' | LC_ALL=C sort || true)"

[[ -z "$secret_hits" ]] \
    || die "o conteúdo a empacotar parece conter segredo em: $(printf '%s' "$secret_hits" | tr '\n' ' ')"

# ------------------------------------------------------------- manifesto

manifest_path="${payload_dir}/${MANIFEST_NAME}"

{
    printf 'tag: %s\n' "$tag"
    printf 'version: %s\n' "$version"
    printf 'source: %s\n' "$source_mode"
    printf 'commit: %s\n' "$commit"
    printf 'built_at: %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    printf 'tarball: tinypanel-%s.tar.gz\n' "$tag"
    printf -- '---\n'
} > "$manifest_path"

file_list="$(cd "$payload_dir" && find . -type f ! -name "$MANIFEST_NAME" | sed 's|^\./||' | LC_ALL=C sort || true)"

while IFS= read -r file; do
    [[ -n "$file" ]] || continue
    printf '%s  %s\n' "$(sha256_of "${payload_dir}/${file}")" "$file" >> "$manifest_path"
done <<< "$file_list"

# -------------------------------------------------------------- empacotar

tarball_name="tinypanel-${tag}.tar.gz"
tarball_path="${output_dir}/${tarball_name}"

tar_args=(-czf "$tarball_path" -C "$staging_dir" "tinypanel-${tag}")

# GNU tar permite um tarball reprodutível; quando não está disponível, o
# empacotamento segue sem essas opções.
if tar --sort=name --version >/dev/null 2>&1; then
    tar_args=(--sort=name --owner=0 --group=0 --numeric-owner "${tar_args[@]}")
fi

tar "${tar_args[@]}" || die "não foi possível criar o tarball ${tarball_path}"

checksum="$(sha256_of "$tarball_path")"

(
    cd "$output_dir" || exit 1
    printf '%s  %s\n' "$checksum" "$tarball_name" > SHA256SUMS
) || die "não foi possível escrever ${output_dir}/SHA256SUMS"

# --------------------------------------------------------------- relatório

log ""
log "Artefato: ${tarball_path}"
log "Checksum: ${checksum}"
log "Manifesto interno: ${MANIFEST_NAME} (tag, versão, commit e SHA-256 de cada arquivo)"
log "SHA256SUMS: ${output_dir}/SHA256SUMS"

if [[ "$source_mode" != "git-tag" ]]; then
    log ""
    log "ATENÇÃO: artefato de ensaio — a tag ${tag} ainda não existe no repositório."
    log "Não publique este arquivo: gere o artefato de novo depois de criar e enviar a tag ${tag}."
fi

log ""
log "Confira com: cd ${output_dir} && sha256sum -c SHA256SUMS"

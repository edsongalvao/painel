#!/usr/bin/env bash
set -Eeuo pipefail

readonly ROOT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
readonly VERSION="${1:-}"
readonly OUTPUT_DIR="${2:-$ROOT_DIR/dist}"

if [[ ! "$VERSION" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "Uso: $0 vMAJOR.MINOR.PATCH [diretório-de-saída]" >&2
    exit 2
fi

command -v git >/dev/null 2>&1 || { echo "Erro: git não encontrado" >&2; exit 1; }
command -v sha256sum >/dev/null 2>&1 || { echo "Erro: sha256sum não encontrado" >&2; exit 1; }

cd "$ROOT_DIR"
git rev-parse --verify "refs/tags/${VERSION}^{commit}" >/dev/null 2>&1 || {
    echo "Erro: tag Git não encontrada: $VERSION" >&2
    exit 1
}

mkdir -p "$OUTPUT_DIR"
archive_name="vpsadmin-${VERSION}.tar.gz"
git archive --format=tar.gz --prefix="vpsadmin-${VERSION}/" \
    --output="$OUTPUT_DIR/$archive_name" "$VERSION"

(
    cd "$OUTPUT_DIR"
    sha256sum "$archive_name" > SHA256SUMS
)

echo "Artefatos preparados:"
echo "  $OUTPUT_DIR/$archive_name"
echo "  $OUTPUT_DIR/SHA256SUMS"

#!/usr/bin/env bash
set -Eeuo pipefail

readonly ROOT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
readonly PHP_BIN="${PHP_BIN:-php}"
readonly COMPOSER_BIN="${COMPOSER_BIN:-composer}"

die() {
    echo "Erro: $*" >&2
    exit 1
}

cd "$ROOT_DIR"
command -v "$PHP_BIN" >/dev/null 2>&1 || die "PHP não encontrado: $PHP_BIN"
command -v "$COMPOSER_BIN" >/dev/null 2>&1 || die "Composer não encontrado: $COMPOSER_BIN"

php_version="$("$PHP_BIN" -r 'printf("%d.%d", PHP_MAJOR_VERSION, PHP_MINOR_VERSION);')"
if [[ "$php_version" != "8.4" ]]; then
    if [[ "${PANEL_RELEASE_ALLOW_NON_84_PHP:-0}" == "1" ]]; then
        echo "AVISO: validando com PHP $php_version; releases exigem PHP 8.4."
    else
        die "PHP 8.4 é obrigatório para a validação de release (detectado $php_version)"
    fi
fi

echo "Validando sintaxe PHP..."
find bin config public src -type f -name '*.php' -print0 |
    xargs -0 -r -n 1 "$PHP_BIN" -l

echo "Validando sintaxe Shell..."
find bin deploy -type f -name '*.sh' -print0 |
    xargs -0 -r -n 1 bash -n

echo "Validando dependências Composer..."
"$COMPOSER_BIN" validate --no-check-publish
"$COMPOSER_BIN" audit

for phase in 2 3 4 5 6 7 8 9 10 11; do
    verifier="bin/verify-phase${phase}.php"
    [[ -f "$verifier" ]] || die "verificador ausente: $verifier"
    echo "Executando $verifier..."
    "$PHP_BIN" "$verifier"
done

sudoers_file="${PANEL_SUDOERS_FILE:-/etc/sudoers.d/panel-wrapper}"
if command -v visudo >/dev/null 2>&1 && [[ -f "$sudoers_file" ]]; then
    echo "Validando $sudoers_file..."
    visudo -cf "$sudoers_file"
else
    echo "PENDENTE: validação visudo requer Linux com a configuração instalada."
fi

echo "Verificações locais concluídas; itens Linux pendentes continuam fora desta validação."

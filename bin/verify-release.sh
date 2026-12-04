#!/usr/bin/env bash
set -Eeuo pipefail

readonly ROOT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${PHP_BIN:-}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"

die() {
    echo "Erro: $*" >&2
    exit 1
}

php_run() {
    if [[ "$PHP_BIN" == *frankenphp* ]]; then
        "$PHP_BIN" php-cli "$@"
    else
        "$PHP_BIN" "$@"
    fi
}

cd "$ROOT_DIR"

if [[ -z "$PHP_BIN" ]]; then
    if [[ -x /usr/local/bin/vps-panel-frankenphp ]]; then
        PHP_BIN="/usr/local/bin/vps-panel-frankenphp"
    elif command -v php >/dev/null 2>&1; then
        PHP_BIN="php"
    else
        die "PHP não encontrado; defina PHP_BIN"
    fi
fi

command -v "$PHP_BIN" >/dev/null 2>&1 || die "PHP não encontrado: $PHP_BIN"
command -v "$COMPOSER_BIN" >/dev/null 2>&1 || die "Composer não encontrado: $COMPOSER_BIN"

php_version="$(php_run -r 'printf("%d.%d.%d", PHP_MAJOR_VERSION, PHP_MINOR_VERSION, PHP_RELEASE_VERSION);')"
if ! php_run -r 'exit(PHP_VERSION_ID >= 80400 && PHP_VERSION_ID < 90000 ? 0 : 1);'; then
    die "PHP 8.4 ou superior (série 8.x) é obrigatório para a validação (detectado $php_version)"
fi

echo "Validando sintaxe PHP com $php_version..."
while IFS= read -r -d '' file; do
    php_run -l "$file" >/dev/null || die "sintaxe PHP inválida: $file"
done < <(find bin config public src -type f -name '*.php' -print0)

echo "Validando sintaxe Shell..."
find bin deploy -type f -name '*.sh' -print0 |
    xargs -0 -r -n 1 bash -n

echo "Validando dependências Composer..."
php_run "$COMPOSER_BIN" validate --no-check-publish
php_run "$COMPOSER_BIN" audit

for phase in 2 3 4 5 6 7 8 9 10 11; do
    verifier="bin/verify-phase${phase}.php"
    [[ -f "$verifier" ]] || die "verificador ausente: $verifier"
    echo "Executando $verifier..."
    php_run "$verifier"
done

sudoers_file="${PANEL_SUDOERS_FILE:-/etc/sudoers.d/panel-wrapper}"
if command -v visudo >/dev/null 2>&1 && [[ -f "$sudoers_file" ]]; then
    echo "Validando $sudoers_file..."
    visudo -cf "$sudoers_file"
else
    echo "PENDENTE: validação visudo requer Linux com a configuração instalada."
fi

echo "Verificações locais concluídas; itens Linux pendentes continuam fora desta validação."

#!/usr/bin/env bash
#
# Compila os assets do TinyPanel.
#
# Roda FORA da VPS: a VPS recebe o artefato com os assets já compilados e
# nunca executa Node.js. Requer Node.js 20+ apenas na máquina de release.
#
# Uso:
#   bash bin/build-assets.sh
#
# Saída:
#   public/assets/app.css      Tailwind CSS + DaisyUI compilados e minificados
#   public/assets/app.js       comportamento próprio do painel
#   public/assets/alpine.min.js
#   public/assets/htmx.min.js
#   public/assets/fonts/       Inter e JetBrains Mono servidos localmente

set -Eeuo pipefail

readonly ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
readonly BUILD_DIR="$ROOT_DIR/build"
readonly ASSETS_DIR="$ROOT_DIR/public/assets"

if ! command -v node >/dev/null 2>&1; then
    echo "Erro: Node.js 20+ é necessário para compilar os assets (apenas na máquina de release)." >&2
    exit 1
fi

echo "==> instalando dependências de build"
cd "$BUILD_DIR"
npm install --no-audit --no-fund --silent

echo "==> compilando Tailwind CSS + DaisyUI"
npx @tailwindcss/cli -i input.css -o "$ASSETS_DIR/app.css" --minify

echo "==> copiando bibliotecas locais"
cp "$BUILD_DIR/node_modules/alpinejs/dist/cdn.min.js" "$ASSETS_DIR/alpine.min.js"
cp "$BUILD_DIR/node_modules/htmx.org/dist/htmx.min.js" "$ASSETS_DIR/htmx.min.js"
cp "$BUILD_DIR/app.js" "$ASSETS_DIR/app.js"

echo "==> assets gerados"
ls -lh "$ASSETS_DIR" | awk '{ printf "  %-28s %s\n", $9, $5 }'

if grep -rIl 'https\?://\(cdn\|unpkg\|cdnjs\|fonts\.googleapis\)' "$ASSETS_DIR" >/dev/null 2>&1; then
    echo "Erro: foi encontrada referência a CDN nos assets." >&2
    exit 1
fi

echo "Assets compilados sem dependência de CDN."

#!/usr/bin/env bash
#
# Validação ponta a ponta do wizard de deploy do TinyPanel.
#
# Exercita o caminho real: navegador -> painel -> wrapper -> Docker Compose.
# O Docker é um stub que registra o que o processo do Compose recebeu no
# ambiente, de modo que a chegada dos valores possa ser conferida sem que
# nenhum segredo toque o disco.
#
# Uso:
#   bash bin/verify-deploy.sh --com-stub
#   bash bin/verify-deploy.sh --real
#
# O --com-stub instala um docker de mentira em /usr/local/bin/docker durante
# a verificação e o remove no final, provando o contrato sem precisar do
# Docker. O --real sobe um container de verdade e confere que a variável
# chega nele e que a aplicação responde na porta publicada.
#
# As credenciais do painel são lidas de /root/.tinypanel-test.env e nunca
# aparecem no repositório.

set -Eeuo pipefail

PANEL_URL='http://127.0.0.1:8080'
APPS_DIR='/opt/tinypanel/data/apps'
RECEIPT='/opt/tinypanel/data/deploy-receipt.txt'
SLUG='app-teste-deploy'
DOCKER_BIN='/usr/local/bin/docker'
PUBLIC_PORT='8099'

MODE=''

for argument in "$@"; do
    case "$argument" in
        --com-stub) MODE='stub' ;;
        --real) MODE='real' ;;
        *) echo "opção desconhecida: ${argument}" >&2; exit 64 ;;
    esac
done

if [ -z "$MODE" ]; then
    echo "uso: bash $0 --com-stub | --real" >&2
    exit 64
fi

PASS=0
FAIL=0

ok() {
    PASS=$((PASS + 1))
    printf '  ok    %s\n' "$1"
}

fails() {
    FAIL=$((FAIL + 1))
    printf '  FALHA %s\n' "$1"
}

check() {
    local name="$1"
    shift

    if "$@"; then
        ok "$name"
    else
        fails "$name"
    fi
}

# O stub do Docker, o container de teste e a limpeza da aplicação de teste.
cleanup() {
    if [ "$MODE" = 'real' ]; then
        docker rm -f "${SLUG}-app-1" >/dev/null 2>&1 || true
    fi

    if [ "$MODE" = 'stub' ] && [ -f "$DOCKER_BIN.stub" ]; then
        rm -f "$DOCKER_BIN"
    fi

    rm -f "$DOCKER_BIN.stub" "$RECEIPT"
}

trap cleanup EXIT

install_docker_stub() {
    cat > "$DOCKER_BIN.stub" <<'STUB'
#!/usr/bin/env bash
#
# Stub de docker para validar o contrato do deploy do TinyPanel.
#
# Não sobe container nenhum: registra o que o processo do Compose recebeu no
# ambiente e confere que nenhum .env apareceu no diretório do projeto.
set -u

RECEIPT=/opt/tinypanel/data/deploy-receipt.txt

case "${1:-}" in
    version)
        echo "27.3.1-stub"
        exit 0
        ;;
    network)
        case "${2:-}" in
            inspect) exit 1 ;;
            create) echo "stub-rede"; exit 0 ;;
        esac
        exit 0
        ;;
    compose)
        if [ "${2:-}" = "version" ]; then
            echo "Docker Compose version v2.29.0-stub"
            exit 0
        fi

        shift
        ARGS="$*"
        file=''

        while [ $# -gt 0 ]; do
            case "$1" in
                -f|--file) file="${2:-}"; shift 2 ;;
                *) shift ;;
            esac
        done

        if [ -z "$file" ] || [ ! -f "$file" ]; then
            echo "stub: compose sem arquivo válido" >&2
            exit 1
        fi

        dir="$(dirname "$file")"

        if [ -f "$dir/.env" ]; then
            echo "stub: existe .env no diretório do projeto" >&2
            exit 1
        fi

        {
            echo "ARGV $ARGS"
            awk '
                /^[[:space:]]*environment:[[:space:]]*$/ { inenv=1; next }
                inenv && /^[[:space:]]*-[[:space:]]*/ {
                    name=$0
                    sub(/^[[:space:]]*-[[:space:]]*/, "", name)
                    gsub(/[[:space:]]/, "", name)
                    print name
                    next
                }
                inenv && /^[[:space:]]*[a-zA-Z_]+:/ { inenv=0 }
            ' "$file" | while IFS= read -r name; do
                value="${!name-}"

                if [ -z "$value" ]; then
                    printf '%s\tVAZIO\n' "$name"
                else
                    printf '%s\t%s\n' "$name" "$(printf '%s' "$value" | sha256sum | cut -d" " -f1)"
                fi
            done
        } > "$RECEIPT"

        chmod 0640 "$RECEIPT"
        echo "Container app  Started"
        exit 0
        ;;
esac

exit 0
STUB

    install -m 0755 -o root -g root "$DOCKER_BIN.stub" "$DOCKER_BIN"
}

# Código de exemplo da aplicação: um servidor mínimo que devolve o valor da
# variável de ambiente. É ele que prova, de dentro do container, que a
# variável chegou.
write_application_code() {
    mkdir -p "$APPS_DIR/$SLUG"
    chown panel-user:panel-user "$APPS_DIR/$SLUG"

    cat > "$APPS_DIR/$SLUG/server.js" <<'APP'
const http = require('http');

const port = process.env.PORT || '3000';

http.createServer((request, response) => {
    response.writeHead(200, { 'Content-Type': 'application/json' });
    response.end(JSON.stringify({
        app: 'tinypanel-e2e',
        token: process.env.DEPLOY_TESTE || null,
        env: Object.keys(process.env).filter((name) => name.startsWith('DEPLOY_'))
    }));
}).listen(port, '0.0.0.0');
APP

    chown panel-user:panel-user "$APPS_DIR/$SLUG/server.js"
}

source /root/.tinypanel-test.env

# O segredo tem comprimento fixo: o padrão de busca usa uma classe de
# caracteres, e uma classe vazia faria o grep falhar.
SECRET="valor-secreto-$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
NAME='DEPLOY_TESTE'
EXPECTED_HASH="$(printf '%s' "$SECRET" | sha256sum | cut -d' ' -f1)"

# O segredo nunca aparece literalmente: o padrão usa uma classe de caracteres
# para não casar com a própria linha de comando do grep. O hífen precisa de
# escape, senão o grep lê um intervalo inválido.
SECRET_PATTERN="${SECRET:0:8}[$(printf '%s' "${SECRET:8}" | sed 's/-/\\-/g')]"

# Consulta ao banco do painel sem depender do cliente sqlite3.
cat > /tmp/verify-deploy-db.php <<'PHPEOF'
<?php

declare(strict_types=1);

$db = new PDO('sqlite:/opt/tinypanel/data/panel.sqlite');
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$sql = $argv[1] ?? '';

if ($sql === '') {
    exit(1);
}

foreach ($db->query($sql) as $row) {
    echo implode('|', array_values($row)), PHP_EOL;
}
PHPEOF

db_query() {
    /usr/local/bin/tinypanel-frankenphp php-cli /tmp/verify-deploy-db.php "$1"
}

echo "Preparacao"

if [ "$MODE" = 'stub' ]; then
    if [ -f "$DOCKER_BIN" ] && [ ! -f "$DOCKER_BIN.stub" ]; then
        echo "ERRO: já existe um docker em ${DOCKER_BIN}; o stub não pode ser instalado por cima" >&2
        exit 1
    fi

    install_docker_stub
    echo "  stub do docker instalado"
else
    if ! command -v docker >/dev/null 2>&1; then
        echo "ERRO: o Docker não está instalado neste host" >&2
        exit 1
    fi

    if ! docker compose version >/dev/null 2>&1; then
        echo "ERRO: o plugin do Docker Compose não está disponível" >&2
        exit 1
    fi

    echo "  docker: $(docker --version)"
fi

# O verificador pode ser executado mais de uma vez: a aplicação de teste
# anterior e seus arquivos são removidos antes de começar.
db_query "DELETE FROM app_variables WHERE app_id IN (SELECT id FROM apps WHERE slug = '$SLUG')" > /dev/null
db_query "DELETE FROM apps WHERE slug = '$SLUG'" > /dev/null

if [ "$MODE" = 'real' ]; then
    docker rm -f "$SLUG-app-1" >/dev/null 2>&1 || true
    docker rm -f "${SLUG}-app-1" >/dev/null 2>&1 || true
fi

if [ -d "$APPS_DIR/$SLUG" ]; then
    find "$APPS_DIR/$SLUG" -type f -delete
    rmdir "$APPS_DIR/$SLUG"
fi

rm -f "$RECEIPT"

if [ "$MODE" = 'real' ]; then
    write_application_code
    echo "  codigo da aplicacao escrito em ${APPS_DIR}/${SLUG}"
fi

JAR="$(mktemp)"
TOKEN="$(curl -s -c "$JAR" "$PANEL_URL/login" | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')"

curl -s -b "$JAR" -c "$JAR" -o /dev/null \
    -d "_token=$TOKEN&email=$PANEL_EMAIL&password=$PANEL_PASSWORD" \
    "$PANEL_URL/login"

CSRF="$(curl -s -b "$JAR" "$PANEL_URL/apps/nova" | grep -o '<meta name="csrf-token" content="[^"]*"' | sed 's/.*content="//;s/"//')"

if [ -z "$CSRF" ]; then
    echo "ERRO: nao foi possivel obter o token CSRF" >&2
    exit 1
fi

echo "  sessao iniciada"

# Grava a variavel cifrada. O valor vai pela entrada padrao do curl: ele nao
# aparece no argv do processo.
printf '_token=%s&name=%s&value=%s' "$CSRF" "$NAME" "$SECRET" \
    | curl -s -b "$JAR" --data-binary @- "$PANEL_URL/api/variables/save" > /tmp/var-save.json

check "a variavel foi gravada" grep -q '"status":"ok"' /tmp/var-save.json

echo
echo "Plano do wizard"

printf '_token=%s&name=App%%20Teste%%20Deploy&preset=node-api&public_port=%s&memory=512M&variables=%s' \
    "$CSRF" "$PUBLIC_PORT" "$NAME" \
    | curl -s -b "$JAR" --data-binary @- "$PANEL_URL/api/deploy/plan" > /tmp/plan.json

check "o plano responde ok" grep -q '"status":"ok"' /tmp/plan.json
check "o plano cita o nome da variavel" grep -q "$NAME" /tmp/plan.json
check "o plano nao traz o valor" bash -c "! grep -q '$SECRET_PATTERN' /tmp/plan.json"
check "o plano nao traz env_file" bash -c "! grep -q 'env_file' /tmp/plan.json"

echo
echo "Publicacao"

printf '_token=%s&name=App%%20Teste%%20Deploy&preset=node-api&public_port=%s&memory=512M&variables=%s' \
    "$CSRF" "$PUBLIC_PORT" "$NAME" \
    | curl -s -b "$JAR" --data-binary @- "$PANEL_URL/api/deploy/apply" > /tmp/apply.json

check "a publicacao responde ok" grep -q '"status":"ok"' /tmp/apply.json
check "a resposta nao traz o valor" bash -c "! grep -q '$SECRET_PATTERN' /tmp/apply.json"

echo
echo "Nenhum .env em disco"

check "o .env nao existe no diretorio da aplicacao" test ! -f "$APPS_DIR/$SLUG/.env"
check "nao existe nenhum .env sob o diretorio de dados" \
    bash -c "! find /opt/tinypanel/data -name '.env' -print -quit | grep -q ."

if [ "$MODE" = 'real' ]; then
    check "o .env nao existe no container" \
        bash -c "! docker exec '${SLUG}-app-1' test -e /app/.env"
fi

check "o compose.yaml nao traz o valor" bash -c "! grep -q '$SECRET_PATTERN' '$APPS_DIR/$SLUG/compose.yaml'"
check "o compose.yaml cita o nome da variavel" grep -q -- "- $NAME" "$APPS_DIR/$SLUG/compose.yaml"
check "o compose.yaml nao tem env_file" bash -c "! grep -q 'env_file' '$APPS_DIR/$SLUG/compose.yaml'"

echo
echo "Chegada das variaveis no processo do Compose"

if [ "$MODE" = 'real' ]; then
    # O grep sem -q percorre a entrada inteira: com -q ele sairia no primeiro
    # acerto e o SIGPIPE derrubaria o escritor do pipe.
    check "o container existe" \
        bash -c "docker ps -a --format '{{.Names}}' | grep -x '${SLUG}-app-1' >/dev/null"
    check "o container esta em execucao" \
        bash -c "[ \"\$(docker inspect -f '{{.State.Running}}' '${SLUG}-app-1')\" = 'true' ]"
    check "o container esta na rede interna" \
        bash -c "docker inspect -f '{{range \$k, \$v := .NetworkSettings.Networks}}{{\$k}} {{end}}' '${SLUG}-app-1' | grep 'panel_internal_net' >/dev/null"

    CONTAINER_ENV="$(docker inspect -f "{{range .Config.Env}}{{println .}}{{end}}" "${SLUG}-app-1" | grep "^${NAME}=" | cut -d= -f2-)"

    check "a variavel chegou no container" test -n "$CONTAINER_ENV"
    check "o valor chegou intacto no container" \
        bash -c "test \"\$(printf '%s' '$CONTAINER_ENV' | sha256sum | cut -d' ' -f1)\" = '$EXPECTED_HASH'"

    echo
    echo "Aplicacao respondendo na porta publicada"

    RESPONSE=''
    ATTEMPTS=0

    while [ "$ATTEMPTS" -lt 20 ]; do
        RESPONSE="$(curl -s --max-time 3 "http://127.0.0.1:${PUBLIC_PORT}/" || true)"

        if [ -n "$RESPONSE" ]; then
            break
        fi

        ATTEMPTS=$((ATTEMPTS + 1))
        sleep 1
    done

    check "a aplicacao responde na porta ${PUBLIC_PORT}" test -n "$RESPONSE"
    check "a aplicacao devolveu o valor da variavel" bash -c "printf '%s' '$RESPONSE' | grep '$SECRET_PATTERN' >/dev/null"

    echo "  resposta: $(printf '%s' "$RESPONSE" | head -c 200)"
elif [ -f "$RECEIPT" ]; then
    ok "o processo do Compose registrou o que recebeu"

    check "o Compose recebeu --env-file /dev/null" grep -q -- '--env-file /dev/null' "$RECEIPT"
    check "a variavel chegou no ambiente" grep -q "^$NAME" "$RECEIPT"

    RECEIVED="$(grep "^$NAME" "$RECEIPT" | cut -f2)"

    check "o valor chegou intacto" test "$RECEIVED" = "$EXPECTED_HASH"
else
    fails "o processo do Compose registrou o que recebeu"
fi

echo
echo "Segredo fora de alcance"

check "o segredo nao esta no argv de nenhum processo" \
    bash -c "! ps axww -o args= | grep -q '$SECRET_PATTERN'"
check "o segredo nao esta em /proc/*/cmdline" \
    bash -c "! grep -rqs '$SECRET_PATTERN' /proc/[0-9]*/cmdline"
check "o segredo nao esta no banco do painel" \
    bash -c "! grep -qs '$SECRET_PATTERN' /opt/tinypanel/data/panel.sqlite*"
check "o segredo nao esta nos logs do servico" \
    bash -c "! journalctl -u tinypanel.service --since '-10 min' --no-pager | grep -q '$SECRET_PATTERN'"
check "o segredo nao esta no arquivo de variaveis" \
    bash -c "! grep -qs '$SECRET_PATTERN' /opt/tinypanel/data/env/variables.json"

echo
echo "Registro da aplicacao"

APPS="$(db_query "SELECT status FROM apps WHERE slug = '$SLUG'")"

check "a aplicacao esta registrada como online" test "$APPS" = "online"

LINKED="$(db_query "SELECT COUNT(*) FROM app_variables v JOIN apps a ON a.id = v.app_id WHERE a.slug = '$SLUG'")"

check "a ligacao de variaveis foi gravada" test "$LINKED" = "1"

echo
echo "Limpeza"

printf '_token=%s&name=%s' "$CSRF" "$NAME" \
    | curl -s -b "$JAR" --data-binary @- "$PANEL_URL/api/variables/delete" > /dev/null

db_query "DELETE FROM app_variables WHERE app_id IN (SELECT id FROM apps WHERE slug = '$SLUG')" > /dev/null
db_query "DELETE FROM apps WHERE slug = '$SLUG'" > /dev/null

if [ "$MODE" = 'real' ]; then
    docker rm -f "${SLUG}-app-1" >/dev/null 2>&1 || true

    check "o container de teste foi removido" \
        bash -c "! docker ps -a --format '{{.Names}}' | grep -x '${SLUG}-app-1' >/dev/null"
    check "a porta publica foi liberada" \
        bash -c "! ss -H -ltn '( sport = :${PUBLIC_PORT} )' | grep . >/dev/null"
fi

if [ -d "$APPS_DIR/$SLUG" ]; then
    find "$APPS_DIR/$SLUG" -type f -delete
    rmdir "$APPS_DIR/$SLUG"
fi

check "a aplicacao de teste foi removida" test ! -d "$APPS_DIR/$SLUG"
check "o registro da aplicacao foi removido" test -z "$(db_query "SELECT id FROM apps WHERE slug = '$SLUG'")"
check "a variavel de teste foi removida" \
    bash -c "! grep -q '$NAME' /opt/tinypanel/data/env/variables.json 2>/dev/null || [ ! -f /opt/tinypanel/data/env/variables.json ]"

echo
printf '  %d verificações, %d falhas\n' "$((PASS + FAIL))" "$FAIL"

[ "$FAIL" -eq 0 ]

#!/usr/bin/env bash
#
# Despliegue de SyncTaller en el servidor de producción (fase 6 de docs/infraestructura/produccion.md; historial 2.113).
# Lo corre el usuario `deploy` por SSH:
#
#   /var/www/synctaller/current/deploy/deploy.sh             publica la última versión de main
#   /var/www/synctaller/current/deploy/deploy.sh rollback    vuelve a la release anterior
#
# Estructura (BASE=/var/www/synctaller):
#
#   repo.git/              copia bare del repositorio (se actualiza con fetch)
#   releases/<fecha>-<sha> una carpeta por despliegue; se conservan las últimas KEEP
#   shared/.env            el .env de producción: solo acá, nunca en el repositorio
#   shared/storage/        storage de Laravel, común a todas las releases (archivos de los talleres y logs)
#   current -> releases/…  la release publicada: la usan Nginx, PHP-FPM, Supervisor y cron
#
# Orden (docs/development/deployment.md, "Requisitos conocidos"): se arma la release, se migra la central y después las
# bases de taller con el código nuevo, y recién entonces se publica. Las migraciones son compatibles hacia atrás, así que
# la release anterior sigue atendiendo mientras tanto, y un rollback solo cambia el código.
#
# Si algo falla antes de publicar, la release nueva se borra y `current` no cambia. Si `tenants:migrate` falla en algún
# taller, ese taller queda en mantenimiento (runbook) y el despliegue sigue: termina con código 2 para que se revise.

set -Eeuo pipefail

BASE=${SYNCTALLER_BASE:-/var/www/synctaller}
BRANCH=${SYNCTALLER_BRANCH:-main}
KEEP=${SYNCTALLER_KEEP:-5}
PHP=${SYNCTALLER_PHP:-/usr/bin/php8.5}
FPM_SERVICE=${SYNCTALLER_FPM_SERVICE:-php8.5-fpm}

log() { printf '[%s] %s\n' "$(date '+%H:%M:%S')" "$*"; }
fail() { log "ERROR: $*" >&2; exit 1; }

# Un despliegue a la vez.
exec 9>"$BASE/deploy.lock"
flock -n 9 || fail 'Ya hay un despliegue en curso.'

[ "$(id -un)" = deploy ] || fail 'Correr como el usuario deploy.'
[ -f "$BASE/shared/.env" ] || fail "Falta $BASE/shared/.env."

reload_services() {
    # $realpath_root en Nginx ya apunta a la release nueva; recargar FPM vacía OPcache de la anterior.
    sudo -n systemctl reload "$FPM_SERVICE"
    # El worker termina su job y Supervisor lo relanza desde `current`.
    "$PHP" "$BASE/current/backend/artisan" queue:restart
}

publish() {
    local release=$1
    ln -sfn "$release" "$BASE/current.tmp"
    mv -Tf "$BASE/current.tmp" "$BASE/current"
    reload_services
}

rollback() {
    local current previous
    current=$(readlink -f "$BASE/current")
    previous=$(ls -1d "$BASE"/releases/*/ | sed 's:/$::' | sort -r | awk -v cur="$current" 'found { print; exit } $0 == cur { found = 1 }')

    [ -n "$previous" ] || fail 'No hay una release anterior a la publicada.'

    log "Vuelve a $(basename "$previous") (estaba $(basename "$current")). Las bases no se tocan."
    publish "$previous"
    log 'Listo.'
}

deploy() {
    mkdir -p "$BASE/releases"
    mkdir -p "$BASE"/shared/storage/{app/public,app/tenants,framework/cache/data,framework/sessions,framework/views,logs}

    log "Trae $BRANCH."
    git --git-dir="$BASE/repo.git" fetch --quiet --prune origin "+refs/heads/$BRANCH:refs/heads/$BRANCH"
    local sha release
    sha=$(git --git-dir="$BASE/repo.git" rev-parse "refs/heads/$BRANCH")
    release="$BASE/releases/$(date '+%Y%m%d%H%M%S')-${sha:0:7}"

    # Si algo falla antes de publicar, la release a medio armar no queda.
    trap 'log "Falló el despliegue: no se publicó nada."; rm -rf "$release"' ERR

    log "Arma la release $(basename "$release")."
    mkdir "$release"
    git --git-dir="$BASE/repo.git" archive "$sha" | tar -x -C "$release"
    echo "$sha" > "$release/REVISION"

    ln -s "$BASE/shared/.env" "$release/backend/.env"
    rm -rf "$release/backend/storage"
    ln -s "$BASE/shared/storage" "$release/backend/storage"

    log 'Backend: composer install.'
    (cd "$release/backend" && composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet)

    log 'Frontend: npm ci y build.'
    (cd "$release/frontend" && npm ci --no-audit --no-fund --loglevel=error && VITE_API_URL=/api npm run build --silent)
    rm -rf "$release/frontend/node_modules"

    local artisan=("$PHP" "$release/backend/artisan")

    log 'Migra la base central.'
    "${artisan[@]}" migrate --database=central --path=database/migrations/central --force

    log 'Migra las bases de taller.'
    local tenants_failed=0
    "${artisan[@]}" tenants:migrate || tenants_failed=1

    log 'Cachés de configuración, rutas y vistas.'
    "${artisan[@]}" config:cache
    "${artisan[@]}" route:cache
    "${artisan[@]}" view:cache
    "${artisan[@]}" storage:link --quiet

    trap - ERR

    log 'Publica.'
    publish "$release"

    log 'Borra las releases viejas.'
    ls -1d "$BASE"/releases/*/ | sort -r | tail -n +"$((KEEP + 1))" | xargs -r rm -rf

    if [ "$tenants_failed" -eq 1 ]; then
        log "Publicado $(basename "$release"), pero tenants:migrate falló en algún taller: quedó en mantenimiento."
        log 'Ver el runbook de docs/development/deployment.md ("tenants:migrate terminó con código 1").'
        exit 2
    fi

    log "Publicado $(basename "$release")."
}

case "${1:-deploy}" in
    deploy) deploy ;;
    rollback) rollback ;;
    *) fail "Uso: $0 [deploy|rollback]" ;;
esac

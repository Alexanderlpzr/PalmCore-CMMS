#!/usr/bin/env bash
#
# Mide lo que la aplicación no alcanza a ver desde su contenedor —la caché de los
# despliegues, las imágenes, la bitácora del servidor y lo que gasta cada servicio— y le
# deja el informe en storage/app/private/platform-server/host.json. Lo lee
# App\Domain\Platform\Services\ServerProbe para la página «Servidor» de la plataforma.
#
# Corre cada quince minutos desde el crontab del usuario que despliega; lo instala
# deploy.sh. Solo lee y cuenta: no borra ni cambia nada.
#
# Está afuera a propósito. La alternativa era montarle /var/run/docker.sock a la
# aplicación, y quien lograra entrar en ella tendría la máquina completa.

set -euo pipefail

APP_CONTAINER="palmcore-app"
REPORT="storage/app/private/platform-server/host.json"

# Si una medición se demora, la siguiente no se le monta encima.
exec 9>"/tmp/fronda-medir-servidor.lock"
flock -n 9 || exit 0

# Un contenedor en una línea de JSON: cuánto procesador ha gastado desde que arrancó y
# cuánta memoria ocupa, sin lo que Linux le guarda de archivos por si los vuelve a pedir
# (la misma cuenta que hace `docker stats`, que tarda dos segundos por medir en vivo).
measure_container() {
    local id dir
    id="$(docker inspect -f '{{.Id}}' "palmcore-$1" 2>/dev/null)" || return 0
    dir="/sys/fs/cgroup/system.slice/docker-${id}.scope"
    [ -r "$dir/cpu.stat" ] || return 0

    jq -nc --arg name "$1" --arg id "${id:0:12}" \
        --argjson cpu "$(awk '$1 == "usage_usec" { print $2 }' "$dir/cpu.stat")" \
        --argjson current "$(cat "$dir/memory.current")" \
        --argjson inactive "$(awk '$1 == "inactive_file" { print $2 }' "$dir/memory.stat")" \
        '{($name): {id: $id, cpu_usec: $cpu, memory_bytes: ([$current - $inactive, 0] | max)}}'
}

containers="$(for name in app postgres redis caddy; do measure_container "$name"; done | jq -sc 'add // {}')"
docker_df="$(docker system df --format '{{json .}}' | jq -sc .)"
# Lo que ocupa en disco y no lo que dicen medir: la bitácora de Linux reserva de más.
# `du` avisa de las carpetas que este usuario no puede abrir; el resto lo cuenta igual.
log_bytes="$({ du -s --block-size=1 /var/log 2>/dev/null || true; } | awk '{ print $1 }')"

jq -nc \
    --argjson measured_at "$(date +%s)" \
    --argjson docker "$docker_df" \
    --argjson containers "$containers" \
    --argjson log_bytes "${log_bytes:-0}" \
    '{measured_at: $measured_at, docker: $docker, containers: $containers, log_bytes: $log_bytes}' \
    | docker exec -i -u www-data "$APP_CONTAINER" \
        sh -c "mkdir -p \"\$(dirname $REPORT)\" && cat > $REPORT.tmp && mv $REPORT.tmp $REPORT"

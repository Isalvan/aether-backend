#!/bin/sh
set -eu

# Si recibe argumentos, los ejecuta directamente (para lanzar backup.sh o restore.sh a mano)
if [ "$#" -gt 0 ]; then
  exec "$@"
fi

BACKUP_INTERVAL_HOURS="${BACKUP_INTERVAL_HOURS:-24}"

# Validar que el intervalo de horas es un número entero positivo
case "$BACKUP_INTERVAL_HOURS" in
  ''|*[!0-9]*)
    echo "Error: BACKUP_INTERVAL_HOURS debe ser un número entero positivo." >&2
    exit 1
    ;;
esac

if [ "$BACKUP_INTERVAL_HOURS" -le 0 ]; then
  echo "Error: BACKUP_INTERVAL_HOURS debe ser mayor que 0." >&2
  exit 1
fi

INTERVAL_SECONDS=$((BACKUP_INTERVAL_HOURS * 3600))
RUNNING=1
SLEEP_PID=""

term_handler() {
  echo "Recibida señal de terminación (SIGTERM/SIGINT). Deteniendo el servicio..." >&2
  RUNNING=0
  if [ -n "$SLEEP_PID" ]; then
    kill "$SLEEP_PID" 2>/dev/null || true
  fi
}

trap term_handler TERM INT

echo "Servicio de copias de seguridad de Aether iniciado."
echo "Intervalo de respaldo: cada ${BACKUP_INTERVAL_HOURS} horas (${INTERVAL_SECONDS}s)."

while [ "$RUNNING" -eq 1 ]; do
  echo "Ejecutando copia de seguridad programada ($(date -u +%Y-%m-%dT%H:%M:%SZ))..."

  if ! /usr/local/bin/backup.sh; then
    echo "Error: La copia de seguridad falló en $(date -u +%Y-%m-%dT%H:%M:%SZ)." >&2
  fi

  if [ "$RUNNING" -eq 0 ]; then
    break
  fi

  echo "Próxima copia en ${BACKUP_INTERVAL_HOURS} horas. Esperando..."
  sleep "$INTERVAL_SECONDS" &
  SLEEP_PID=$!

  wait "$SLEEP_PID" 2>/dev/null || true
  SLEEP_PID=""
done

echo "Servicio de copias de seguridad detenido limpiamente."
exit 0

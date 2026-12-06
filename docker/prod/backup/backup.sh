#!/bin/sh
set -eu

# Las copias y sus sumas solo las lee el usuario del servicio.
umask 077

# Cargar variables con soporte nativo de PG* y respaldo en DB_*
PGHOST="${PGHOST:-${DB_HOST:-}}"
PGPORT="${PGPORT:-${DB_PORT:-5432}}"
PGDATABASE="${PGDATABASE:-${DB_DATABASE:-}}"
PGUSER="${PGUSER:-${DB_USERNAME:-}}"
PGPASSWORD="${PGPASSWORD:-${DB_PASSWORD:-}}"
BACKUP_AGE_RECIPIENT="${BACKUP_AGE_RECIPIENT:-}"
BACKUP_DIR="${BACKUP_DIR:-/backups}"
BACKUP_DIR="${BACKUP_DIR%/}"
BACKUP_RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"
# Ficheros subidos (volumen app_storage, montado en solo lectura). Si no existe, solo se copia la base de datos.
FILES_DIR="${BACKUP_FILES_DIR:-/data/storage}"
# Copia externa opcional con rclone (p. ej. «gdrive:Aether/copias»). El remoto se configura con variables
# RCLONE_CONFIG_<NOMBRE>_*; las copias ya van cifradas con age, así que el destino nunca ve los datos.
REMOTE="${BACKUP_REMOTE:-}"
REMOTE_RETENTION_DAYS="${BACKUP_REMOTE_RETENTION_DAYS:-60}"

# Validación de variables requeridas
if [ -z "$PGHOST" ]; then
  echo "Error: PGHOST no está definido." >&2
  exit 1
fi

if [ -z "$PGDATABASE" ]; then
  echo "Error: PGDATABASE no está definido." >&2
  exit 1
fi

if [ -z "$PGUSER" ]; then
  echo "Error: PGUSER no está definido." >&2
  exit 1
fi

if [ -z "$PGPASSWORD" ]; then
  echo "Error: PGPASSWORD no está definido." >&2
  exit 1
fi

if [ -z "$BACKUP_AGE_RECIPIENT" ]; then
  echo "Error: BACKUP_AGE_RECIPIENT no está definido." >&2
  exit 1
fi

# Validación estricta de la clave pública age: nunca se escribe una copia sin cifrar
case "$BACKUP_AGE_RECIPIENT" in
  age1*) ;;
  *)
    echo "Error: BACKUP_AGE_RECIPIENT debe comenzar por 'age1'. Nunca se escribe una copia sin cifrar." >&2
    exit 1
    ;;
esac

# Validación de días de retención
case "$BACKUP_RETENTION_DAYS" in
  ''|*[!0-9]*)
    echo "Error: BACKUP_RETENTION_DAYS debe ser un número entero positivo." >&2
    exit 1
    ;;
esac

# Comprobar o crear directorio de copias
if [ ! -d "${BACKUP_DIR:-/}" ]; then
  mkdir -p "$BACKUP_DIR" 2>/dev/null || {
    echo "Error: El directorio '$BACKUP_DIR' no existe y no se pudo crear." >&2
    exit 1
  }
fi

if [ ! -w "${BACKUP_DIR:-/}" ]; then
  echo "Error: El directorio '${BACKUP_DIR:-/}' no tiene permisos de escritura." >&2
  exit 1
fi

# Exportar variables de conexión para herramientas de PostgreSQL
export PGHOST PGPORT PGDATABASE PGUSER PGPASSWORD

TIMESTAMP="$(date -u +%Y%m%dT%H%M%SZ)"
BASENAME="aether-${TIMESTAMP}.dump.age"
TARGET_FILE="${BACKUP_DIR}/${BASENAME}"
PARTIAL_FILE="${TARGET_FILE}.partial"

START_TIME="$(date +%s)"
STATUS_DIR="$(mktemp -d)"

cleanup() {
  rm -f "$PARTIAL_FILE" "${PARTIAL_FILE}.sha256" 2>/dev/null || true
  if [ -n "${FILES_PARTIAL:-}" ]; then
    rm -f "$FILES_PARTIAL" "${FILES_PARTIAL}.sha256" 2>/dev/null || true
  fi
  if [ -n "${PENDING_TARGET:-}" ]; then
    rm -f "$PENDING_TARGET" "${PENDING_TARGET}.sha256" 2>/dev/null || true
  fi
  rm -rf "$STATUS_DIR" 2>/dev/null || true
}
trap cleanup EXIT
trap 'exit 1' INT TERM

publish_backup() {
  partial="$1"
  target="$2"
  checksum="$(sha256sum < "$partial")" || return 1
  [ -n "$checksum" ] || return 1
  printf '%s  %s\n' "${checksum%% *}" "${target##*/}" > "${partial}.sha256" || return 1
  [ -s "${partial}.sha256" ] || return 1

  PENDING_TARGET="$target"
  if mv "$partial" "$target" && mv "${partial}.sha256" "${target}.sha256"; then
    PENDING_TARGET=""
    return 0
  fi
  rm -f "$target" "${target}.sha256" || return 1
  PENDING_TARGET=""
  return 1
}

PG_STATUS_FILE="${STATUS_DIR}/pg_dump.status"

# Ejecutar pg_dump canalizado directamente a age hacia un fichero temporal .partial.
# Controlamos el código de salida de pg_dump en el subshell para entornos sh sin pipefail.
set +e
(
  set +e
  pg_dump -h "$PGHOST" -p "$PGPORT" -U "$PGUSER" -d "$PGDATABASE" \
    --format=custom --no-owner --no-privileges
  echo "$?" > "$PG_STATUS_FILE"
) | age -r "$BACKUP_AGE_RECIPIENT" > "$PARTIAL_FILE"
AGE_STATUS=$?
set -e

PG_STATUS=1
if [ -f "$PG_STATUS_FILE" ]; then
  PG_STATUS="$(cat "$PG_STATUS_FILE")"
fi

# Validar que ambas partes de la tubería terminaron exitosamente
if [ "$PG_STATUS" -ne 0 ] || [ "$AGE_STATUS" -ne 0 ]; then
  echo "Error: Falló la tubería de copia de seguridad (pg_dump=$PG_STATUS, age=$AGE_STATUS)." >&2
  rm -f "$PARTIAL_FILE"
  exit 1
fi

# Rechazar copias de tamaño 0
if [ ! -s "$PARTIAL_FILE" ]; then
  echo "Error: La copia de seguridad generada tiene tamaño 0." >&2
  rm -f "$PARTIAL_FILE"
  exit 1
fi

# Publicar el volcado y su suma solo tras validar la tubería completa.
if ! publish_backup "$PARTIAL_FILE" "$TARGET_FILE"; then
  echo "Error: No se pudo guardar el volcado con su suma SHA256." >&2
  exit 1
fi

# Copia de los ficheros subidos (iconos, imágenes...): tar cifrado con la misma clave, aparte del volcado.
# Va después del volcado para que un fallo aquí no impida guardar la base de datos.
FILES_BASENAME=""
FILES_FAILED=0
FILES_ENTRIES=""
if [ -d "$FILES_DIR" ] && ! FILES_ENTRIES="$(ls -A "$FILES_DIR")"; then
  echo "Error: No se pudo leer el directorio de ficheros." >&2
  FILES_FAILED=1
fi
if [ "$FILES_FAILED" -eq 0 ] && [ -n "$FILES_ENTRIES" ]; then
  FILES_BASENAME="aether-${TIMESTAMP}.files.tar.age"
  FILES_TARGET="${BACKUP_DIR}/${FILES_BASENAME}"
  FILES_PARTIAL="${FILES_TARGET}.partial"
  TAR_STATUS_FILE="${STATUS_DIR}/tar.status"
  set +e
  (
    set +e
    tar -C "$FILES_DIR" -cf - .
    echo "$?" > "$TAR_STATUS_FILE"
  ) | age -r "$BACKUP_AGE_RECIPIENT" > "$FILES_PARTIAL"
  FILES_AGE_STATUS=$?
  set -e
  TAR_STATUS=1
  if [ -f "$TAR_STATUS_FILE" ]; then
    TAR_STATUS="$(cat "$TAR_STATUS_FILE")"
  fi
  if [ "$TAR_STATUS" -ne 0 ] || [ "$FILES_AGE_STATUS" -ne 0 ] || [ ! -s "$FILES_PARTIAL" ]; then
    echo "Error: Falló la copia de los ficheros (tar=$TAR_STATUS, age=$FILES_AGE_STATUS)." >&2
    FILES_FAILED=1
  elif ! publish_backup "$FILES_PARTIAL" "$FILES_TARGET"; then
    echo "Error: No se pudo guardar la copia de los ficheros con su suma SHA256." >&2
    FILES_FAILED=1
  fi
  if [ "$FILES_FAILED" -eq 1 ]; then
    rm -f "$FILES_PARTIAL" "${FILES_PARTIAL}.sha256" || true
    FILES_BASENAME=""
  fi
fi

# Aplicar política de retención:
# Borrar copias con más de BACKUP_RETENTION_DAYS días, pero NUNCA borrar la última copia válida
for kind in dump files.tar; do
  LATEST_VALID_BACKUP=""
  for f in "${BACKUP_DIR}"/aether-*."${kind}".age; do
    [ -f "$f" ] || continue
    [ -s "$f" ] || continue
    LATEST_VALID_BACKUP="$f"
  done

  if [ -n "$LATEST_VALID_BACKUP" ]; then
    find "${BACKUP_DIR:-/}" -maxdepth 1 -name "aether-*.${kind}.age" -type f -mtime +"$BACKUP_RETENTION_DAYS" | while IFS= read -r old_backup; do
      [ -f "$old_backup" ] || continue
      if [ "$old_backup" != "$LATEST_VALID_BACKUP" ]; then
        echo "Retención: eliminando copia antigua $(basename "$old_backup")..."
        rm -f "$old_backup" "${old_backup}.sha256"
      fi
    done
  fi
done

# Limpiar archivos .sha256 huérfanos si existieran
for sha in "${BACKUP_DIR}"/aether-*.dump.age.sha256 "${BACKUP_DIR}"/aether-*.files.tar.age.sha256; do
  [ -f "$sha" ] || continue
  base_dump="${sha%.sha256}"
  if [ ! -f "$base_dump" ]; then
    rm -f "$sha"
  fi
done

run_rclone() {
  timeout -k 30 1800 rclone "$@" --contimeout 30s --timeout 2m --retries 3 --retries-sleep 10s
}

prune_remote() {
  kind="$1"
  current="$2"
  run_rclone delete "$REMOTE" --max-depth 1 --min-age "${REMOTE_RETENTION_DAYS}d" \
    --filter "- /${current}" --filter "- /${current}.sha256" \
    --filter "+ /aether-*.${kind}.age" --filter "+ /aether-*.${kind}.age.sha256" --filter '- **' \
    || echo "Aviso: no se pudo aplicar la retención de ${kind} en ${REMOTE}." >&2
}

# Subir la copia al destino externo. Si falla, la copia local ya está guardada.
if [ -n "$REMOTE" ]; then
  case "$REMOTE" in
    *:*) ;;
    *) echo "Error: BACKUP_REMOTE debe tener formato <remoto>:<ruta>." >&2; exit 1 ;;
  esac
  REMOTE="${REMOTE%/}"
  case "$REMOTE_RETENTION_DAYS" in
    ''|*[!0-9]*) echo "Error: BACKUP_REMOTE_RETENTION_DAYS debe ser un número entero." >&2; exit 1 ;;
  esac

  if [ "${REMOTE%%:*}" = gdrive ]; then
    export RCLONE_CONFIG_GDRIVE_CLIENT_ID="${BACKUP_GDRIVE_CLIENT_ID:-${RCLONE_CONFIG_GDRIVE_CLIENT_ID:-}}"
    export RCLONE_CONFIG_GDRIVE_CLIENT_SECRET="${BACKUP_GDRIVE_CLIENT_SECRET:-${RCLONE_CONFIG_GDRIVE_CLIENT_SECRET:-}}"
    export RCLONE_CONFIG_GDRIVE_TOKEN="${BACKUP_GDRIVE_TOKEN:-${RCLONE_CONFIG_GDRIVE_TOKEN:-}}"
  fi

  UPLOAD_LIST="${STATUS_DIR}/upload.list"
  {
    printf '%s\n' "$BASENAME" "${BASENAME}.sha256"
    if [ -n "$FILES_BASENAME" ]; then
      printf '%s\n' "$FILES_BASENAME" "${FILES_BASENAME}.sha256"
    fi
  } > "$UPLOAD_LIST"
  if ! run_rclone copy "${BACKUP_DIR:-/}" "$REMOTE" --files-from "$UPLOAD_LIST"; then
    echo "Error: No se pudo subir el lote a ${REMOTE}. Las copias locales siguen en ${BACKUP_DIR:-/}." >&2
    exit 1
  fi

  # Purgar cada tipo solo si su copia y su suma estaban en el lote subido.
  if [ "$REMOTE_RETENTION_DAYS" -gt 0 ]; then
    prune_remote dump "$BASENAME"
    if [ -n "$FILES_BASENAME" ]; then
      prune_remote files.tar "$FILES_BASENAME"
    fi
  fi
  echo "Copia subida a ${REMOTE}."
fi

# Calcular duración y tamaño de la copia
END_TIME="$(date +%s)"
DURATION=$((END_TIME - START_TIME))
FILE_SIZE="$(wc -c < "$TARGET_FILE" | tr -d ' ')"

# Línea final informativa (sin contraseñas ni datos)
if [ "$FILES_FAILED" -eq 1 ]; then
  echo "Volcado guardado en ${BASENAME} (${FILE_SIZE} bytes, duración: ${DURATION}s). Falló la copia de ficheros." >&2
  exit 1
fi
echo "Copia completada con éxito: ${BASENAME} (${FILE_SIZE} bytes, duración: ${DURATION}s)${FILES_BASENAME:+, ficheros en ${FILES_BASENAME}}"

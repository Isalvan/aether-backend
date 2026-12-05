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
if [ ! -d "$BACKUP_DIR" ]; then
  mkdir -p "$BACKUP_DIR" 2>/dev/null || {
    echo "Error: El directorio '$BACKUP_DIR' no existe y no se pudo crear." >&2
    exit 1
  }
fi

if [ ! -w "$BACKUP_DIR" ]; then
  echo "Error: El directorio '$BACKUP_DIR' no tiene permisos de escritura." >&2
  exit 1
fi

# Exportar variables de conexión para herramientas de PostgreSQL
export PGHOST PGPORT PGDATABASE PGUSER PGPASSWORD

TIMESTAMP="$(date -u +%Y%m%dT%H%M%SZ)"
BASENAME="aether-${TIMESTAMP}.dump.age"
TARGET_FILE="${BACKUP_DIR}/${BASENAME}"
PARTIAL_FILE="${BACKUP_DIR}/${BASENAME}.partial"
SHA_FILE="${TARGET_FILE}.sha256"

START_TIME="$(date +%s)"
STATUS_DIR="$(mktemp -d)"

cleanup() {
  if [ -f "$PARTIAL_FILE" ]; then
    rm -f "$PARTIAL_FILE" 2>/dev/null || true
  fi
  if [ -n "${STATUS_DIR:-}" ] && [ -d "$STATUS_DIR" ]; then
    rm -rf "$STATUS_DIR" 2>/dev/null || true
  fi
}
trap cleanup EXIT INT TERM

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

# Renombrar únicamente tras validar la tubería completa y el tamaño
mv "$PARTIAL_FILE" "$TARGET_FILE"

# Generar fichero .sha256 junto a la copia con la suma del fichero cifrado
(
  cd "$BACKUP_DIR"
  sha256sum "$BASENAME" > "${BASENAME}.sha256"
)

if [ ! -s "$SHA_FILE" ]; then
  echo "Error: No se pudo generar el archivo de verificación SHA256." >&2
  rm -f "$TARGET_FILE" "$SHA_FILE"
  exit 1
fi

# Copia de los ficheros subidos (iconos, imágenes...): tar cifrado con la misma clave, aparte del volcado.
# Va después del volcado para que un fallo aquí no impida guardar la base de datos.
FILES_BASENAME=""
if [ -d "$FILES_DIR" ] && [ -n "$(ls -A "$FILES_DIR" 2>/dev/null)" ]; then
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
    echo "Error: Falló la copia de los ficheros (tar=$TAR_STATUS, age=$FILES_AGE_STATUS). La base de datos sí quedó copiada en ${BASENAME}." >&2
    rm -f "$FILES_PARTIAL"
    exit 1
  fi
  mv "$FILES_PARTIAL" "$FILES_TARGET"
  (
    cd "$BACKUP_DIR"
    sha256sum "$FILES_BASENAME" > "${FILES_BASENAME}.sha256"
  )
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
    find "$BACKUP_DIR" -maxdepth 1 -name "aether-*.${kind}.age" -type f -mtime +"$BACKUP_RETENTION_DAYS" | while IFS= read -r old_backup; do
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

# Subir la copia al destino externo. Va al final: si falla, la copia local ya está guardada y el error se ve en el log.
if [ -n "$REMOTE" ]; then
  case "$REMOTE_RETENTION_DAYS" in
    ''|*[!0-9]*) echo "Error: BACKUP_REMOTE_RETENTION_DAYS debe ser un número entero." >&2; exit 1 ;;
  esac
  for upload in "$BASENAME" "${BASENAME}.sha256" ${FILES_BASENAME:+"$FILES_BASENAME" "${FILES_BASENAME}.sha256"}; do
    if ! rclone copyto --retries 3 --low-level-retries 5 "${BACKUP_DIR}/${upload}" "${REMOTE%/}/${upload}"; then
      echo "Error: No se pudo subir ${upload} a ${REMOTE}. La copia local sigue en ${BACKUP_DIR}." >&2
      exit 1
    fi
  done
  # Retención remota: nunca deja el destino sin copias (solo borra si queda alguna más reciente).
  if [ "$REMOTE_RETENTION_DAYS" -gt 0 ]; then
    rclone delete --min-age "${REMOTE_RETENTION_DAYS}d" --include "aether-*" "${REMOTE%/}" \
      || echo "Aviso: no se pudo aplicar la retención en ${REMOTE}." >&2
  fi
  echo "Copia subida a ${REMOTE}."
fi

# Calcular duración y tamaño de la copia
END_TIME="$(date +%s)"
DURATION=$((END_TIME - START_TIME))
FILE_SIZE="$(wc -c < "$TARGET_FILE" | tr -d ' ')"

# Línea final informativa (sin contraseñas ni datos)
echo "Copia completada con éxito: ${BASENAME} (${FILE_SIZE} bytes, duración: ${DURATION}s)${FILES_BASENAME:+, ficheros en ${FILES_BASENAME}}"

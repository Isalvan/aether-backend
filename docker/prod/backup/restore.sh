#!/bin/sh
set -eu

# Comprobar argumentos
if [ "$#" -lt 2 ]; then
  echo "Uso: $0 <fichero.dump.age> <base_de_datos_destino> [--force-overwrite-production]" >&2
  exit 1
fi

DUMP_FILE="$1"
TARGET_DB="$2"
FORCE_FLAG="${3:-}"

# El nombre de destino se usa en consultas SQL: solo se admite un identificador simple.
case "$TARGET_DB" in
  ''|[!a-z_]*|*[!a-z0-9_]*)
    echo "Error: el nombre de la base de destino solo admite minúsculas, cifras y guion bajo, y no puede empezar por cifra." >&2
    exit 1
    ;;
esac

# Cargar variables con soporte nativo de PG* y respaldo en DB_*
PGHOST="${PGHOST:-${DB_HOST:-}}"
PGPORT="${PGPORT:-${DB_PORT:-5432}}"
PGDATABASE="${PGDATABASE:-${DB_DATABASE:-}}"
PGUSER="${PGUSER:-${DB_USERNAME:-}}"
PGPASSWORD="${PGPASSWORD:-${DB_PASSWORD:-}}"
BACKUP_AGE_IDENTITY_FILE="${BACKUP_AGE_IDENTITY_FILE:-}"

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

if [ -z "$BACKUP_AGE_IDENTITY_FILE" ]; then
  echo "Error: BACKUP_AGE_IDENTITY_FILE no está definido." >&2
  exit 1
fi

# Validar existencia y permisos de lectura de ficheros
if [ ! -f "$DUMP_FILE" ]; then
  echo "Error: El archivo de copia '$DUMP_FILE' no existe." >&2
  exit 1
fi

if [ ! -r "$DUMP_FILE" ]; then
  echo "Error: El archivo de copia '$DUMP_FILE' no se puede leer." >&2
  exit 1
fi

if [ ! -f "$BACKUP_AGE_IDENTITY_FILE" ]; then
  echo "Error: El archivo de clave privada age '$BACKUP_AGE_IDENTITY_FILE' no existe." >&2
  exit 1
fi

if [ ! -r "$BACKUP_AGE_IDENTITY_FILE" ]; then
  echo "Error: El archivo de clave privada age '$BACKUP_AGE_IDENTITY_FILE' no se puede leer." >&2
  exit 1
fi

# Protección estricta contra sobreescritura accidental de la base de datos de producción
if [ "$TARGET_DB" = "$PGDATABASE" ]; then
  if [ "$FORCE_FLAG" != "--force-overwrite-production" ]; then
    echo "Error: La base de datos destino coincide con la de producción ('$PGDATABASE')." >&2
    echo "Para forzar la sobreescritura debe pasarse --force-overwrite-production como tercer argumento." >&2
    exit 1
  fi
  echo "ADVERTENCIA: Sobreescribiendo la base de datos de producción '$TARGET_DB' por indicación explícita." >&2
fi

# Comprobar suma SHA256 si el archivo .sha256 existe
SHA_FILE="${DUMP_FILE}.sha256"
if [ -f "$SHA_FILE" ]; then
  echo "Comprobando suma SHA256 del fichero de copia..."
  DUMP_DIR="$(dirname "$DUMP_FILE")"
  DUMP_BASE="$(basename "$DUMP_FILE")"
  SHA_BASE="$(basename "$SHA_FILE")"

  VERIFIED=0
  if (cd "$DUMP_DIR" && sha256sum -c "$SHA_BASE" >/dev/null 2>&1); then
    VERIFIED=1
  else
    EXPECTED_HASH="$(awk '{print $1}' "$SHA_FILE")"
    ACTUAL_HASH="$(sha256sum "$DUMP_FILE" | awk '{print $1}')"
    if [ -n "$EXPECTED_HASH" ] && [ "$EXPECTED_HASH" = "$ACTUAL_HASH" ]; then
      VERIFIED=1
    fi
  fi

  if [ "$VERIFIED" -ne 1 ]; then
    echo "Error: La comprobación SHA256 para '$DUMP_FILE' ha fallado." >&2
    exit 1
  fi
  echo "Suma SHA256 verificada correctamente."
fi

# Exportar variables de conexión para clientes de PostgreSQL
export PGHOST PGPORT PGDATABASE PGUSER PGPASSWORD

# Crear la base de datos destino si no existe (usando createdb)
DB_EXISTS=$(psql -h "$PGHOST" -p "$PGPORT" -U "$PGUSER" -d "$PGDATABASE" -tAc "SELECT 1 FROM pg_database WHERE datname = '$TARGET_DB';" 2>/dev/null || true)
if [ "$DB_EXISTS" != "1" ]; then
  echo "Creando base de datos destino '$TARGET_DB'..."
  createdb -h "$PGHOST" -p "$PGPORT" -U "$PGUSER" "$TARGET_DB"
else
  echo "Base de datos destino '$TARGET_DB' ya existente: su contenido se sustituye por el de la copia."
fi

# Todo en una sola transacción: o la base queda como la copia, o queda como estaba.
# Si la base ya existía, cada objeto se elimina antes de recrearlo.
RESTORE_FLAGS="--single-transaction"
if [ "$DB_EXISTS" = "1" ]; then
  RESTORE_FLAGS="$RESTORE_FLAGS --clean --if-exists"
fi

# Descifrar con age y restaurar con pg_restore controlando códigos de salida
STATUS_DIR="$(mktemp -d)"
AGE_STATUS_FILE="${STATUS_DIR}/age.status"

cleanup() {
  if [ -n "${STATUS_DIR:-}" ] && [ -d "$STATUS_DIR" ]; then
    rm -rf "$STATUS_DIR" 2>/dev/null || true
  fi
}
trap cleanup EXIT INT TERM

echo "Descifrando copia y restaurando en '$TARGET_DB'..."
set +e
(
  set +e
  age -d -i "$BACKUP_AGE_IDENTITY_FILE" "$DUMP_FILE"
  echo "$?" > "$AGE_STATUS_FILE"
) | pg_restore -h "$PGHOST" -p "$PGPORT" -U "$PGUSER" \
    --no-owner --no-privileges --exit-on-error $RESTORE_FLAGS --dbname="$TARGET_DB" > /dev/null
RESTORE_STATUS=$?
set -e

AGE_STATUS=1
if [ -f "$AGE_STATUS_FILE" ]; then
  AGE_STATUS="$(cat "$AGE_STATUS_FILE")"
fi

if [ "$AGE_STATUS" -ne 0 ] || [ "$RESTORE_STATUS" -ne 0 ]; then
  echo "Error: Falló la restauración (age=$AGE_STATUS, pg_restore=$RESTORE_STATUS)." >&2
  exit 1
fi

echo "Restauración completada con éxito."
echo ""
echo "=== Verificación de la restauración en '$TARGET_DB' ==="

# 1. Número de tablas restauradas
TABLE_COUNT=$(psql -h "$PGHOST" -p "$PGPORT" -U "$PGUSER" -d "$TARGET_DB" -tAc "SELECT count(*) FROM pg_tables WHERE schemaname = 'public';" 2>/dev/null || echo "0")
echo "Tablas restauradas: $TABLE_COUNT"

# 2. Recuento de filas de tablas clave (si existen)
echo "Recuento de filas:"
for tbl in users audit_entries outbox_messages notifications; do
  EXISTS=$(psql -h "$PGHOST" -p "$PGPORT" -U "$PGUSER" -d "$TARGET_DB" -tAc "SELECT to_regclass('public.$tbl') IS NOT NULL;" 2>/dev/null || echo "f")
  if [ "$EXISTS" = "t" ]; then
    COUNT=$(psql -h "$PGHOST" -p "$PGPORT" -U "$PGUSER" -d "$TARGET_DB" -tAc "SELECT count(*) FROM \"$tbl\";" 2>/dev/null || echo "0")
    echo "  - $tbl: $COUNT"
  else
    echo "  - $tbl: (no existe)"
  fi
done

# 3. Versión de la última migración
MIGRATIONS_EXISTS=$(psql -h "$PGHOST" -p "$PGPORT" -U "$PGUSER" -d "$TARGET_DB" -tAc "SELECT to_regclass('public.migrations') IS NOT NULL;" 2>/dev/null || echo "f")
if [ "$MIGRATIONS_EXISTS" = "t" ]; then
  LAST_MIGRATION=$(psql -h "$PGHOST" -p "$PGPORT" -U "$PGUSER" -d "$TARGET_DB" -tAc "SELECT migration FROM migrations ORDER BY id DESC LIMIT 1;" 2>/dev/null || true)
  if [ -n "$LAST_MIGRATION" ]; then
    echo "Última migración: $LAST_MIGRATION"
  else
    echo "Última migración: (sin registros)"
  fi
else
  echo "Última migración: (tabla migrations no existe)"
fi
echo "=========================================================="

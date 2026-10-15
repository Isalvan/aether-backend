#!/bin/sh
# Entorno local de pruebas: una base por proceso de las pruebas en paralelo
# (aether_backend_testing_test_1 ... _N), con los mismos permisos limitados que
# aether_backend_testing. El usuario de pruebas no puede crear bases, así que
# se crean aquí de antemano. Idempotente: se puede repetir sin efectos.
#
# Volumen ya existente:
#   docker compose exec -T postgres sh < docker/postgres/init-testing-parallel.sh
set -eu

processes="${AETHER_TEST_DATABASES:-16}"
psql_admin() {
    psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" "$@"
}

i=1
while [ "$i" -le "$processes" ]; do
    db="aether_backend_testing_test_$i"

    if [ -z "$(psql_admin -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname = '$db'")" ]; then
        psql_admin -d postgres -c "CREATE DATABASE $db"
    fi

    psql_admin -d postgres -c "GRANT CONNECT ON DATABASE $db TO aether_testing_user"
    psql_admin -d "$db" <<SQL
GRANT USAGE, CREATE ON SCHEMA public TO aether_testing_user;
GRANT SELECT, INSERT, UPDATE, DELETE, REFERENCES, TRIGGER ON ALL TABLES IN SCHEMA public TO aether_testing_user;
GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO aether_testing_user;
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE, REFERENCES, TRIGGER ON TABLES TO aether_testing_user;
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO aether_testing_user;
SQL

    i=$((i + 1))
done

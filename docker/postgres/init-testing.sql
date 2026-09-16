-- Entorno local de pruebas. No reutilizar estas credenciales fuera de desarrollo.
CREATE USER aether_testing_user WITH PASSWORD 'testing_only_secret' NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT;
CREATE DATABASE aether_backend_testing OWNER postgres;
GRANT CONNECT ON DATABASE aether_backend_testing TO aether_testing_user;

\connect aether_backend_testing

GRANT USAGE, CREATE ON SCHEMA public TO aether_testing_user;
GRANT SELECT, INSERT, UPDATE, DELETE, REFERENCES, TRIGGER ON ALL TABLES IN SCHEMA public TO aether_testing_user;
GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO aether_testing_user;
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE, REFERENCES, TRIGGER ON TABLES TO aether_testing_user;
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO aether_testing_user;

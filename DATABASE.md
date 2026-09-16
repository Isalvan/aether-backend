# Persistencia: implementación y objetivo

Revisión: 2026-09-16. El esquema implementado se obtiene de database/migrations. El [diseño detallado](docs/database/database.md) describe el objetivo futuro; no acredita tablas ya creadas en ningún entorno.

## Migraciones existentes

Cuatro migraciones crean nueve tablas: users, password_reset_tokens, sessions, cache, cache_locks, jobs, job_batches, failed_jobs e invitations.

### users

UUIDv7 generado por HasUuidV7. Campos: name, email, avatar_url nullable, password nullable con cast hash, email_verified_at, status, role, last_login_at, remember_token, timestamps y deleted_at.

- Estado por defecto active; CHECK permite active, disabled, deleted.
- Rol por defecto user; CHECK permite user, admin.
- Índice único LOWER(TRIM(email)), incluso para cuentas con soft delete.
- El borrado lógico sincroniza estado deleted; la restauración actual devuelve active.
- No hay todavía gestión completa de sesiones o permisos alrededor de estas transiciones.

### invitations

UUIDv7, correo normalizado, token_hash único, creador opcional, aceptante opcional, expiración, aceptación, revocación y timestamps. Índice único parcial de correo mientras aceptación y revocación sean nulas. La expiración no forma parte del predicado: crear una invitación revoca las anteriores no consumidas.

La FK del creador usa cascade ante borrado físico; la del aceptante usa set null. Revisar conservación de auditoría antes de purga. Aceptar bloquea la fila en una transacción, pero recibe una cuenta ya existente.

### Tablas del framework

sessions.user_id es UUID nullable e indexado, sin FK declarada. No dar por cifrado el payload: depende de SESSION_ENCRYPT, cuyo valor por defecto en configuración es false. .env.example selecciona Redis para sesiones, aunque exista la tabla SQL.

Las tablas técnicas mantienen las claves del framework; UUIDv7 se aplica a entidades de dominio, no obliga a rehacer toda tabla interna.

## Convenciones objetivo

PostgreSQL conserva datos canónicos; Redis contiene datos temporales, caché y sesiones; RabbitMQ transporta eventos. No sustituyen la persistencia de negocio. Flowt usa dinero en unidades mínimas con moneda, nunca float. Instantes UTC y diseño con TIMESTAMPTZ; fechas de calendario separadas.

Las migraciones actuales usan timestamp/timestamps. No afirmar que ya cumplen todos los tipos del diseño futuro.

## Diferencias por resolver

| Diseño | Implementación | Tratamiento |
| --- | --- | --- |
| password_hash / display_name | password / name | D-02; no renombrar sin decisión y migración |
| pending | No existe | D-01; definir transiciones |
| Correo único solo no borrados | Único también tras soft delete | D-02; definir recuperación/reutilización |
| TIMESTAMPTZ | timestamp de Laravel | Revisar por tarea antes de migrar datos |
| Tablas Platform/Flowt/Zenith | Núcleo e invitaciones | Construcción incremental |

Consultar [decisiones](docs/decisions/README.md). Primero aislar la base de pruebas según [desarrollo](docs/DEVELOPMENT.md); no ejecutar RefreshDatabase contra datos locales.

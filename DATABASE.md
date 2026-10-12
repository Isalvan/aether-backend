# Persistencia: implementación y objetivo

Revisión: 2026-10-12. El esquema implementado se obtiene de `database/migrations`. El [diseño detallado](docs/database/database.md) describe el objetivo futuro; no acredita tablas ya creadas en ningún entorno.

## Migraciones existentes

Ocho migraciones en `database/migrations` crean once tablas: `users`, `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `invitations`, `personal_access_tokens` y `audit_entries`.

### users

UUIDv7 generado por `HasUuidV7`. Campos: `name`, `email`, `avatar_url` nullable, `password` nullable con cast hash, `email_verified_at`, `status`, `role`, `session_version`, `last_login_at`, `remember_token`, timestamps y `deleted_at`.

- Estado por defecto `active`; CHECK permite `active`, `disabled`, `deleted`.
- Rol por defecto `user`; CHECK permite `user`, `admin`.
- Índice único parcial en PostgreSQL: `CREATE UNIQUE INDEX users_email_unique ON users (LOWER(TRIM(email))) WHERE deleted_at IS NULL;`, lo que permite reutilizar el correo tras borrado lógico según la decisión D-02 (ADR-0001).
- El borrado lógico sincroniza el estado a `deleted` e incrementa `session_version`; restaurar una cuenta eliminada la sitúa en estado `disabled` e incrementa `session_version`, requiriendo ser habilitada explícitamente (decisión de Fase 2, ADR-0002).
- La invalidación de sesiones previas ante cuentas deshabilitadas, eliminadas o cambios de rol se realiza mediante el incremento de `session_version`.

### invitations

UUIDv7, correo normalizado, `token_hash` único (SHA-256), creador opcional (`invited_by_user_id`), aceptante opcional (`accepted_by_user_id`), expiración (`expires_at`), aceptación (`accepted_at`), revocación (`revoked_at`) y timestamps.

- Índice único parcial de correo mientras aceptación y revocación sean nulas.
- Crear una nueva invitación revoca automáticamente las anteriores no consumidas para el mismo correo.
- La clave foránea del creador usa `cascade` ante borrado físico; la del aceptante usa `set null`.
- El consumo de la invitación se realiza de forma atómica dentro de una transacción con bloqueo pesimista de fila (`lockForUpdate()`) para prevenir condiciones de carrera.

### audit_entries

UUIDv7 generado por `HasUuidV7`. Registro relacional e inmutable de acciones administrativas y de identidad sensibles (ADR-0002).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `actor_user_id`: UUID nullable, clave foránea referenciando a `users.id` (`withTrashed()`). Nulo cuando la acción es ejecutada por el sistema.
  - `actor_type`: cadena (`user` o `system`).
  - `action`: cadena jerárquica con formato `modulo.recurso.verbo` (por ejemplo, `identity.user.disabled`, `identity.user.role_changed`, `identity.invitation.created`).
  - `target_type`: cadena nullable con el tipo polimórfico del objetivo (por ejemplo, `Platform\Identity\Models\User`).
  - `target_id`: UUID nullable del objetivo auditado.
  - `result`: cadena con el resultado de la acción (`success` o `failure`).
  - `metadata`: JSON con contexto mínimo de la operación; validación estricta que prohíbe claves sensibles (`password`, `token`, `secret`, `cookie`, `authorization`).
  - `ip_address`: cadena nullable con la dirección IP del cliente (hasta 45 caracteres).
  - `created_at`: timestamp de creación; inmutable (`UPDATED_AT = null`).
- **Restricciones**: Inmutabilidad garantizada a nivel de modelo Eloquent (`updating` y `deleting` lanzan `LogicException`). No se permite la modificación ni el borrado de entradas registradas. Transaccional: la inserción se ejecuta en la misma transacción que el cambio auditado; si la auditoría falla, se produce rollback de la operación.
- **Índices**: Índices para optimizar las consultas y filtros de `/api/v1/admin/audit`: ordenación cronológica descendente (`created_at` desc, `id` desc), búsqueda por `action` (coincidencia exacta y prefijo mediante `starts_with`), `actor_user_id`, `actor_type`, `result`, y `[target_type, target_id]` para relaciones polimórficas.

### Tablas del framework

- `sessions`: `user_id` es UUID nullable e indexado, sin clave foránea declarada. En desarrollo, `.env.example` selecciona Redis para sesiones, aunque exista la tabla SQL.
- `personal_access_tokens`: tabla publicada por Laravel Sanctum v4 para soporte de tokens de API.
- `password_reset_tokens`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`: tablas técnicas del framework con sus tipos nativos. UUIDv7 se aplica a entidades de dominio, sin alterar la estructura estándar del framework.

## Convenciones objetivo

PostgreSQL conserva los datos canónicos; Redis contiene datos temporales, caché y sesiones; RabbitMQ transporta eventos de integración. Flowt usa dinero en unidades mínimas enteras con moneda (nunca float). Instantes en UTC y diseño con `TIMESTAMPTZ`; fechas de calendario separadas.

Las migraciones actuales usan `timestamp`/`timestamps` del framework. No asumir que cumplen de antemano todos los tipos del diseño futuro.

## Diferencias por resolver

| Diseño | Implementación | Tratamiento |
| --- | --- | --- |
| password_hash / display_name | password / name | D-02; no renombrar sin decisión y migración |
| pending | No existe | D-01 (ADR-0001); reservado para activación futura |
| Correo único solo no borrados | Implementado (índice parcial `WHERE deleted_at IS NULL`) | Resuelto en D-02 (ADR-0001) |
| TIMESTAMPTZ | timestamp de Laravel | Revisar por tarea antes de migrar datos |
| Tablas Platform/Flowt/Zenith | Núcleo, invitaciones y auditoría | Construcción incremental por fases |

Consultar [decisiones](docs/decisions/README.md). El aislamiento de pruebas está implementado y verificado en la base `aether_backend_testing` con guardia en `tests/bootstrap.php`; nunca ejecutar `RefreshDatabase` contra la base de desarrollo.

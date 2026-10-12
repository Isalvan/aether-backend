# Persistencia: implementación y objetivo

Revisión: 2026-10-12. El esquema implementado se obtiene de `database/migrations`. El [diseño detallado](docs/database/database.md) describe el objetivo futuro; no acredita tablas ya creadas en ningún entorno.

## Migraciones existentes

Ocho migraciones base, las migraciones de aplicaciones y la migración de identidades de Platform gestionan las tablas del sistema: `users`, `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `invitations`, `personal_access_tokens`, `audit_entries`, `applications`, `user_applications` y `user_identities`.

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

### applications

UUIDv7 generado por `HasUuidV7`. Catálogo central de aplicaciones registradas en la plataforma (Fase 3, ADR-0003).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `key`: identificador alfanumérico estable, único e inmutable (`^[a-z][a-z0-9-]{1,31}$`, máx. 32 caracteres; por ejemplo, `flowt`, `zenith`).
  - `name`: cadena obligatoria con el nombre público de la aplicación (máx. 100 caracteres).
  - `description`: texto descriptivo nullable (máx. 1000 caracteres).
  - `icon_url`: URL nullable del icono o logotipo de la aplicación.
  - `frontend_url`: URL nullable de la interfaz de usuario de la aplicación.
  - `version`: cadena nullable que indica la versión desplegada (máx. 32 caracteres).
  - `status`: cadena con el estado de la aplicación (`active`, `development`, `disabled`). Por defecto `development`. Restricción CHECK.
  - `availability`: cadena que define la disponibilidad (`everyone`, `restricted`). Por defecto `restricted`. Restricción CHECK.
  - `is_mandatory`: booleano que define si la aplicación es obligatoria para los usuarios con acceso. Por defecto `false`.
  - `public_config`: objeto JSON (por defecto `{}`), almacena parámetros de configuración pública y no sensible legibles por el cliente.
  - `created_at`, `updated_at`: timestamps del framework.
- **Restricciones e índices**: Índice único sobre `key`. Restricciones CHECK para validar `status` y `availability`. No existe borrado físico de aplicaciones (`DELETE`): la retirada o deshabilitación se gestiona marcando `status = 'disabled'`.

### user_applications

UUIDv7 generado por `HasUuidV7`. Tabla relacional que gestiona las concesiones explícitas de acceso y el estado de activación individual de cada aplicación por usuario (Fase 3, ADR-0003).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con borrado en cascada (`cascade`).
  - `application_id`: UUIDv7, clave foránea referenciando a `applications.id` con borrado en cascada (`cascade`).
  - `granted_at`: timestamp nullable que registra el momento de la concesión administrativa explícita de acceso.
  - `granted_by_user_id`: UUIDv7 nullable, clave foránea referenciando al administrador que otorgó la concesión (`users.id`, `set null`).
  - `activated_at`: timestamp nullable que registra el momento en que el usuario activó ("instaló") la aplicación en su cuenta.
  - `created_at`, `updated_at`: timestamps del framework.
- **Restricciones e índices**: Restricción de unicidad compuesta sobre `(user_id, application_id)` que garantiza una única fila por par usuario-aplicación.
- **Regla de conservación de datos**: Desactivar una aplicación o retirar una concesión administrativa nunca borra filas ni datos de dominio asociados: la operación establece `activated_at = null` o `granted_at = null`, preservando el registro relacional y la integridad de los datos de negocio. No se conceden accesos a cuentas eliminadas (HTTP 409).

### user_identities

UUIDv7 generado por `HasUuidV7`. Almacena las identidades federadas externas vinculadas a las cuentas de usuario de la plataforma (Fase 4, ADR-0004).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `provider`: cadena de texto con el proveedor externo. Restricción CHECK (`provider IN ('google')`).
  - `provider_subject`: identificador alfanumérico estable del proveedor (claim `sub` en Google OAuth); nunca el correo electrónico.
  - `provider_email`: cadena nullable con la dirección de correo reportada por el proveedor.
  - `linked_at`: timestamp que registra el momento en el que se formalizó la vinculación de la identidad.
  - `last_used_at`: timestamp nullable que registra el último momento en el que la identidad se utilizó para iniciar sesión.
  - `created_at`, `updated_at`: timestamps del framework.
- **Restricciones e índices**:
  - Restricción de unicidad compuesta sobre `(provider, provider_subject)`: garantiza que una identidad remota no pueda estar vinculada a más de una cuenta a la vez.
  - Restricción de unicidad compuesta sobre `(user_id, provider)`: garantiza que un usuario de la plataforma disponga como máximo de una única identidad por proveedor externo.
  - Restricción CHECK en base de datos: `CHECK (provider IN ('google'))`.
  - Clave foránea `restrictOnDelete`: impide el borrado físico de usuarios que mantengan identidades asociadas.

### password_reset_tokens

Tabla estándar del framework Laravel (`email`, `token`, `created_at`) con clave primaria sobre `email`. En Platform se utiliza mediante el broker de contraseñas de Laravel para el restablecimiento de contraseñas mediante tokens de un solo uso emitidos administrativamente (Fase 4, ADR-0004):
- **Almacenamiento seguro**: Almacena únicamente el hash criptográfico SHA-256 del token emitido; el token en claro de 64 caracteres se devuelve exclusivamente al administrador emisor (`POST /api/v1/admin/users/{user}/password-reset`) en la respuesta de creación.
- **Caducidad e invalidación**: Válido durante el tiempo configurado en `config('platform.auth.password_reset_ttl_minutes')` (por defecto 60 minutos). Emitir un nuevo token para el mismo usuario invalida y sobrescribe de forma automática el anterior.
- **Consumo de un solo uso**: Al utilizar el token en `POST /api/v1/auth/password/reset`, se valida su correspondencia y vigencia, se actualiza la contraseña del usuario, se incrementa `session_version` (revocando todas las sesiones activas en todos los dispositivos) y se elimina el registro de la tabla en la misma operación, impidiendo cualquier reutilización.
- **Sin envíos automáticos de correo**: Dado que la plataforma no integra pasarelas salientes de correo en esta fase (ADR-0001), el administrador proporciona el token al usuario legítimo a través de un canal seguro alternativo.

### Tablas del framework

- `sessions`: `user_id` es UUID nullable e indexado, sin clave foránea declarada. En desarrollo, `.env.example` selecciona Redis para sesiones, aunque exista la tabla SQL.
- `personal_access_tokens`: tabla publicada por Laravel Sanctum v4 para soporte de tokens de API.
- `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`: tablas técnicas del framework con sus tipos nativos. UUIDv7 se aplica a entidades de dominio, sin alterar la estructura estándar del framework.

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
| Tablas Platform/Flowt/Zenith | Núcleo, invitaciones, auditoría y aplicaciones | Construcción incremental por fases |

Consultar [decisiones](docs/decisions/README.md). El aislamiento de pruebas está implementado y verificado en la base `aether_backend_testing` con guardia en `tests/bootstrap.php`; nunca ejecutar `RefreshDatabase` contra la base de desarrollo.

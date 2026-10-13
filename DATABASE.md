# Persistencia: implementación y objetivo

Revisión: 2026-10-12. El esquema implementado se obtiene de `database/migrations`. El [diseño detallado](docs/database/database.md) describe el objetivo futuro; no acredita tablas ya creadas en ningún entorno.

## Migraciones existentes

Ocho migraciones base, las migraciones de aplicaciones, la migración de identidades de Platform y las migraciones de mensajería y notificaciones gestionan las tablas del sistema: `users`, `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `invitations`, `personal_access_tokens`, `audit_entries`, `applications`, `user_applications`, `user_identities`, `outbox_messages`, `consumed_messages` y `notifications`.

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

### outbox_messages

UUIDv7 generado por `HasUuidV7`. Almacena los eventos de integración producidos de forma atómica dentro de las transacciones de negocio para su publicación asíncrona garantizada en RabbitMQ mediante el patrón Transactional Outbox (Fase 5, ADR-0005).

- **Campos**:
  - `id`: UUIDv7, clave primaria y a su vez identificador único e inmutable del evento emitido.
  - `event_name`: cadena (VARCHAR 160) con el nombre estable y jerárquico del evento (por ejemplo, `platform.user.registered`, `platform.application.access_granted`, `platform.system.test`).
  - `event_version`: entero corto (SMALLINT), versión del contrato del evento. Restricción CHECK (`event_version > 0`).
  - `producer`: cadena (VARCHAR 60) con el módulo emisor del evento (por ejemplo, `platform`).
  - `aggregate_type`: cadena (VARCHAR 120) que identifica el tipo del agregado de dominio (por ejemplo, `user`, `application`).
  - `aggregate_id`: UUIDv7 del agregado de dominio emisor.
  - `user_id`: UUIDv7 nullable, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `correlation_id`: UUIDv7 que agrupa las peticiones y eventos derivados de una misma operación causal para trazabilidad distribuida.
  - `payload`: objeto JSONB (por defecto `'{}'`) con la carga útil estructurada mínima del evento; contiene identificadores y referencias, prohibiendo estrictamente datos personales, correos y secretos.
  - `occurred_at`: TIMESTAMPTZ, instante en el que ocurrió el hecho de dominio en el sistema.
  - `available_at`: TIMESTAMPTZ, instante a partir del cual el worker de publicación puede seleccionar y emitir el mensaje al broker (permite retrasos y backoff exponencial en reintentos).
  - `published_at`: TIMESTAMPTZ nullable, instante en el que el broker RabbitMQ confirmó la recepción del mensaje; nulo mientras permanezca pendiente de publicación.
  - `attempts`: entero (INTEGER por defecto 0) con el recuento de intentos de publicación ejecutados. Restricción CHECK (`attempts >= 0`).
  - `last_error`: texto nullable (TEXT) con el último error de publicación en el broker, previamente saneado y sin credenciales ni trazas de base de datos.
- **Restricciones e índices**:
  - Restricciones CHECK en base de datos: `outbox_messages_event_version_check` (`event_version > 0`) y `outbox_messages_attempts_check` (`attempts >= 0`).
  - Clave foránea `user_id` con `restrictOnDelete`.
  - Índice compuesto sobre `(event_name, occurred_at)` para filtrado y ordenación cronológica por tipo de evento.
  - Índice sobre `published_at` para optimizar la purga periódica de mensajes ya publicados (`aether:events:prune`).
  - Índice sobre `user_id` para trazabilidad por cuenta.
  - Índice parcial optimizado para el sondeo concurrente de mensajes pendientes de publicación: `CREATE INDEX outbox_messages_pending_index ON outbox_messages (available_at, occurred_at) WHERE published_at IS NULL;`.

### consumed_messages

UUIDv7 generado por `HasUuidV7`. Registro de mensajes de integración consumidos y procesados con éxito por los consumidores de la plataforma, garantizando la idempotencia bajo la semántica de entrega "al menos una vez" (Fase 5, ADR-0005).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `message_id`: UUIDv7 del mensaje consumido (coincidente con el `id` del evento en el sobre / `outbox_messages.id`).
  - `consumer`: cadena (VARCHAR 160) con el nombre canónico del consumidor registrado (por ejemplo, `platform.notifications`, `platform.diagnostics`).
  - `processed_at`: TIMESTAMPTZ, instante en el que se completó el procesamiento del mensaje.
- **Restricciones e índices**:
  - Restricción de unicidad compuesta: `UNIQUE (message_id, consumer)`, que garantiza a nivel de base de datos que un consumidor determinado no procese los efectos secundarios de un mensaje más de una vez. La inserción se ejecuta en la misma transacción PostgreSQL que el efecto de dominio.
  - Índice sobre `processed_at` para facilitar la purga periódica de registros de consumo antiguos (`aether:events:prune`).

### notifications

UUIDv7 generado por `HasUuidV7`. Bandeja de entrada canónica de notificaciones internas dirigidas a los usuarios de la plataforma (Fase 5, ADR-0001, ADR-0005).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `application_id`: UUIDv7 nullable, clave foránea referenciando a `applications.id` con restricción de borrado (`restrictOnDelete`).
  - `type`: cadena (VARCHAR 100) con el código identificador del tipo de notificación (por ejemplo, `application.access_granted`, `system.test`).
  - `title`: cadena obligatoria (VARCHAR 200) con el título legible de la notificación.
  - `body`: texto descriptivo (TEXT) con el contenido o cuerpo del mensaje.
  - `action_url`: texto nullable (TEXT) con el enlace o ruta interna de la aplicación (restringido a rutas relativas internas para evitar redirecciones abiertas).
  - `context`: objeto JSONB (por defecto `'{}'`) con metadatos contextuales no sensibles asociados a la notificación.
  - `read_at`: TIMESTAMPTZ nullable, instante en el que el usuario marcó la notificación como leída; nulo mientras esté sin leer.
  - `created_at`: TIMESTAMPTZ, instante de creación de la notificación.
  - `expires_at`: TIMESTAMPTZ nullable, instante de expiración tras el cual la notificación queda excluida de las consultas y es susceptible de borrado.
- **Restricciones e índices**:
  - Claves foráneas `user_id` y `application_id` con `restrictOnDelete`.
  - Índice sobre `application_id` para consultas filtradas por la aplicación de origen.
  - Índice compuesto para la consulta paginada del buzón: `CREATE INDEX notifications_inbox_index ON notifications (user_id, read_at, created_at DESC);`.
  - Índice parcial para la limpieza y purga periódica de notificaciones expiradas: `CREATE INDEX notifications_expires_at_index ON notifications (expires_at) WHERE expires_at IS NOT NULL;`.

### Tablas del framework

- `sessions`: `user_id` es UUID nullable e indexado, sin clave foránea declarada. En desarrollo, `.env.example` selecciona Redis para sesiones, aunque exista la tabla SQL.
- `personal_access_tokens`: tabla publicada por Laravel Sanctum v4 para soporte de tokens de API.
- `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`: tablas técnicas del framework con sus tipos nativos. UUIDv7 se aplica a entidades de dominio, sin alterar la estructura estándar del framework.

## Convenciones objetivo

PostgreSQL conserva los datos canónicos; Redis contiene datos temporales, caché y sesiones; RabbitMQ transporta eventos de integración. Flowt usa dinero en unidades mínimas enteras con moneda (nunca float). Instantes en UTC y diseño con `TIMESTAMPTZ`; fechas de calendario separadas.

Las migraciones actuales usan `timestamp`/`timestamps` del framework. No asumir que cumplen de antemano todos los tipos del diseño futuro.

## user_preferences

Preferencias comunes de la cuenta (Fase 7.0). Una fila por usuario; si no existe, se aplican los valores por defecto sin guardarlos.

| Columna | Tipo | Reglas |
| --- | --- | --- |
| user_id | UUID | PK y FK a `users` (`restrictOnDelete`) |
| locale | VARCHAR(15) | Por defecto `es-ES`; valores admitidos en `config('platform.accounts.locales')` |
| timezone | VARCHAR(80) | Identificador IANA; por defecto `Europe/Madrid` |
| theme | VARCHAR(20) | `system`, `light` o `dark` (restricción CHECK); por defecto `system` |
| updated_at | TIMESTAMPTZ | Obligatorio |

Coincide con el diseño 5.8 de `docs/database/database.md`. Los ajustes propios de cada aplicación no van en esta tabla.

## Diferencias por resolver

| Diseño | Implementación | Tratamiento |
| --- | --- | --- |
| password_hash / display_name | password / name | D-02; no renombrar sin decisión y migración |
| pending | No existe | D-01 (ADR-0001); reservado para activación futura |
| Correo único solo no borrados | Implementado (índice parcial `WHERE deleted_at IS NULL`) | Resuelto en D-02 (ADR-0001) |
| TIMESTAMPTZ | timestamp de Laravel | Revisar por tarea antes de migrar datos |
| Tablas Platform/Flowt/Zenith | Núcleo, invitaciones, auditoría y aplicaciones | Construcción incremental por fases |
| outbox_messages (diseño 5.12) | producer, correlation_id, available_at | `outbox_messages` añade `producer`, `correlation_id` y `available_at` respecto al diseño preliminar de `docs/database/database.md` (5.12), permitiendo trazabilidad distribuida, módulo emisor explícito y reintentos de publicación con backoff. Resuelto en Fase 5 (ADR-0005) |

Consultar [decisiones](docs/decisions/README.md). El aislamiento de pruebas está implementado y verificado en la base `aether_backend_testing` con guardia en `tests/bootstrap.php`; nunca ejecutar `RefreshDatabase` contra la base de desarrollo.

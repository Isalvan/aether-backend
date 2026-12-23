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
  - `activated_at`: timestamp nullable que registra el momento en que el usuario activó ("instaló") la aplicación en su cuenta, o la abrió por primera vez si está abierta a todas.
  - `blocked_at`: timestamp nullable; el administrador le ha quitado la aplicación. Manda sobre la concesión, la activación y `availability`.
  - `blocked_by_user_id`: UUIDv7 nullable, administrador que se la quitó.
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

### zenith_user_settings

Ajustes y perfil deportivo de entrenamiento en Zenith (Fase 8.1, ADR-0010). Una fila por usuario vinculada a su cuenta; tema, idioma y zona horaria residen en `user_preferences` de Platform.

- **Campos**:
  - `user_id`: UUIDv7, clave primaria y foránea referenciando a `users.id` con borrado en cascada (`cascadeOnDelete`).
  - `weight_unit`: cadena (VARCHAR 10) con la unidad preferida para presentación de pesos. Por defecto `'kg'`. Restricción CHECK (`weight_unit IN ('kg', 'lb')`). Los datos numéricos se almacenan siempre en kilogramos.
  - `distance_unit`: cadena (VARCHAR 10) con la unidad preferida para distancias. Por defecto `'km'`. Restricción CHECK (`distance_unit IN ('km', 'mi')`).
  - `weekly_workout_goal`: entero corto (SMALLINT) con el objetivo semanal de entrenamientos. Por defecto 4. Restricción CHECK (`weekly_workout_goal BETWEEN 1 AND 7`).
  - `height_cm`: decimal (DECIMAL 5,1) nullable con la altura en centímetros (hasta un decimal). Restricción CHECK (`height_cm IS NULL OR (height_cm > 0 AND height_cm <= 300)`).
  - `birth_date`: fecha (DATE) nullable con la fecha de nacimiento.
  - `target_weight_kg`: decimal (DECIMAL 6,2) nullable con el peso objetivo en kilogramos. Restricción CHECK (`target_weight_kg IS NULL OR (target_weight_kg > 0 AND target_weight_kg <= 1000)`).
  - `goal`: cadena nullable (VARCHAR 200) con el objetivo de entrenamiento del usuario.
  - `injuries`: texto nullable (TEXT) con el historial o notas de lesiones.
  - `description`: texto nullable (TEXT) con notas adicionales o descripción del perfil deportivo.
  - `effort_scale`: cadena (VARCHAR 20) con la escala preferida de percepción del esfuerzo. Por defecto `'rpe'`. Restricción CHECK (`effort_scale IN ('rpe', 'rir')`).
  - `internal_reminders_enabled`: booleano para habilitar recordatorios internos. Por defecto `false`.
  - `reminder_time`: hora (TIME) nullable para recordatorios planificados.
  - `available_days`: array de enteros cortos (SMALLINT[]) nullable en PostgreSQL con los días disponibles de la semana (0 domingo a 6 sábado). Restricción CHECK (`available_days IS NULL OR available_days <@ ARRAY[0,1,2,3,4,5,6]::smallint[]`).
  - `reminder_days`: array de enteros cortos (SMALLINT[]) nullable en PostgreSQL con los días configurados para recordatorios (0 domingo a 6 sábado). Restricción CHECK (`reminder_days IS NULL OR reminder_days <@ ARRAY[0,1,2,3,4,5,6]::smallint[]`). Sin días (`NULL`) el recordatorio es diario; una lista vacía no avisa nunca.
  - `last_reminder_on`: fecha (DATE) nullable, día local del último recordatorio enviado (Fase 9.4). Uso interno: limita el recordatorio a uno por día y no se expone en la API.
  - `created_at`, `updated_at`: TIMESTAMPTZ (`timestampsTz`).
- **Restricciones e índices**:
  - Clave primaria `user_id` con clave foránea `cascadeOnDelete` sobre `users.id`.
  - Restricciones CHECK en base de datos:
    - `zenith_user_settings_weight_unit_check`: `weight_unit IN ('kg', 'lb')`.
    - `zenith_user_settings_distance_unit_check`: `distance_unit IN ('km', 'mi')`.
    - `zenith_user_settings_goal_check`: `weekly_workout_goal BETWEEN 1 AND 7`.
    - `zenith_user_settings_effort_scale_check`: `effort_scale IN ('rpe', 'rir')`.
    - `zenith_user_settings_height_check`: `height_cm IS NULL OR (height_cm > 0 AND height_cm <= 300)`.
    - `zenith_user_settings_target_weight_check`: `target_weight_kg IS NULL OR (target_weight_kg > 0 AND target_weight_kg <= 1000)`.
    - `zenith_user_settings_available_days_check`: `available_days IS NULL OR available_days <@ ARRAY[0,1,2,3,4,5,6]::smallint[]`.
    - `zenith_user_settings_reminder_days_check`: `reminder_days IS NULL OR reminder_days <@ ARRAY[0,1,2,3,4,5,6]::smallint[]`.

### zenith_exercises

UUIDv7 generado por `HasUuidV7`. Catálogo unificado de ejercicios de fuerza y musculación, albergando tanto los 35 ejercicios predefinidos del sistema (sin propietario) como los ejercicios propios creados por cada usuario (Fase 8.1, ADR-0010).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `owner_user_id`: UUIDv7 nullable, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`). Nulo para ejercicios globales del sistema.
  - `system_key`: cadena nullable (VARCHAR 80) con el identificador alfanumérico estable e inmutable del ejercicio del sistema (por ejemplo, `bench-press`). Nulo para ejercicios propios del usuario.
  - `name`: cadena obligatoria (VARCHAR 160) con el nombre visible del ejercicio.
  - `normalized_name`: cadena obligatoria (VARCHAR 160) con el nombre normalizado en mayúsculas y espacios unificados para búsquedas y control de duplicados.
  - `muscle_code`: cadena obligatoria (VARCHAR 50) con el código normalizado del grupo muscular principal (`chest`, `back`, `legs`, `shoulders`, `arms`, `core`, `other`). Restricción CHECK.
  - `equipment_code`: cadena obligatoria (VARCHAR 50) con el código normalizado del equipamiento (`barbell`, `dumbbell`, `cable`, `machine`, `bodyweight`, `other`). Restricción CHECK.
  - `is_active`: booleano que indica si el ejercicio está activo o archivado. Por defecto `true`.
  - `created_at`, `updated_at`: TIMESTAMPTZ (`timestampsTz`).
  - `deleted_at`: TIMESTAMPTZ nullable (`softDeletesTz`).
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Clave foránea `owner_user_id` con `restrictOnDelete` sobre `users.id`.
  - Restricciones CHECK en base de datos:
    - `zenith_exercises_muscle_check`: `muscle_code IN ('chest', 'back', 'legs', 'shoulders', 'arms', 'core', 'other')`.
    - `zenith_exercises_equipment_check`: `equipment_code IN ('barbell', 'dumbbell', 'cable', 'machine', 'bodyweight', 'other')`.
    - `zenith_exercises_system_key_check`: `(owner_user_id IS NULL) = (system_key IS NOT NULL)`. Exige que los ejercicios del sistema carezcan de propietario y posean clave de sistema, y que los ejercicios propios tengan propietario y carezcan de clave de sistema.
  - Índice compuesto: `(owner_user_id, is_active, normalized_name)` para listados filtrados por usuario.
  - Índice compuesto: `(muscle_code, equipment_code, normalized_name)` para búsquedas por grupo muscular y equipamiento.
  - Índice único parcial: `zenith_exercises_system_key_index` sobre `(system_key) WHERE system_key IS NOT NULL`.
  - Índice único parcial: `zenith_exercises_system_unique_index` sobre `(normalized_name, muscle_code, equipment_code) WHERE owner_user_id IS NULL AND deleted_at IS NULL`.
  - Índice único parcial: `zenith_exercises_owner_unique_index` sobre `(owner_user_id, normalized_name, muscle_code, equipment_code) WHERE owner_user_id IS NOT NULL AND deleted_at IS NULL`.

### zenith_routines

UUIDv7 generado por `HasUuidV7`. Plantillas de rutinas de entrenamiento creadas por los usuarios (Fase 8.1, ADR-0010).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `name`: cadena obligatoria (VARCHAR 160) con el nombre de la rutina.
  - `notes`: texto nullable (TEXT) con anotaciones, recomendaciones o pautas generales de la rutina.
  - `is_active`: booleano que indica si la rutina está activa o archivada. Por defecto `true`.
  - `version`: entero (INTEGER) con el contador de versiones para control de concurrencia optimista. Por defecto 1. Se incrementa en 1 en cada guardado completo de la rutina.
  - `created_at`, `updated_at`: TIMESTAMPTZ (`timestampsTz`).
  - `deleted_at`: TIMESTAMPTZ nullable (`softDeletesTz`).
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Clave foránea `user_id` con `restrictOnDelete` sobre `users.id`.
  - Índice compuesto sobre `(user_id, is_active, name)` para ordenación y filtrado por usuario.

### zenith_routine_slots

UUIDv7 generado por `HasUuidV7`. Huecos posicionales ordenados que integran una rutina de entrenamiento. Cada hueco agrupa un ejercicio principal, sus alternativas y sus series planificadas (Fase 8.1, ADR-0010).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `routine_id`: UUIDv7, clave foránea referenciando a `zenith_routines.id` con borrado en cascada (`cascadeOnDelete`).
  - `position`: entero corto (SMALLINT) con la posición ordinal del hueco dentro de la rutina (0-indexada).
  - `notes`: texto nullable (TEXT) con notas o instrucciones específicas del hueco.
  - `created_at`, `updated_at`: TIMESTAMPTZ (`timestampsTz`).
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Clave foránea `routine_id` con `cascadeOnDelete`.
  - Restricción de unicidad compuesta: `UNIQUE (routine_id, position)` que garantiza que no existan dos huecos con la misma posición ordinal en una rutina.

### zenith_routine_slot_options

UUIDv7 generado por `HasUuidV7`. Opciones de ejercicio asignadas a un hueco de rutina. Define el ejercicio principal en posición 0 y hasta cuatro alternativas en posiciones 1 a 4 (Fase 8.1, ADR-0010).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `routine_slot_id`: UUIDv7, clave foránea referenciando a `zenith_routine_slots.id` con borrado en cascada (`cascadeOnDelete`).
  - `exercise_id`: UUIDv7, clave foránea referenciando a `zenith_exercises.id` con restricción de borrado (`restrictOnDelete`).
  - `position`: entero corto (SMALLINT) con la posición ordinal de la opción dentro del hueco (0 para el principal, 1 a 4 para alternativas). Restricción CHECK (`position BETWEEN 0 AND 4`).
  - `created_at`: TIMESTAMPTZ (`timestampTz`).
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Clave foráneas: `routine_slot_id` con `cascadeOnDelete` y `exercise_id` con `restrictOnDelete`.
  - Restricción CHECK: `zenith_routine_slot_options_position_check` (`position BETWEEN 0 AND 4`).
  - Restricción de unicidad compuesta: `UNIQUE (routine_slot_id, position)` (una única opción por posición en el hueco).
  - Restricción de unicidad compuesta: `UNIQUE (routine_slot_id, exercise_id)` (un ejercicio no puede repetirse en el mismo hueco).
  - Índice sobre `exercise_id` para comprobación ágil de dependencias antes de eliminar o archivar ejercicios.

### zenith_routine_sets

UUIDv7 generado por `HasUuidV7`. Series de entrenamiento planificadas asociadas a un hueco de rutina (Fase 8.1, ADR-0010).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `routine_slot_id`: UUIDv7, clave foránea referenciando a `zenith_routine_slots.id` con borrado en cascada (`cascadeOnDelete`).
  - `position`: entero corto (SMALLINT) con la posición ordinal de la serie dentro del hueco (0-indexada).
  - `set_type`: carácter (CHAR 1) con el tipo de serie: `'W'` (calentamiento), `'R'` (trabajo regular) o `'F'` (al fallo). Por defecto `'R'`. Restricción CHECK.
  - `set_kind`: cadena (VARCHAR 10) con la clase de serie: `'normal'` o `'dropset'` (serie descendente). Por defecto `'normal'`. Restricción CHECK.
  - `planned_drops`: entero corto (SMALLINT) con los descensos de peso planificados (0 a 14). Por defecto 0. Restricción CHECK.
  - `target_weight_kg`: decimal (DECIMAL 7,2) nullable con el peso objetivo en kilogramos. Restricción CHECK (`target_weight_kg IS NULL OR target_weight_kg >= 0`).
  - `target_reps`: entero corto (SMALLINT) nullable con las repeticiones objetivo planificadas. Restricción CHECK (`target_reps IS NULL OR target_reps > 0`).
  - `target_rpe`: decimal (DECIMAL 3,1) nullable con la percepción de esfuerzo RPE planificada (1.0 a 10.0). Restricción CHECK (`target_rpe IS NULL OR (target_rpe >= 1 AND target_rpe <= 10)`).
  - `rest_seconds`: entero (INTEGER) nullable con el tiempo de descanso planificado en segundos tras la serie. Restricción CHECK (`rest_seconds IS NULL OR rest_seconds >= 0`).
  - `created_at`, `updated_at`: TIMESTAMPTZ (`timestampsTz`).
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Clave foránea `routine_slot_id` con `cascadeOnDelete`.
  - Restricción de unicidad compuesta: `UNIQUE (routine_slot_id, position)`.
  - Restricciones CHECK en base de datos:
    - `zenith_routine_sets_type_check`: `set_type IN ('W', 'R', 'F')`.
    - `zenith_routine_sets_kind_check`: `set_kind IN ('normal', 'dropset')`.
    - `zenith_routine_sets_drops_check`: `planned_drops BETWEEN 0 AND 14 AND (set_kind = 'dropset' OR planned_drops = 0) AND (set_kind = 'normal' OR set_type <> 'W')`.
    - `zenith_routine_sets_weight_check`: `target_weight_kg IS NULL OR target_weight_kg >= 0`.
    - `zenith_routine_sets_reps_check`: `target_reps IS NULL OR target_reps > 0`.
    - `zenith_routine_sets_rpe_check`: `target_rpe IS NULL OR (target_rpe >= 1 AND target_rpe <= 10)`.
    - `zenith_routine_sets_rest_check`: `rest_seconds IS NULL OR rest_seconds >= 0`.

### zenith_body_weight_entries

UUIDv7 generado por `HasUuidV7`. Registro diario de peso corporal del usuario en kilogramos (Fase 8.1, ADR-0010). Permite exactamente una entrada por día local del usuario según su zona horaria.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `log_date`: fecha (DATE) del pesaje en la zona horaria del usuario (`YYYY-MM-DD`).
  - `measured_at`: TIMESTAMPTZ nullable con el instante exacto de la medición.
  - `weight_kg`: decimal (DECIMAL 6,2) con el peso corporal en kilogramos. Restricción CHECK (`weight_kg > 0 AND weight_kg <= 1000`).
  - `note`: texto nullable (TEXT) con notas u observaciones del pesaje.
  - `created_at`, `updated_at`: TIMESTAMPTZ (`timestampsTz`).
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Clave foránea `user_id` con `restrictOnDelete` sobre `users.id`.
  - Restricción de unicidad compuesta: `UNIQUE (user_id, log_date)` que garantiza una única entrada por día local del usuario.
  - Restricción CHECK: `zenith_body_weight_entries_weight_check` (`weight_kg > 0 AND weight_kg <= 1000`).

### zenith_workouts

UUIDv7 generado por `HasUuidV7`. Sesión de entrenamiento de fuerza o de cardio del usuario (Fase 8.2). Las sesiones con estado `completed` constituyen el registro canónico a partir del cual se derivan volumen, marcas y estadísticas.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `routine_id`: UUIDv7 nullable, clave foránea referenciando a `zenith_routines.id` con puesta a nulo ante borrado (`nullOnDelete`).
  - `session_type`: cadena (VARCHAR 20) con el tipo de sesión (`'strength'` o `'cardio'`). Por defecto `'strength'`. Restricción CHECK.
  - `status`: cadena (VARCHAR 20) con el estado de la sesión (`'in_progress'`, `'completed'`, `'cancelled'`). Por defecto `'in_progress'`. Restricción CHECK.
  - `name`: cadena (VARCHAR 200) con el nombre de la sesión.
  - `notes`: texto nullable (TEXT) con notas u observaciones generales.
  - `effort_scale`: cadena (VARCHAR 20) con la escala de esfuerzo utilizada al registrar la sesión (`'rpe'` o `'rir'`). Por defecto `'rpe'`. Restricción CHECK.
  - `started_at`: TIMESTAMPTZ (`timestampTz`) con el instante de inicio de la sesión.
  - `completed_at`: TIMESTAMPTZ nullable (`timestampTz`) con el instante de finalización.
  - `cancelled_at`: TIMESTAMPTZ nullable (`timestampTz`) con el instante de cancelación.
  - `local_date`: fecha (DATE) del entrenamiento en la zona horaria del usuario al iniciar la sesión. Inmutable ante cambios posteriores de zona horaria; rige para agregaciones semanales, rachas y calendario.
  - `version`: entero (INTEGER) para control de concurrencia optimista del documento completo. Por defecto 1.
  - `created_at`, `updated_at`: TIMESTAMPTZ (`timestampsTz`).
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Clave foráneas: `user_id` con `restrictOnDelete` y `routine_id` con `nullOnDelete`.
  - Restricciones CHECK en base de datos:
    - `zenith_workouts_type_check`: `session_type IN ('strength', 'cardio')`.
    - `zenith_workouts_status_check`: `status IN ('in_progress', 'completed', 'cancelled')`.
    - `zenith_workouts_effort_scale_check`: `effort_scale IN ('rpe', 'rir')`.
    - `zenith_workouts_completed_check`: `(status = 'completed') = (completed_at IS NOT NULL) AND (completed_at IS NULL OR completed_at >= started_at)`.
    - `zenith_workouts_cancelled_check`: `(status = 'cancelled') = (cancelled_at IS NOT NULL)`.
  - Índices:
    - Índice compuesto sobre `(user_id, status, updated_at)`.
    - Índice compuesto sobre `(user_id, session_type, completed_at)`.
    - Índice compuesto sobre `(user_id, local_date)`.
    - `zenith_workouts_history_index`: índice compuesto `(user_id, completed_at DESC, id DESC)` para el orden canónico del historial.
    - `zenith_workouts_one_in_progress_index`: índice único parcial `CREATE UNIQUE INDEX zenith_workouts_one_in_progress_index ON zenith_workouts (user_id) WHERE status = 'in_progress'` que garantiza una sola sesión en curso simultánea por cuenta.

### zenith_workout_exercises

UUIDv7 generado por `HasUuidV7`. Ejercicio ejecutado dentro de una sesión de entrenamiento (Fase 8.2). Almacena una instantánea inmutable del catálogo (`exercise_name_snapshot`, `muscle_code_snapshot`, `equipment_code_snapshot`) para garantizar que renombrar o archivar un ejercicio no reescriba el historial.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `workout_id`: UUIDv7, clave foránea referenciando a `zenith_workouts.id` con borrado en cascada (`cascadeOnDelete`).
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `routine_slot_id`: UUIDv7 nullable, clave foránea referenciando al hueco de rutina de origen (`zenith_routine_slots.id`) con puesta a nulo ante borrado (`nullOnDelete`).
  - `exercise_id`: UUIDv7 nullable, clave foránea referenciando al catálogo (`zenith_exercises.id`) con puesta a nulo ante borrado (`nullOnDelete`).
  - `position`: entero corto (SMALLINT) con la posición ordinal del ejercicio dentro de la sesión (0-indexada).
  - `exercise_name_snapshot`: cadena (VARCHAR 160) con la instantánea del nombre del ejercicio en el momento de realizarlo.
  - `muscle_code_snapshot`: cadena (VARCHAR 50) con la instantánea del grupo muscular en el momento de realizarlo.
  - `equipment_code_snapshot`: cadena (VARCHAR 50) con la instantánea del equipamiento en el momento de realizarlo.
  - `notes`: texto nullable (TEXT) con notas específicas sobre la ejecución del ejercicio.
  - `created_at`, `updated_at`: TIMESTAMPTZ (`timestampsTz`).
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Claves foráneas: `workout_id` (`cascadeOnDelete`), `user_id` (`restrictOnDelete`), `routine_slot_id` (`nullOnDelete`) y `exercise_id` (`nullOnDelete`).
  - Restricción de unicidad compuesta: `UNIQUE (workout_id, position)` (una única posición ordinal por sesión).
  - Índice compuesto sobre `(user_id, exercise_id)` para acelerar consultas de historial de un ejercicio.

### zenith_workout_sets

UUIDv7 generado por `HasUuidV7`. Serie realizada dentro de un ejercicio de entrenamiento (Fase 8.2). Admite series principales y descensos asociados a una serie descendente mediante autorreferencia jerárquica (`parent_set_id`).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `workout_exercise_id`: UUIDv7, clave foránea referenciando a `zenith_workout_exercises.id` con borrado en cascada (`cascadeOnDelete`).
  - `parent_set_id`: UUIDv7 nullable, clave foránea autorreferencial a `zenith_workout_sets.id` con borrado en cascada (`cascadeOnDelete`). Nulo para series principales; referencia a la serie padre en descensos de una serie descendente.
  - `routine_set_id`: UUIDv7 nullable, clave foránea referenciando a la serie planificada de origen (`zenith_routine_sets.id`) con puesta a nulo ante borrado (`nullOnDelete`).
  - `position`: entero corto (SMALLINT) con la posición ordinal dentro del ejercicio (en series principales) o dentro de la serie padre (en descensos), 0-indexada.
  - `set_type`: carácter (CHAR 1) con el tipo de serie: `'W'` (calentamiento), `'R'` (trabajo regular) o `'F'` (al fallo). Por defecto `'R'`. Restricción CHECK.
  - `set_kind`: cadena (VARCHAR 10) con la clase de serie: `'normal'` o `'dropset'` (serie descendente). Por defecto `'normal'`. Restricción CHECK.
  - `weight_kg`: decimal (DECIMAL 7,2) nullable con el peso levantado en kilogramos. Restricción CHECK (`weight_kg IS NULL OR weight_kg >= 0`).
  - `reps`: entero corto (SMALLINT) nullable con las repeticiones completadas. Restricción CHECK (`reps IS NULL OR reps >= 0`).
  - `rpe`: decimal (DECIMAL 3,1) nullable con la percepción de esfuerzo RPE realizada (0.0 a 10.0). Restricción CHECK.
  - `target_rpe`: decimal (DECIMAL 3,1) nullable con la percepción de esfuerzo objetivo planificada (0.0 a 10.0). Restricción CHECK.
  - `completed_at`: TIMESTAMPTZ nullable (`timestampTz`) con el instante exacto en que se completó la serie (solo en series principales con repeticiones mayores que cero).
  - `created_at`, `updated_at`: TIMESTAMPTZ (`timestampsTz`).
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Claves foráneas: `workout_exercise_id` (`cascadeOnDelete`), `parent_set_id` (`cascadeOnDelete`) y `routine_set_id` (`nullOnDelete`).
  - Restricciones CHECK en base de datos:
    - `zenith_workout_sets_type_check`: `set_type IN ('W', 'R', 'F')`.
    - `zenith_workout_sets_kind_check`: `set_kind IN ('normal', 'dropset') AND (set_kind = 'normal' OR set_type <> 'W')`.
    - `zenith_workout_sets_weight_check`: `weight_kg IS NULL OR weight_kg >= 0`.
    - `zenith_workout_sets_reps_check`: `reps IS NULL OR reps >= 0`.
    - `zenith_workout_sets_rpe_check`: `(rpe IS NULL OR (rpe >= 0 AND rpe <= 10)) AND (target_rpe IS NULL OR (target_rpe >= 0 AND target_rpe <= 10))`.
  - Índices:
    - Índice compuesto sobre `(workout_exercise_id, position)`.
    - Índice sobre `parent_set_id`.
    - `zenith_workout_sets_main_position_index`: índice único parcial `CREATE UNIQUE INDEX zenith_workout_sets_main_position_index ON zenith_workout_sets (workout_exercise_id, position) WHERE parent_set_id IS NULL`.
    - `zenith_workout_sets_drop_position_index`: índice único parcial `CREATE UNIQUE INDEX zenith_workout_sets_drop_position_index ON zenith_workout_sets (parent_set_id, position) WHERE parent_set_id IS NOT NULL`.

### zenith_cardio_details

Detalle técnico de una sesión de ejercicio cardiovascular (Fase 8.2). Relación 1:1 con `zenith_workouts` (`session_type = 'cardio'`).

- **Campos**:
  - `workout_id`: UUIDv7, clave primaria y foránea referenciando a `zenith_workouts.id` con borrado en cascada (`cascadeOnDelete`).
  - `activity_type`: cadena (VARCHAR 80) con el código de la actividad deportiva (`treadmill`, `running`, `cycling`, `stationary_bike`, `rowing`, `elliptical`, `walking`, `other`).
  - `duration_seconds`: entero (INTEGER) con la duración total de la actividad en segundos (entre 1 y 172800). Restricción CHECK.
  - `distance_meters`: entero (INTEGER) nullable con la distancia recorrida en metros. Restricción CHECK (`distance_meters IS NULL OR distance_meters >= 0`).
  - `calories`: entero (INTEGER) nullable con el gasto calórico estimado en kilocalorías. Restricción CHECK (`calories IS NULL OR calories >= 0`).
  - `average_heart_rate`: entero corto (SMALLINT) nullable con la frecuencia cardíaca media en pulsaciones por minuto (20 a 260 ppm). Restricción CHECK.
  - `steps`: entero (INTEGER) nullable con el recuento de pasos. Restricción CHECK (`steps IS NULL OR steps >= 0`).
- **Restricciones e índices**:
  - Clave primaria `workout_id` (UUIDv7) y foránea hacia `zenith_workouts.id` con `cascadeOnDelete`.
  - Restricciones CHECK en base de datos:
    - `zenith_cardio_details_duration_check`: `duration_seconds > 0 AND duration_seconds <= 172800`.
    - `zenith_cardio_details_values_check`: `(distance_meters IS NULL OR distance_meters >= 0) AND (calories IS NULL OR calories >= 0) AND (steps IS NULL OR steps >= 0) AND (average_heart_rate IS NULL OR average_heart_rate BETWEEN 20 AND 260)`.

### zenith_personal_best_projections

UUIDv7 generado por `HasUuidV7`. Proyección materializada y completamente reconstruible de las mejores marcas personales por ejercicio y usuario (Fase 8.2). Nunca es la única copia de un dato: se deriva íntegramente de las series completadas en `zenith_workout_sets` y puede ser regenerada de forma idempotente en cualquier momento.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con borrado en cascada (`cascadeOnDelete`).
  - `exercise_id`: UUIDv7, clave foránea referenciando a `zenith_exercises.id` con borrado en cascada (`cascadeOnDelete`).
  - `max_weight_kg`: decimal (DECIMAL 7,2) nullable con el mayor peso levantado en una serie efectiva de trabajo o fallo.
  - `max_weight_reps`: entero corto (SMALLINT) nullable con las repeticiones ejecutadas en la serie de máximo peso.
  - `max_weight_set_id`: UUIDv7 nullable, clave foránea referenciando a `zenith_workout_sets.id` con puesta a nulo ante borrado (`nullOnDelete`).
  - `max_estimated_1rm_kg`: decimal (DECIMAL 7,2) nullable con la mayor repetición máxima estimada (1RM según fórmula de Brzycki acotada a 30 repeticiones).
  - `max_estimated_1rm_set_id`: UUIDv7 nullable, clave foránea referenciando a `zenith_workout_sets.id` con puesta a nulo ante borrado (`nullOnDelete`).
  - `last_workout_exercise_id`: UUIDv7 nullable, clave foránea referenciando al último ejercicio completado (`zenith_workout_exercises.id`) con puesta a nulo ante borrado (`nullOnDelete`).
  - `calculated_at`: TIMESTAMPTZ (`timestampTz`) con el instante de cálculo o actualización de la proyección.
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Claves foráneas: `user_id` (`cascadeOnDelete`), `exercise_id` (`cascadeOnDelete`), `max_weight_set_id` (`nullOnDelete`), `max_estimated_1rm_set_id` (`nullOnDelete`) y `last_workout_exercise_id` (`nullOnDelete`).
  - Restricción de unicidad compuesta: `UNIQUE (user_id, exercise_id)` (una única proyección vigente por ejercicio y usuario).

### zenith_training_schedules

UUIDv7 generado por `HasUuidV7`. Plan semanal vigente (uno por cuenta) y plantillas reutilizables bajo el mismo modelo diferenciados por `kind` (Fase 8.3).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `kind`: cadena (VARCHAR 20) con el tipo de programación: `'active'` (plan vigente) o `'template'` (plantilla reutilizable). Restricción CHECK.
  - `name`: cadena (VARCHAR 160) nullable con el nombre identificativo (obligatorio en plantillas).
  - `weeks_count`: entero corto (SMALLINT) con el número de semanas del ciclo (entre 1 y 12). Por defecto 1. Restricción CHECK.
  - `start_date`: fecha (DATE) nullable desde la que se cuentan las semanas del ciclo (obligatoria en el plan vigente).
  - `manual_active_week`: entero corto (SMALLINT) nullable que fija manualmente la semana activa en lugar de calcularla por fecha (debe ser nula en plantillas; en el plan vigente, entre 0 y `weeks_count - 1`). Restricción CHECK.
  - `created_at`, `updated_at`: TIMESTAMPTZ (`timestampsTz`).
  - `deleted_at`: TIMESTAMPTZ nullable para borrado lógico (`softDeletesTz`).
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Clave foránea `user_id` con `restrictOnDelete`.
  - Restricciones CHECK en base de datos:
    - `zenith_training_schedules_kind_check`: `CHECK (kind IN ('active', 'template'))`.
    - `zenith_training_schedules_weeks_check`: `CHECK (weeks_count BETWEEN 1 AND 12)`.
    - `zenith_training_schedules_manual_week_check`: `CHECK (manual_active_week IS NULL OR (manual_active_week >= 0 AND manual_active_week < weeks_count))`.
    - `zenith_training_schedules_shape_check`: `CHECK ((kind = 'active' AND start_date IS NOT NULL) OR (kind = 'template' AND name IS NOT NULL AND manual_active_week IS NULL))`.
  - Índices:
    - Índice compuesto sobre `(user_id, kind)`.
    - Índice único parcial: `CREATE UNIQUE INDEX zenith_training_schedules_one_active_index ON zenith_training_schedules (user_id) WHERE kind = 'active' AND deleted_at IS NULL` (garantiza como máximo un único plan vigente activo por usuario).

### zenith_training_schedule_days

UUIDv7 generado por `HasUuidV7`. Rutina asignada a cada día de cada semana del ciclo del plan o plantilla (Fase 8.3). Un día sin fila representa un día de descanso programado.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `schedule_id`: UUIDv7, clave foránea referenciando a `zenith_training_schedules.id` con borrado en cascada (`cascadeOnDelete`).
  - `week_index`: entero corto (SMALLINT) con el índice de la semana del ciclo (entre 0 y 11).
  - `day_of_week`: entero corto (SMALLINT) con el día de la semana (0 domingo a 6 sábado).
  - `routine_id`: UUIDv7, clave foránea referenciando a la rutina planificada (`zenith_routines.id`) con borrado en cascada (`cascadeOnDelete`).
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Claves foráneas: `schedule_id` (`cascadeOnDelete`) y `routine_id` (`cascadeOnDelete`).
  - Restricción CHECK en base de datos:
    - `zenith_training_schedule_days_range_check`: `CHECK (week_index BETWEEN 0 AND 11 AND day_of_week BETWEEN 0 AND 6)`.
  - Restricción de unicidad compuesta: `UNIQUE (schedule_id, week_index, day_of_week)` (como máximo una rutina por día y semana del plan).
  - Índice sobre `routine_id`.

### zenith_streak_protections

UUIDv7 generado por `HasUuidV7`. Justificante de ausencia o descanso para una fecha concreta (Fase 8.3). Reduce el objetivo semanal en 1 para mantener la racha de entrenamientos. Máximo un justificante por día y usuario.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `protected_date`: fecha (DATE) del día justificado.
  - `reason`: cadena (VARCHAR 20) con el motivo del justificante (`sick`, `vacation`, `personal`, `other`). Restricción CHECK.
  - `notes`: cadena (VARCHAR 500) nullable con observaciones adicionales.
  - `created_at`, `updated_at`: TIMESTAMPTZ (`timestampsTz`).
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Clave foránea `user_id` con `restrictOnDelete`.
  - Restricción CHECK en base de datos:
    - `zenith_streak_protections_reason_check`: `CHECK (reason IN ('sick', 'vacation', 'personal', 'other'))`.
  - Restricción de unicidad compuesta: `UNIQUE (user_id, protected_date)` (un único justificante por usuario y fecha).

### zenith_achievements

UUIDv7 generado por `HasUuidV7`. Niveles de logro alcanzados y concedidos formalmente a la cuenta (Fase 8.3). El progreso se deriva dinámicamente del historial de entrenamientos; esta tabla solo registra cuándo se alcanzó cada nivel concedido.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con borrado en cascada (`cascadeOnDelete`).
  - `achievement_code`: cadena (VARCHAR 100) con el identificador del logro (por ejemplo, `iron_baptism`, `ton_club`, `pr_slayer`, `weekly_fire`, `heavy_titan`, `iron_forge`).
  - `level`: entero corto (SMALLINT) con el nivel alcanzado (nivel mayor o igual a 1). Restricción CHECK.
  - `context`: JSONB nullable con metadatos contextuales al concederse el nivel (por ejemplo `{"tier": 1}`).
  - `achieved_at`: TIMESTAMPTZ (`timestampTz`) con el instante exacto en que se alcanzó y registró el nivel.
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Clave foránea `user_id` con `cascadeOnDelete`.
  - Restricción CHECK en base de datos:
    - `zenith_achievements_level_check`: `CHECK (level >= 1)`.
  - Restricción de unicidad compuesta: `UNIQUE (user_id, achievement_code, level)` (un único registro por usuario, logro y nivel).

### migration_runs

UUIDv7 generado por `HasUuidV7`. Registro de ejecuciones de procesos de importación y migración desde sistemas anteriores (Fase 8.4, ADR-0012). Tabla compartida con el importador de Flowt: se crea condicionalmente (`if (! Schema::hasTable('migration_runs'))`) para permitir que cualquier módulo se migre o integre en cualquier orden.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `source`: cadena (VARCHAR 60) con el identificador del sistema de origen (por ejemplo, `'zenith_firestore'`).
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `status`: cadena (VARCHAR 20) con el estado de la ejecución (`'running'`, `'completed'`, `'failed'`, `'rolled_back'`). Por defecto `'running'`. Restricción CHECK.
  - `started_at`: TIMESTAMPTZ con el instante de inicio de la ejecución.
  - `completed_at`: TIMESTAMPTZ nullable con el instante de finalización.
  - `summary`: objeto JSONB nullable con el resumen cuantitativo e incidencias agregadas de la importación; no contiene datos personales ni identificadores de ejemplo.
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Clave foránea `user_id` con `restrictOnDelete`.
  - Restricción CHECK en base de datos:
    - `migration_runs_status_check`: `CHECK (status IN ('running', 'completed', 'failed', 'rolled_back'))`.
  - Índice compuesto sobre `(user_id, source, started_at)`.
- **Compartida con Flowt**: La migración de Flowt crea esta tabla con la misma estructura en su propia rama. En el método `down()`, la tabla solo se elimina si no existe `flowt_financial_accounts`, garantizando que no se destruyan datos si el otro módulo sigue en uso.

### migration_id_mappings

UUIDv7 generado por `HasUuidV7`. Correspondencias estables e idempotentes entre identificadores de entidades del sistema anterior y filas creadas en este backend (Fase 8.4, ADR-0012). Tabla compartida con el importador de Flowt: se crea condicionalmente (`if (! Schema::hasTable('migration_id_mappings'))`).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `migration_run_id`: UUIDv7 nullable, clave foránea referenciando a `migration_runs.id` con puesta a nulo ante borrado (`nullOnDelete`), registrando la última ejecución que creó o actualizó la correspondencia.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `source`: cadena (VARCHAR 60) con el identificador del sistema de origen (por ejemplo, `'zenith_firestore'`).
  - `source_entity`: cadena (VARCHAR 100) con el nombre de la entidad o colección de origen (por ejemplo, `'workouts'`, `'custom_exercises'`, `'routines'`).
  - `source_id`: cadena (VARCHAR 512) con el identificador único de la entidad en el sistema de origen.
  - `target_table`: cadena (VARCHAR 100) con el nombre de la tabla relacional de destino en este backend (por ejemplo, `'zenith_workouts'`).
  - `target_id`: UUID con la clave primaria de la fila de destino.
  - `source_hash`: cadena nullable (VARCHAR 128) con el hash SHA-256 del contenido canónico de origen para detección de cambios. Un valor nulo indica una entidad podada conservada como lápida (*tombstone*).
  - `created_at`, `updated_at`: TIMESTAMPTZ (`timestampsTz`).
- **Restricciones e índices**:
  - Clave primaria `id` (UUIDv7).
  - Claves foráneas: `migration_run_id` (`nullOnDelete`) y `user_id` (`restrictOnDelete`).
  - Restricción de unicidad compuesta:
    - `migration_id_mappings_source_unique`: `UNIQUE (source, source_entity, source_id, user_id)`. Asegura que la misma entidad de origen pertenezca siempre a la misma fila de destino para un usuario determinado, impidiendo duplicaciones.
  - Índice compuesto sobre `(user_id, target_table, target_id)`.
- **Compartida con Flowt**: La migración de Flowt crea esta tabla con la misma estructura en su propia rama. En el método `down()`, la tabla solo se elimina si no existe `flowt_financial_accounts`, garantizando que no se destruyan datos si el otro módulo sigue en uso.

### Tablas del framework

- `sessions`: `user_id` es UUID nullable e indexado, sin clave foránea declarada. En desarrollo, `.env.example` selecciona Redis para sesiones, aunque exista la tabla SQL.
- `personal_access_tokens`: tabla de Laravel Sanctum v4. Solo guarda tokens de los servidores MCP (nombre `mcp:<aplicación>:<nombre>`, permisos `<aplicación>:read` y `<aplicación>:write`, `expires_at` obligatorio de hasta 90 días; ADR-0016). Desde la migración `2026_11_28_120000` la relación polimórfica `tokenable_id` es UUID, como las cuentas.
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

## Flowt (Fase 7.1)

Tablas del libro de movimientos y carteras financieras de Flowt (ADR-0007).

### flowt_wallets

UUIDv7 generado por `HasUuidV7`. Almacena las carteras ("huchas") de cada usuario. Su saldo no se guarda: se reconstruye sumando los asientos de movimientos contabilizados.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `name`: cadena obligatoria (VARCHAR 100), nombre legible de la cartera.
  - `currency`: código ISO 4217 de 3 caracteres en mayúsculas (CHAR 3).
  - `wallet_type`: cadena (VARCHAR 30, por defecto `'standard'`), tipo de cartera. Restricción CHECK (`wallet_type IN ('standard', 'primary', 'subscriptions', 'cash', 'internal')`).
  - `allocation_type`: cadena (VARCHAR 20, por defecto `'none'`), regla de asignación de fondos. Restricción CHECK (`allocation_type IN ('fixed', 'percentage', 'remainder', 'none')`).
  - `fixed_allocation_minor`: entero grande nullable (BIGINT), importe de aportación fija en unidades mínimas.
  - `allocation_basis_points`: entero nullable (INTEGER), porcentaje en puntos básicos (0–10000).
  - `goal_amount_minor`: entero grande nullable (BIGINT), meta de ahorro en unidades mínimas.
  - `cap_at_goal`: booleano (BOOLEAN por defecto `false`), detiene asignaciones al alcanzar la meta.
  - `top_up_source_wallet_id`: UUIDv7 nullable, clave foránea referenciando a `flowt_wallets.id` (`restrictOnDelete`), cartera prestamista designada para subsanar déficit.
  - `top_up_target_minor`: entero grande nullable (BIGINT), saldo objetivo a alcanzar mediante préstamo.
  - `extra_allocation_minor`: entero grande nullable (BIGINT), importe adicional a aportar en los meses de nómina configurados.
  - `extra_allocation_months`: array JSONB nullable (`jsonb`), lista de meses del año (1 a 12) en los que aplica la aportación extra.
  - `debt_installment_minor`: entero grande nullable (BIGINT), cuota de un préstamo entre carteras: lo máximo que devuelve cada nómina automática; con cuota, un ingreso que no es nómina no devuelve deuda. Null: cualquier ingreso automático devuelve todo lo posible. Saldar la deuda o subsanar sin deuda previa la borra.
  - `sort_order`: entero (INTEGER por defecto 0), orden de presentación. Restricción CHECK (`sort_order >= 0`).
  - `is_active`: booleano (BOOLEAN por defecto `true`), estado activo o archivado.
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
  - `deleted_at`: timestamp nullable con zona horaria (`softDeletesTz`).
- **Restricciones CHECK**:
  - `flowt_wallets_type_check`: `CHECK (wallet_type IN ('standard', 'primary', 'subscriptions', 'cash', 'internal'))`.
  - `flowt_wallets_allocation_type_check`: `CHECK (allocation_type IN ('fixed', 'percentage', 'remainder', 'none'))`.
  - `flowt_wallets_currency_check`: `CHECK (currency ~ '^[A-Z]{3}$')`.
  - `flowt_wallets_sort_order_check`: `CHECK (sort_order >= 0)`.
  - `flowt_wallets_goal_check`: `CHECK (goal_amount_minor IS NULL OR goal_amount_minor >= 0)`.
  - `flowt_wallets_top_up_check`: `CHECK ((top_up_target_minor IS NULL OR top_up_target_minor >= 0) AND (top_up_source_wallet_id IS NULL OR top_up_source_wallet_id <> id))`.
  - `flowt_wallets_debt_installment_check`: `CHECK (debt_installment_minor IS NULL OR debt_installment_minor > 0)`.
  - `flowt_wallets_extra_check`: `CHECK ((extra_allocation_minor IS NULL OR extra_allocation_minor >= 0) AND (extra_allocation_months IS NULL OR jsonb_typeof(extra_allocation_months) = 'array'))`.
  - `flowt_wallets_allocation_check`:
    `CHECK ((allocation_type = 'fixed' AND fixed_allocation_minor IS NOT NULL AND fixed_allocation_minor >= 0 AND allocation_basis_points IS NULL) OR (allocation_type = 'percentage' AND allocation_basis_points IS NOT NULL AND allocation_basis_points BETWEEN 0 AND 10000 AND fixed_allocation_minor IS NULL) OR (allocation_type IN ('remainder', 'none') AND fixed_allocation_minor IS NULL AND allocation_basis_points IS NULL))`.
- **Índices**:
  - Índice compuesto: `(user_id, sort_order)`.
  - Índice único parcial: `CREATE UNIQUE INDEX flowt_wallets_one_primary_index ON flowt_wallets (user_id, currency) WHERE wallet_type = 'primary' AND is_active AND deleted_at IS NULL;` (como mucho una cartera principal activa por usuario y divisa).
  - Índice único parcial: `CREATE UNIQUE INDEX flowt_wallets_one_subscriptions_index ON flowt_wallets (user_id, currency) WHERE wallet_type = 'subscriptions' AND is_active AND deleted_at IS NULL;` (como mucho una cartera de suscripciones activa por usuario y divisa).

### flowt_categories

UUIDv7 generado por `HasUuidV7`. Almacena las categorías de movimientos, combinando categorías globales del sistema con categorías propias por cuenta.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7 nullable, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`). Nulo en categorías del sistema; contiene el ID del usuario en categorías propias.
  - `code`: cadena nullable (VARCHAR 80), código alfanumérico estable de la categoría del sistema. Nulo en categorías personalizadas.
  - `label`: cadena obligatoria (VARCHAR 50), etiqueta visible.
  - `kind`: cadena (VARCHAR 10), tipo de movimiento al que aplica (`expense`, `income`, `both`).
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
  - `deleted_at`: timestamp nullable con zona horaria (`softDeletesTz`).
- **Restricciones CHECK**:
  - `flowt_categories_kind_check`: `CHECK (kind IN ('expense', 'income', 'both'))`.
  - `flowt_categories_owner_check`: `CHECK ((user_id IS NULL) = (code IS NOT NULL))` (categorías del sistema sin usuario y con código; categorías propias con usuario y sin código).
- **Índices**:
  - Índice: `user_id`.
  - Índice único parcial del sistema: `CREATE UNIQUE INDEX flowt_categories_system_code_index ON flowt_categories (code) WHERE user_id IS NULL;`.
  - Índice único parcial por usuario: `CREATE UNIQUE INDEX flowt_categories_user_label_index ON flowt_categories (user_id, LOWER(label)) WHERE user_id IS NOT NULL AND deleted_at IS NULL;` (etiqueta única por cuenta insensible a mayúsculas entre no eliminadas).
- **Semilla del sistema**: 18 categorías creadas en la migración: 11 de gasto (`alimentacion`, `vivienda`, `transporte`, `restaurantes`, `ocio`, `salud`, `compras`, `tecnologia`, `formacion`, `inversion`, `otros_gastos`) y 7 de ingreso (`nomina`, `trabajos`, `ventas`, `intereses`, `regalos`, `reembolsos`, `otros_ingresos`).

### flowt_transactions

UUIDv7 generado por `HasUuidV7`. Operaciones financieras reales. No contiene borrado lógico: la rectificación contable se realiza mediante anulación (`status = 'voided'`).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `kind`: cadena (VARCHAR 20), tipo de operación (`income`, `expense`, `transfer`, `adjustment`).
  - `status`: cadena (VARCHAR 20, por defecto `'posted'`), estado contable (`posted`, `voided`).
  - `concept`: cadena obligatoria (VARCHAR 500), concepto de la operación.
  - `amount_minor`: entero grande positivo (BIGINT), importe total cabecera en unidades mínimas de la divisa (mayor que 0).
  - `currency`: código ISO 4217 de 3 caracteres en mayúsculas (CHAR 3).
  - `occurred_at`: timestamp con zona horaria (TIMESTAMPTZ), instante en que ocurrió la operación en UTC.
  - `category_id`: UUIDv7 nullable, clave foránea referenciando a `flowt_categories.id` (`restrictOnDelete`).
  - `subscription_id`: UUIDv7 nullable, clave foránea referenciando a `flowt_subscriptions.id` (`restrictOnDelete`). Vínculo opcional de un gasto a una suscripción propia.
  - `financial_account_id`: UUIDv7 nullable, clave foránea referenciando a `flowt_financial_accounts.id` (`restrictOnDelete`). Cuenta financiera o banco de procedencia de la operación (Fase 7.2).
  - `original_concept`: cadena nullable (VARCHAR 500), concepto original tal como llegó del banco antes de ser editado por el usuario (Fase 7.2).
  - `source`: cadena (VARCHAR 30, por defecto `'manual'`), procedencia del registro.
  - `notes`: texto nullable (TEXT), notas adicionales (hasta 2000 caracteres).
  - `posted_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante de contabilización.
  - `voided_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante de anulación.
  - `tax_kind`: cadena nullable (VARCHAR 32), marca «Renta» del usuario: un tipo de `Flowt\Transactions\TaxKind` o `none` para descartar la propuesta. Siempre manda sobre `suggested_tax_kind`.
  - `suggested_tax_kind`: cadena nullable (VARCHAR 32), tipo de Renta que propone la IA.
  - `tax_reviewed_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), cuándo revisó la IA el movimiento para la Renta (al leer el correo o con `flowt:tax:review`).
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
- **Restricciones CHECK**:
  - `flowt_transactions_tax_kind_check` y `flowt_transactions_suggested_tax_kind_check`: solo los tipos del catálogo (y `none` en la marca del usuario).
  - `flowt_transactions_kind_check`: `CHECK (kind IN ('income', 'expense', 'transfer', 'adjustment'))`.
  - `flowt_transactions_status_check`: `CHECK (status IN ('posted', 'voided'))`.
  - `flowt_transactions_amount_check`: `CHECK (amount_minor > 0)`.
  - `flowt_transactions_currency_check`: `CHECK (currency ~ '^[A-Z]{3}$')`.
- **Índices**:
  - Índice cronológico: `(user_id, occurred_at DESC, id DESC)`.
  - Índice por tipo: `(user_id, kind, occurred_at DESC)`.
  - Índice por categoría: `(category_id)`.
  - Índice por cuenta financiera: `(financial_account_id)`.
  - Índice parcial por suscripción: `CREATE INDEX flowt_transactions_subscription_index ON flowt_transactions (subscription_id, occurred_at DESC) WHERE subscription_id IS NOT NULL;`.

### flowt_transaction_entries

UUIDv7 generado por `HasUuidV7`. Asientos contables individuales que reflejan el efecto con signo de un movimiento sobre una cartera. Tabla inmutable de solo inserción (`UPDATED_AT = null`).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `transaction_id`: UUIDv7, clave foránea referenciando a `flowt_transactions.id` con restricción de borrado (`restrictOnDelete`).
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`). Refuerzo de propiedad y aislamiento a nivel de asiento.
  - `wallet_id`: UUIDv7, clave foránea referenciando a `flowt_wallets.id` con restricción de borrado (`restrictOnDelete`).
  - `amount_minor`: entero grande con signo (BIGINT), importe con signo en unidades mínimas (positivo entra, negativo sale). Restricción CHECK (`amount_minor <> 0`).
  - `created_at`: timestamp con zona horaria (TIMESTAMPTZ), instante de inserción. Inmutable.
- **Restricciones CHECK**:
  - `flowt_transaction_entries_amount_check`: `CHECK (amount_minor <> 0)`.
- **Índices**:
  - Índice para historial y saldo: `(wallet_id, created_at, id)`.
  - Índice por movimiento: `(transaction_id)`.
  - Índice por cuenta y cartera: `(user_id, wallet_id)`.

### Definición de saldo

No existe columna de saldo persistida en `flowt_wallets`. El saldo de una cartera es un valor derivado calculado exclusivamente por `Flowt\Wallets\WalletBalances` sumando los asientos de movimientos con estado contabilizado (`status = 'posted'`):

```sql
SELECT SUM(e.amount_minor) AS balance_minor
FROM flowt_transaction_entries AS e
JOIN flowt_transactions AS t ON t.id = e.transaction_id
WHERE e.user_id = :userId
  AND e.wallet_id = :walletId
  AND t.status = 'posted';
```

- Los asientos de movimientos anulados (`status = 'voided'`) no computan en el saldo.
- Las carteras sin asientos no devuelven registros en la agregación y su saldo es `0`.
- Una cartera tiene historial (`WalletBalances::hasHistory`) si existe cualquier asiento vinculado en `flowt_transaction_entries`, impidiendo su borrado lógico (HTTP 409).

### flowt_wallet_debt_entries

UUIDv7 generado por `HasUuidV7`. Libro de apuntes de deuda entre carteras (Fase 7.3, ADR-0008). Cada fila refleja un préstamo originado por subsanar déficit (`amount_minor > 0`) o una devolución de deuda amortizada (`amount_minor < 0`) ligada a un movimiento de transferencia o ingreso.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `borrower_wallet_id`: UUIDv7, clave foránea referenciando a `flowt_wallets.id` con restricción de borrado (`restrictOnDelete`). Cartera que recibe el préstamo y asume la deuda.
  - `lender_wallet_id`: UUIDv7, clave foránea referenciando a `flowt_wallets.id` con restricción de borrado (`restrictOnDelete`). Cartera que aportó los fondos y ostenta el derecho de cobro.
  - `transaction_id`: UUIDv7, clave foránea referenciando a `flowt_transactions.id` con restricción de borrado (`restrictOnDelete`). Movimiento financiero que produjo el préstamo o la devolución.
  - `amount_minor`: entero grande con signo (BIGINT), importe en unidades mínimas de la divisa (positivo representa préstamo, negativo representa devolución). Restricción CHECK (`amount_minor <> 0`).
  - `created_at`: timestamp con zona horaria (TIMESTAMPTZ), instante de creación del apunte. Inmutable.
- **Restricciones CHECK**:
  - `flowt_wallet_debt_entries_check`: `CHECK (amount_minor <> 0 AND borrower_wallet_id <> lender_wallet_id)`.
- **Índices**:
  - Índice compuesto por cuenta y deudora: `(user_id, borrower_wallet_id)`.
  - Índice por movimiento: `(transaction_id)`.

### flowt_wallet_extra_applications

UUIDv7 generado por `HasUuidV7`. Registro de aportaciones extra de nómina aplicadas por cartera y mes (Fase 7.3, ADR-0008). Indica qué movimiento de nómina activó la aportación extra en un mes de calendario local (`AAAA-MM`).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `wallet_id`: UUIDv7, clave foránea referenciando a `flowt_wallets.id` con restricción de borrado (`restrictOnDelete`). Cartera receptora de la aportación extra.
  - `month`: cadena de 7 caracteres (CHAR 7), mes de aplicación en formato `YYYY-MM` según la zona horaria de la cuenta del usuario.
  - `transaction_id`: UUIDv7, clave foránea referenciando a `flowt_transactions.id` con restricción de borrado (`restrictOnDelete`). Movimiento de ingreso que aplicó la extra.
  - `created_at`: timestamp con zona horaria (TIMESTAMPTZ), instante de inserción.
- **Restricciones CHECK**:
  - `flowt_wallet_extra_applications_month_check`: `CHECK (month ~ '^[0-9]{4}-(0[1-9]|1[0-2])$')`.
- **Índices**:
  - Índice de unicidad compuesto: `UNIQUE (wallet_id, month, transaction_id)`.
  - Índice por movimiento: `(transaction_id)`.

### flowt_transaction_compensations

UUIDv7 generado por `HasUuidV7`. Enlace normalizado entre un ingreso y un gasto de la misma divisa y cuenta para reflejar compensaciones de gastos compartidos o reembolsos (Fase 7.3, ADR-0008). No genera asientos contables ni desplaza dinero entre carteras: únicamente minora el gasto neto disponible del movimiento.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `income_transaction_id`: UUIDv7, clave foránea referenciando a `flowt_transactions.id` (`restrictOnDelete`). Movimiento de tipo ingreso que cubre o compensa.
  - `expense_transaction_id`: UUIDv7, clave foránea referenciando a `flowt_transactions.id` (`restrictOnDelete`). Movimiento de tipo gasto que resulta compensado.
  - `amount_minor`: entero grande positivo (BIGINT), importe compensado en unidades mínimas de la divisa (mayor que 0).
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
- **Restricciones CHECK**:
  - `flowt_transaction_compensations_check`: `CHECK (amount_minor > 0 AND income_transaction_id <> expense_transaction_id)`.
- **Índices**:
  - Índice de unicidad compuesto: `UNIQUE (income_transaction_id, expense_transaction_id)`.
  - Índice por gasto: `(expense_transaction_id)`.
  - Índice por usuario: `(user_id)`.

### Derivación de deudas, extras y compensaciones

Ninguna de estas tres magnitudes financieras se almacena como saldo o estado mutable en las tablas principales:
- **Deuda pendiente (`WalletDebts`)**: El saldo pendiente de una deuda se calcula exclusivamente agregando los apuntes en `flowt_wallet_debt_entries` cuyos movimientos asociados continúen contabilizados (`flowt_transactions.status = 'posted'`). Si un movimiento de préstamo o devolución se anula (`status = 'voided'`), su efecto sobre la deuda se revierte de forma automática en la consulta de agregación sin borrar ni alterar filas en `flowt_wallet_debt_entries`.
- **Aportación extra aplicada**: Una cartera se considera que ya ha recibido su aportación extra en un mes determinado si existe un registro en `flowt_wallet_extra_applications` para dicho mes cuyo movimiento permanezca con `status = 'posted'`. Si la nómina que aplicó la extra es anulada, la extra vuelve a estar disponible para ese mes inmediatamente.
- **Compensación vigente (`TransactionCompensations`)**: Un enlace en `flowt_transaction_compensations` solo computa en `compensated_minor` y en `net_amount_minor` mientras **ambos** movimientos (el ingreso y el gasto) permanezcan con estado `posted`. Al anular cualquiera de los dos movimientos, el enlace deja de contar y el otro movimiento recupera automáticamente su disponible sin borrar la fila relacional. Quitar explícitamente un enlace (`DELETE /compensations/{other}`) elimina físicamente la fila en `flowt_transaction_compensations`.

### flowt_subscriptions

UUIDv7 generado por `HasUuidV7`. Almacena las suscripciones periódicas de cada usuario (Fase 7.4, ADR-0009).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `wallet_id`: UUIDv7 nullable, clave foránea referenciando a `flowt_wallets.id` con restricción de borrado (`restrictOnDelete`). Cartera asignada explícitamente para imputar el gasto mensual. Nulo si se imputa a la cartera de suscripciones de la divisa.
  - `name`: cadena obligatoria (VARCHAR 100), nombre del servicio o suscripción.
  - `total_amount_minor`: entero grande (BIGINT), precio completo de la suscripción en unidades mínimas de la divisa (mayor o igual que 0).
  - `user_amount_minor`: entero grande nullable (BIGINT), importe que paga el usuario en unidades mínimas si el gasto es compartido (entre 0 y `total_amount_minor`). Nulo si el usuario paga el total.
  - `currency`: código ISO 4217 de 3 caracteres en mayúsculas (CHAR 3).
  - `frequency`: cadena (VARCHAR 20), frecuencia del ciclo de cobro (`monthly`, `quarterly`, `semiannual`, `annual`). Restricción CHECK.
  - `start_date`: fecha (DATE), fecha que ancla el ciclo de facturación.
  - `payment_day`: entero corto (SMALLINT), día del mes en que se procesa el cobro (1–31). Restricción CHECK.
  - `category`: cadena (VARCHAR 30), categoría de la suscripción (`streaming`, `musica`, `software`, `gaming`, `fitness`, `noticias`, `otros`). Restricción CHECK.
  - `color`: cadena de 7 caracteres (CHAR 7), color hexadecimal (`#rrggbb`). Restricción CHECK.
  - `is_active`: booleano (BOOLEAN por defecto `true`), estado activo o archivado.
  - `cancel_effective_date`: fecha nullable (DATE), fecha a partir de la cual la baja programada se hace efectiva en el huso horario del usuario. Nulo si no está programada la baja.
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
  - `deleted_at`: timestamp nullable con zona horaria (`softDeletesTz`).
- **Restricciones CHECK**:
  - `flowt_subscriptions_frequency_check`: `CHECK (frequency IN ('monthly', 'quarterly', 'semiannual', 'annual'))`.
  - `flowt_subscriptions_category_check`: `CHECK (category IN ('streaming', 'musica', 'software', 'gaming', 'fitness', 'noticias', 'otros'))`.
  - `flowt_subscriptions_amount_check`: `CHECK (total_amount_minor >= 0 AND (user_amount_minor IS NULL OR (user_amount_minor >= 0 AND user_amount_minor <= total_amount_minor)))`.
  - `flowt_subscriptions_payment_day_check`: `CHECK (payment_day BETWEEN 1 AND 31)`.
  - `flowt_subscriptions_currency_check`: `CHECK (currency ~ '^[A-Z]{3}$')`.
  - `flowt_subscriptions_color_check`: `CHECK (color ~ '^#[0-9a-f]{6}$')`.
- **Índices**:
  - Índice compuesto por usuario y estado activo: `(user_id, is_active)`.
  - Índice por cartera: `(wallet_id)`.

### flowt_user_settings

Almacena las preferencias financieras y el PIN de privacidad de la interfaz de cada cuenta en Flowt (Fase 7.4, ADR-0009). Dispone de como máximo una fila por usuario; si no existe, la aplicación expone los valores por defecto sin persistirlos.

- **Campos**:
  - `user_id`: UUIDv7, clave primaria y clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `base_currency`: código ISO 4217 de 3 caracteres en mayúsculas (CHAR 3, por defecto `'EUR'`). Restricción CHECK.
  - `period_start`: cadena (VARCHAR 10, por defecto `'1'`), inicio del periodo contable: `'payroll'` (día del movimiento de nómina) o un día fijo del mes del 1 al 28. Restricción CHECK.
  - `weekly_hours`: entero corto nullable (SMALLINT), horas laborales semanales (1–80) para el cálculo del valor del tiempo. Restricción CHECK.
  - `small_purchase_threshold_minor`: entero (INTEGER por defecto 1000), umbral en unidades mínimas (100–10000) por debajo del cual un gasto se considera compra pequeña. Restricción CHECK.
  - `highlighted_figure`: cadena nullable (VARCHAR 128), identificador de la métrica destacada en el panel principal.
  - `privacy_pin_hash`: cadena nullable (VARCHAR 255), hash del PIN numérico de 4 a 8 dígitos para ocultar saldos en la interfaz. Nulo si no está configurado.
  - `failed_pin_attempts`: entero corto (SMALLINT por defecto 0), contador de intentos fallidos consecutivos de verificación, modificación o retirada de PIN. Restricción CHECK (`failed_pin_attempts >= 0`).
  - `pin_locked_until`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante hasta el cual el PIN permanece bloqueado tras alcanzar 5 fallos consecutivos (bloqueo de 5 minutos).
  - `updated_at`: timestamp con zona horaria (TIMESTAMPTZ), instante de última modificación.
- **Restricciones CHECK**:
  - `flowt_user_settings_period_check`: `CHECK (period_start = 'payroll' OR period_start ~ '^([1-9]|1[0-9]|2[0-8])$')`.
  - `flowt_user_settings_values_check`: `CHECK ((weekly_hours IS NULL OR weekly_hours BETWEEN 1 AND 80) AND small_purchase_threshold_minor BETWEEN 100 AND 10000 AND failed_pin_attempts >= 0)`.
  - `flowt_user_settings_currency_check`: `CHECK (base_currency ~ '^[A-Z]{3}$')`.
- **Restricciones e índices**:
  - Clave primaria sobre `user_id`.

### flowt_financial_accounts

UUIDv7 generado por `HasUuidV7`. Almacena las cuentas de origen o entidades financieras (los bancos) de cada usuario (Fase 7.2, ADR-0011). No sustituye a las carteras ni almacena saldos ni números completos de tarjeta o cuenta.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `name`: cadena obligatoria (VARCHAR 120), nombre descriptivo de la cuenta o entidad.
  - `institution`: cadena nullable (VARCHAR 120), nombre de la institución financiera.
  - `masked_identifier`: cadena nullable (VARCHAR 40), identificador enmascarado (p. ej. últimos 4 dígitos; nunca números completos).
  - `currency`: código ISO 4217 de 3 caracteres en mayúsculas (CHAR 3). Restricción CHECK.
  - `is_active`: booleano (BOOLEAN por defecto `true`), estado activo o archivado.
  - `catalog_key`: cadena nullable (VARCHAR 80), clave identificadora del banco en el catálogo de entidades financieras.
  - `anchor_balance_minor`: entero grande nullable (BIGINT), saldo de referencia (ancla) en unidades mínimas de la divisa.
  - `anchored_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante en que se anotó el saldo de referencia.
  - `last_offset_minor`: entero grande nullable (BIGINT), desfase o ajuste auxiliar del ancla en unidades mínimas.
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
  - `deleted_at`: timestamp nullable con zona horaria (`softDeletesTz`).
- **Restricciones CHECK**:
  - `flowt_financial_accounts_currency_check`: `CHECK (currency ~ '^[A-Z]{3}$')`.
- **Índices**:
  - Índice único parcial: `CREATE UNIQUE INDEX flowt_financial_accounts_name_index ON flowt_financial_accounts (user_id, lower(name)) WHERE is_active AND deleted_at IS NULL;` (nombre único por usuario entre bancos activos no eliminados; la aplicación normaliza sin distinguir acentos ni mayúsculas).

### migration_runs

UUIDv7 generado por `HasUuidV7`. Registra las ejecuciones del proceso de importación desde un sistema anterior (Fase 7.2, ADR-0011).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `source`: cadena (VARCHAR 60), identificador del sistema origen (por ejemplo, `flowt_firestore`).
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `status`: cadena (VARCHAR 20, por defecto `'running'`), estado de la ejecución (`running`, `completed`, `failed`, `rolled_back`). Restricción CHECK.
  - `started_at`: timestamp con zona horaria (TIMESTAMPTZ), instante de inicio.
  - `completed_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante de finalización.
  - `summary`: objeto JSONB nullable (`jsonb`), resumen agregado con recuentos e incidencias; no contiene conceptos, importes ni datos personales.
- **Restricciones CHECK**:
  - `migration_runs_status_check`: `CHECK (status IN ('running', 'completed', 'failed', 'rolled_back'))`.
- **Índices**:
  - Índice compuesto: `(user_id, source, started_at)`.

### migration_id_mappings

UUIDv7 generado por `HasUuidV7`. Almacena la correspondencia entre los identificadores del sistema anterior y las filas en este backend (Fase 7.2, ADR-0011). Es el mecanismo central que confiere repetibilidad e idempotencia a la importación: una entidad de origen siempre enlaza a la misma fila de destino.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `migration_run_id`: UUIDv7 nullable, clave foránea referenciando a `migration_runs.id` (`nullOnDelete`), última ejecución que creó o actualizó la correspondencia.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `source`: cadena (VARCHAR 60), sistema origen (`flowt_firestore`).
  - `source_entity`: cadena (VARCHAR 100), tipo o colección de entidad origen (`huchas`, `movimientos`, `categorias`, `bancos`, `suscripciones`, `compensaciones`, `debt_openings`, `balance_adjustments`, `bancos_inferidos`, `movimientos_financial`).
  - `source_id`: cadena (VARCHAR 512), identificador del documento en el sistema de origen.
  - `target_table`: cadena (VARCHAR 100), tabla de destino en PostgreSQL.
  - `target_id`: UUID, identificador de la fila en la tabla de destino.
  - `source_hash`: cadena nullable (VARCHAR 128), hash SHA-256 del documento normalizado de origen para detección de cambios sin almacenar datos privados.
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
- **Restricciones e índices**:
  - Restricción de unicidad compuesta: `UNIQUE (source, source_entity, source_id, user_id)` (`migration_id_mappings_source_unique`).
  - Índice compuesto: `(user_id, target_table, target_id)`.

### flowt_mail_connections

UUIDv7 generado por `HasUuidV7`. Almacena la conexión OAuth de solo lectura con Gmail de cada usuario en Flowt (Fase 7.5a, ADR-0015). Como máximo una fila por usuario (`UNIQUE (user_id)`).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea única referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `gmail_account`: cadena obligatoria (VARCHAR 255), dirección de la cuenta de Gmail conectada.
  - `token`: texto nullable (TEXT), objeto OAuth (`access_token`, `refresh_token`, `expires_at`) cifrado en reposo mediante el cast `encrypted:array` de Eloquent y oculto en serialización. Nulo cuando la conexión está desconectada.
  - `status`: cadena (VARCHAR 20, por defecto `'active'`), estado de la conexión (`active`, `disconnected`). Restricción CHECK.
  - `last_history_id`: cadena nullable (VARCHAR 255), último identificador de historial de Gmail observado al conectar (preparado para notificaciones push en 7.5b).
  - `read_from_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante en UTC a partir del cual se leen correos de esa cuenta (fijado al conectar por primera vez o al cambiar a otra dirección de Gmail).
  - `last_read_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante en UTC en que se completó con éxito el último listado de mensajes en Gmail.
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
- **Restricciones CHECK**:
  - `flowt_mail_connection_status_check`: `CHECK (status IN ('active', 'disconnected'))`.
- **Restricciones e índices**:
  - Clave primaria sobre `id`.
  - Restricción de unicidad `UNIQUE (user_id)`.

### flowt_mail_settings

UUIDv7 generado por `HasUuidV7`. Almacena los ajustes de lectura y extracción de correos bancarios por cuenta (Fase 7.5a, ADR-0015). Como máximo una fila por usuario (`UNIQUE (user_id)`); si no existe, `MailSettings::forUser()` devuelve una instancia en memoria con los valores por defecto sin persistirla.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea única referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `gemini_api_key`: texto nullable (TEXT), clave de API de Gemini del propio usuario cifrada en reposo mediante el cast `encrypted` de Eloquent y oculta en serialización.
  - `model`: cadena (VARCHAR 100, por defecto `'gemini-3.5-flash'`), identificador del modelo de Gemini.
  - `senders`: array JSONB (JSONB por defecto `'[]'`), lista de direcciones de correo exactas de remitentes bancarios autorizados en minúsculas.
  - `retention_days`: entero sin signo (INTEGER por defecto `90`), días de conservación del cuerpo (`body`) del correo antes de su vaciado por `flowt:mail:prune`. Restricción CHECK (`1..3650`).
  - `confidence_threshold`: entero sin signo (INTEGER por defecto `90`), umbral de confianza configurado por el usuario (`0..100`; en el alta automática se aplica `max(90, confidence_threshold)`). Restricción CHECK.
  - `enabled`: booleano (BOOLEAN por defecto `false`), indica si la sincronización automática está activa para la cuenta.
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
- **Restricciones CHECK**:
  - `flowt_mail_settings_limits_check`: `CHECK (retention_days BETWEEN 1 AND 3650 AND confidence_threshold BETWEEN 0 AND 100)`.
- **Restricciones e índices**:
  - Clave primaria sobre `id`.
  - Restricción de unicidad `UNIQUE (user_id)`.

### flowt_bank_emails

UUIDv7 generado por `HasUuidV7`. Registro propio de correos bancarios detectados en Gmail, su estado de procesamiento, las propuestas extraídas y los movimientos contables generados (Fase 7.5a, ADR-0015).

### automation_penalty_rules

UUIDv7 generado por `HasUuidV7`. Almacena la configuración de la regla de penalización automática de cada cuenta para los déficits de entrenamiento de Zenith (Fase 9.2, ADR-0014). Dispone de como máximo una fila por usuario; si no existe, la API expone los valores por defecto (desactivada, 10,00 EUR) sin persistirla.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `gmail_account`: cadena nullable (VARCHAR 255), cuenta de Gmail de la que procede el mensaje.
  - `gmail_message_id`: cadena obligatoria (VARCHAR 100), identificador único del mensaje en Gmail.
  - `gmail_thread_id`: cadena nullable (VARCHAR 100), identificador del hilo en Gmail.
  - `gmail_url`: cadena obligatoria (VARCHAR 255), enlace directo al mensaje en la interfaz web de Gmail (`https://mail.google.com/mail/u/0/#all/{gmail_message_id}`).
  - `sender`: cadena (VARCHAR 500, por defecto `''`), cabecera `From` del mensaje.
  - `subject`: cadena (VARCHAR 1000, por defecto `''`), asunto del mensaje.
  - `received_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), fecha de recepción del correo en UTC (`internalDate` o cabecera `Date`).
  - `body`: texto nullable (TEXT), cuerpo del mensaje en texto plano (recortado a 100.000 caracteres). Se vacía a `null` cuando vence el plazo `retention_days` sin borrar la fila.
  - `authenticated`: booleano (BOOLEAN por defecto `false`), `true` únicamente si la primera cabecera `Authentication-Results` de Google (`mx.google.com;`) acredita `dmarc=pass` y `header.from` coincide con el dominio del remitente.
  - `status`: cadena (VARCHAR 20, por defecto `'pending'`), estado del correo (`pending`, `processing`, `processed`, `failed`, `needs_review`, `discarded`). Restricción CHECK.
  - `error_reason`: cadena nullable (VARCHAR 500), motivo acotado por el que el correo falló o pasó a revisión.
  - `attempts`: entero sin signo (INTEGER por defecto `0`), número de intentos de procesamiento consumidos.
  - `extracted_movements`: array JSONB nullable (`jsonb`), lista de movimientos propuestos por Gemini o por el analizador de respaldo.
  - `transaction_ids`: array JSONB (JSONB por defecto `'[]'`), lista de UUID de los movimientos creados en `flowt_transactions`.
  - `processing_token`: UUID nullable, token efímero de reclamación del trabajador actual (oculto en serialización).
  - `processing_started_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante en que el trabajador reclamó el correo en estado `processing`.
  - `processed_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante en que se contabilizaron sus movimientos.
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
- **Restricciones CHECK**:
  - `flowt_bank_email_status_check`: `CHECK (status IN ('pending', 'processing', 'processed', 'failed', 'needs_review', 'discarded'))`.
- **Restricciones e índices**:
  - Clave primaria sobre `id`.
  - Restricción de unicidad compuesta: `UNIQUE (user_id, gmail_message_id)` (impide importar dos veces el mismo mensaje de Gmail para un usuario).
  - Índice compuesto para listado y cola de trabajo: `(user_id, status, created_at)`.

### flowt_mail_movements

UUIDv7 generado por `HasUuidV7`. Tabla de enlace e idempotencia entre cada posición de movimiento de un correo bancario y el movimiento contable creado en `flowt_transactions` (Fase 7.5a, ADR-0015). No tiene columnas `created_at`/`updated_at` (`$timestamps = false`) y se escribe en la misma transacción de base de datos que `PostTransaction` y el estado final del correo.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `bank_email_id`: UUIDv7, clave foránea referenciando a `flowt_bank_emails.id` con restricción de borrado (`restrictOnDelete`).
  - `movement_index`: entero sin signo (INTEGER), índice ordinal (`0..N`) del movimiento dentro del correo.
  - `transaction_id`: UUIDv7, clave foránea referenciando a `flowt_transactions.id` con restricción de borrado (`restrictOnDelete`).
- **Restricciones e índices**:
  - Clave primaria sobre `id`.
  - Restricción de unicidad compuesta: `UNIQUE (bank_email_id, movement_index)` (impide contabilizar dos veces el mismo movimiento de un correo).
  - Restricción de unicidad: `UNIQUE (transaction_id)`.

  - `enabled`: booleano (BOOLEAN, por defecto `false`), estado de activación de la regla.
  - `amount_minor`: entero (INTEGER, por defecto `1000`), importe por entrenamiento no realizado en unidades mínimas de la divisa (1–100000).
  - `currency`: código ISO 4217 de 3 caracteres en mayúsculas (VARCHAR 3, por defecto `'EUR'`).
  - `source_wallet_id`: UUIDv7 nullable, clave foránea referenciando a `flowt_wallets.id` (`nullOnDelete`), cartera de origen del traspaso de la multa.
  - `target_wallet_id`: UUIDv7 nullable, clave foránea referenciando a `flowt_wallets.id` (`nullOnDelete`), cartera de destino del traspaso de la multa.
  - `activated_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante UTC de la activación.
  - `activation_week_start`: fecha nullable (DATE), lunes de la semana local en el momento de la activación.
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
- **Restricciones e índices**:
  - Restricción de unicidad: `UNIQUE (user_id)` (`automation_penalty_rules_user_id_unique`), asegurando una única regla por usuario.

### automation_penalties

UUIDv7 generado por `HasUuidV7`. Registra el estado individual de cada unidad ordinal de penalización por semana y usuario ante déficits de entrenamientos de fuerza (Fase 9.2, ADR-0014).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `week_start`: fecha (DATE), lunes de la semana evaluada.
  - `unit`: entero (INTEGER / SMALLINT), número ordinal del entrenamiento faltante en la semana (1 a 7).
  - `amount_minor`: entero (INTEGER), importe congelado en unidades menores al solicitar la multa.
  - `currency`: código ISO 4217 de 3 caracteres en mayúsculas (VARCHAR 3).
  - `source_wallet_id`: UUIDv7 nullable, cartera de origen del traspaso.
  - `target_wallet_id`: UUIDv7 nullable, cartera de destino del traspaso.
  - `status`: cadena (VARCHAR 20), estado del ciclo de vida de la penalización (`requested`, `posted`, `refund_requested`, `refunded`, `rejected`, `skipped`, `imported`). `imported` (Fase 9.4) es una multa que ya cobró el worker antiguo: ocupa su unidad para no volver a cobrarla, no tiene carteras ni movimiento propio y nunca se reembolsa desde el backend.
  - `rejection_reason`: cadena nullable (VARCHAR 255), motivo en caso de rechazo emitido por Flowt.
  - `transaction_id`: UUIDv7 nullable, clave foránea o enlace al movimiento contable generado en `flowt_transactions`.
  - `requested_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante de emisión del evento de cobro.
  - `posted_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante de confirmación del traspaso.
  - `refund_requested_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante de emisión de la solicitud de devolución.
  - `refunded_at`: timestamp nullable con zona horaria (TIMESTAMPTZ), instante de confirmación de anulación contable.
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
- **Restricciones e índices**:
  - Restricción de unicidad compuesta: `UNIQUE (user_id, week_start, unit)` (`automation_penalties_user_week_unit_unique`), clave de negocio que previene duplicidades y confiere idempotencia ante reentregas de eventos.
  - Índice compuesto: `(user_id, week_start)`.

### flowt_penalty_transactions

UUIDv7 generado por `HasUuidV7`. Registro de correspondencia e idempotencia financiera en Flowt que vincula cada penalización con su movimiento contable en el libro de movimientos (Fase 9.3, ADR-0014).

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `penalty_id`: UUIDv7, identificador de la penalización originaria en `automation_penalties`.
  - `user_id`: UUIDv7, clave foránea referenciando a `users.id` con restricción de borrado (`restrictOnDelete`).
  - `transaction_id`: UUIDv7 nullable, clave foránea referenciando a `flowt_transactions.id` (`nullOnDelete`).
  - `status`: cadena (VARCHAR 20), estado de la transacción de multa (`posted`, `voided`, `rejected`).
  - `rejection_reason`: cadena nullable (VARCHAR 255), motivo de rechazo en caso de que las carteras de origen o destino no cumplan los requisitos.
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
- **Restricciones e índices**:
  - Restricción de unicidad: `UNIQUE (penalty_id)` (`flowt_penalty_transactions_penalty_id_unique`), garantizando que una misma penalización no genere traspasos duplicados.
  - Índice: `user_id`.

### flowt_receipts

UUIDv7 generado por `HasUuidV7`. Detalle de ticket de un gasto propio y, si se repartió, la parte de cada persona (paridad con el campo `ticket` de la aplicación Flowt; guía en [docs/flowt/tickets.md](docs/flowt/tickets.md)). Es descriptivo: el importe del gasto sigue siendo el total pagado y el reparto no mueve saldos.

- **Campos**:
  - `id`: UUIDv7, clave primaria.
  - `user_id`: UUIDv7, clave foránea a `users.id` (`restrictOnDelete`), con índice.
  - `transaction_id`: UUIDv7, clave foránea única a `flowt_transactions.id` (`restrictOnDelete`): como máximo un ticket por movimiento.
  - `merchant`: VARCHAR 120, comercio.
  - `lines`: JSONB, lista de `{description, quantity, amount_minor, people}`; `people` son índices de la lista de personas (vacía = todas).
  - `people`: JSONB nullable, lista de `{name, is_me, amount_minor}` calculada por `ReceiptSplit` sobre el importe del gasto; null si no hay reparto.
  - `scanned_at`: timestamp con zona horaria nullable, primera vez que el ticket llegó escaneado.
  - `created_at`, `updated_at`: `timestampsTz`.
- **Restricciones CHECK**:
  - `flowt_receipts_lines_check`: `lines` es un array de 1 a 150 elementos.
  - `flowt_receipts_people_check`: `people` es null o un array de 1 a 12 elementos.

### Diferencias respecto al diseño de docs/database/database.md

1. **Categorías añadidas**: Se incorpora la tabla `flowt_categories` y la columna `flowt_transactions.category_id`. El diseño preliminar de `docs/database/database.md` no contemplaba categorías en las transacciones (6.7); el inventario de la aplicación real (`docs/flowt/inventario-legacy.md`, colección `categorias`) acreditó su necesidad. Resuelto en Fase 7.1 (ADR-0007).
2. **Deuda como libro derivado**: En lugar de la tabla de deudas con columna de saldo pendiente mutable y estados (`flowt_wallet_debts`, diseño 6.6), la deuda se implementa como un libro de apuntes inmutable (`flowt_wallet_debt_entries`), derivando lo pendiente de la suma de movimientos contabilizados. Resuelto en Fase 7.3 (ADR-0008).
3. **Reglas de subsanar integradas en carteras**: En lugar de la tabla independiente `flowt_wallet_support_rules` (diseño 6.5), la configuración de subsanar se modela directamente como columnas en `flowt_wallets` (`top_up_source_wallet_id`, `top_up_target_minor`). Resuelto en Fase 7.3 (ADR-0008).
4. **Aportaciones extra por nómina**: Se añaden las columnas `extra_allocation_minor` y `extra_allocation_months` en `flowt_wallets` y la tabla relacional `flowt_wallet_extra_applications`, que no existían en el diseño preliminar de `docs/database/database.md`. Resuelto en Fase 7.3 (ADR-0008).
5. **Compensaciones implementadas**: La tabla `flowt_transaction_compensations` (diseño 6.9) se encuentra ya implementada y operativa con soporte de agregación derivada y anulación no destructiva. Resuelto en Fase 7.3 (ADR-0008).
6. **Campos en `flowt_transactions`**: La tabla incorpora las claves foráneas `financial_account_id` (cuentas financieras) y `original_concept` (Fase 7.2, ADR-0011), así como `subscription_id` (Fase 7.4, ADR-0009). El vínculo con los correos bancarios se modela mediante la tabla relacional `flowt_mail_movements` y el campo `source = 'email'` (Fase 7.5a, ADR-0015), en lugar de una columna `email_import_id` en `flowt_transactions`. La anulación se gestiona mediante `status = 'voided'` y `voided_at` (en lugar de `voids_transaction_id`).
7. **Tablas de correos bancarios y entregas de Flowt**: Las tablas `flowt_subscriptions` y `flowt_user_settings` se incorporaron en la Fase 7.4 (ADR-0009); `flowt_financial_accounts`, `migration_runs` y `migration_id_mappings` en la Fase 7.2 (ADR-0011); y en la Fase 7.5a (ADR-0015) los correos bancarios se implementan con `flowt_mail_connections`, `flowt_mail_settings`, `flowt_bank_emails` y `flowt_mail_movements` (en lugar de los nombres preliminares `flowt_email_imports` y `flowt_email_import_transactions` del diseño 6.10). No se edita `docs/database/database.md`, que se mantiene como diseño objetivo.

### Disparador `flowt_transaction_entries_guard`

Migración `2026_10_13_110000`. Antes de insertar un asiento comprueba que su `user_id` coincide con el de su movimiento y el de su cartera, y que la cartera tiene la divisa del movimiento; rechaza cualquier `UPDATE` sobre `flowt_transaction_entries`. Es una defensa en profundidad: la validación de negocio está en `Flowt\Transactions\Actions\PostTransaction`.

## Diferencias por resolver

| Diseño | Implementación | Tratamiento |
| --- | --- | --- |
| password_hash / display_name | password / name | D-02; no renombrar sin decisión y migración |
| pending | No existe | D-01 (ADR-0001); reservado para activación futura |
| Correo único solo no borrados | Implementado (índice parcial `WHERE deleted_at IS NULL`) | Resuelto en D-02 (ADR-0001) |
| TIMESTAMPTZ | timestamp de Laravel | Revisar por tarea antes de migrar datos |
| Tablas Platform/Flowt/Zenith | Núcleo, invitaciones, auditoría y aplicaciones | Construcción incremental por fases |
| outbox_messages (diseño 5.12) | producer, correlation_id, available_at | `outbox_messages` añade `producer`, `correlation_id` y `available_at` respecto al diseño preliminar de `docs/database/database.md` (5.12), permitiendo trazabilidad distribuida, módulo emisor explícito y reintentos de publicación con backoff. Resuelto en Fase 5 (ADR-0005) |
| flowt_categories (diseño 6.7) | Tabla flowt_categories y category_id en flowt_transactions | Añadidas en Fase 7.1 (ADR-0007) para reflejar las categorías fijas y propias de la aplicación legacy |
| Dependencias de Flowt (diseño 6.3, 6.5, 6.6, 6.9, 6.10, 6.11) | Implementadas | Deudas, reglas de subsanar, aportaciones extra y compensaciones resueltas en Fase 7.3 (ADR-0008). Suscripciones y ajustes resueltos en Fase 7.4 (ADR-0009). Cuentas bancarias e importador resueltos en Fase 7.2 (ADR-0011). Correos bancarios implementados en Fase 7.5a (ADR-0015) mediante `flowt_mail_connections`, `flowt_mail_settings`, `flowt_bank_emails` y `flowt_mail_movements` |

Consultar [decisiones](docs/decisions/README.md). El aislamiento de pruebas está implementado y verificado en la base `aether_backend_testing` con guardia en `tests/bootstrap.php`; nunca ejecutar `RefreshDatabase` contra la base de desarrollo.

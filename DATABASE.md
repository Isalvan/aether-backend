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
  - `created_at`, `updated_at`: timestamps con zona horaria (`timestampsTz`).
- **Restricciones CHECK**:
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

### Diferencias respecto al diseño de docs/database/database.md

1. **Categorías añadidas**: Se incorpora la tabla `flowt_categories` y la columna `flowt_transactions.category_id`. El diseño preliminar de `docs/database/database.md` no contemplaba categorías en las transacciones (6.7); el inventario de la aplicación real (`docs/flowt/inventario-legacy.md`, colección `categorias`) acreditó su necesidad. Resuelto en Fase 7.1 (ADR-0007).
2. **Deuda como libro derivado**: En lugar de la tabla de deudas con columna de saldo pendiente mutable y estados (`flowt_wallet_debts`, diseño 6.6), la deuda se implementa como un libro de apuntes inmutable (`flowt_wallet_debt_entries`), derivando lo pendiente de la suma de movimientos contabilizados. Resuelto en Fase 7.3 (ADR-0008).
3. **Reglas de subsanar integradas en carteras**: En lugar de la tabla independiente `flowt_wallet_support_rules` (diseño 6.5), la configuración de subsanar se modela directamente como columnas en `flowt_wallets` (`top_up_source_wallet_id`, `top_up_target_minor`). Resuelto en Fase 7.3 (ADR-0008).
4. **Aportaciones extra por nómina**: Se añaden las columnas `extra_allocation_minor` y `extra_allocation_months` en `flowt_wallets` y la tabla relacional `flowt_wallet_extra_applications`, que no existían en el diseño preliminar de `docs/database/database.md`. Resuelto en Fase 7.3 (ADR-0008).
5. **Compensaciones implementadas**: La tabla `flowt_transaction_compensations` (diseño 6.9) se encuentra ya implementada y operativa con soporte de agregación derivada y anulación no destructiva. Resuelto en Fase 7.3 (ADR-0008).
6. **Campos en `flowt_transactions`**: La tabla incorpora las claves foráneas `financial_account_id` (cuentas financieras) y `original_concept` (Fase 7.2, ADR-0011), así como `subscription_id` (Fase 7.4, ADR-0009). Queda pendiente `email_import_id` (correos bancarios, 7.5). La anulación se gestiona mediante `status = 'voided'` y `voided_at` (en lugar de `voids_transaction_id`).
7. **Tablas pendientes de entregas futuras**: Aún no existen en la base de datos `flowt_email_imports` ni `flowt_email_import_transactions`. Las tablas `flowt_subscriptions` y `flowt_user_settings` se incorporaron en la Fase 7.4 (ADR-0009), y `flowt_financial_accounts`, `migration_runs` y `migration_id_mappings` en la Fase 7.2 (ADR-0011). No se edita `docs/database/database.md`, que se mantiene como diseño objetivo.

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
| Dependencias de Flowt (diseño 6.3, 6.5, 6.6, 6.9, 6.10, 6.11) | Correos bancarios pendientes | Deudas, reglas de subsanar, aportaciones extra y compensaciones resueltas en Fase 7.3 (ADR-0008). Suscripciones y ajustes resueltos en Fase 7.4 (ADR-0009). Cuentas bancarias e importador resueltos en Fase 7.2 (ADR-0011). Correos bancarios en Fase 7.5 |

Consultar [decisiones](docs/decisions/README.md). El aislamiento de pruebas está implementado y verificado en la base `aether_backend_testing` con guardia en `tests/bootstrap.php`; nunca ejecutar `RefreshDatabase` contra la base de desarrollo.

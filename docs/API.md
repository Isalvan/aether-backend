# Contrato de API

## Disponible en el código

### Servicios y salud
- `GET /api/v1/health`: registrado en `PlatformServiceProvider`. Devuelve estado general (`ok`), timestamp y estado de conectividad con `database`, `redis` y `rabbitmq` (HTTP 200 o 503). No equivale a una prueba completa de consumo del broker.
- `GET /up`: comprobación de salud nativa de Laravel.
- `/api/documentation`: Swagger UI interactivo generado por L5 Swagger. Expone la documentación interactiva y permite probar los endpoints de salud y autenticación.
- `/`: vista inicial del framework.
- `GET /sanctum/csrf-cookie`: cookie CSRF para clientes de primera parte; no autentica por sí sola.

### Flujo de autenticación de primera parte (`routes/api.php`)
- `POST /api/v1/auth/register`: recibe `name`, `email`, `password` (no puede contener el byte nulo `\0`) e `invitation_token`. Exige invitación válida no expirada, crea la cuenta con estado `active` y rol `user` (ignorando roles enviados por cliente), consume la invitación de forma atómica y establece sesión de primera parte (HTTP 201).
- `POST /api/v1/auth/login`: recibe `email` y `password`. Autentica cuentas en estado `active`, rota la sesión, actualiza `last_login_at` y devuelve la identidad mínima (HTTP 200). Rechaza credenciales inválidas y cuentas inactivas con error genérico (HTTP 422).
- `GET /api/v1/auth/me`: requiere sesión activa de Sanctum (`auth:sanctum`). Devuelve el usuario autenticado (`id`, `name`, `email`, `status`, `role`, `has_password`, `google_linked`). Solicitudes anónimas o con cuenta inactiva devuelven HTTP 401.
- `POST /api/v1/auth/logout`: requiere sesión autenticada. Cierra la sesión web, la invalida y regenera el token CSRF (HTTP 204).

Las rutas de autenticación aplican middleware `web` y validación estricta. `register` y `login` comparten un límite de 10 peticiones por minuto por IP (`throttle:auth`); `me` y `logout` usan un límite aparte de 120 por minuto por cuenta (`throttle:session`).

### Google

Endpoints para el flujo de autenticación federada con Google OAuth y gestión de identidades vinculadas (`routes/auth/google.php` y `routes/account/identities.php`).

#### Endpoints de flujo OAuth (`/api/v1/auth/google`)

Aplican middleware `web` y `throttle:auth` (10 peticiones por minuto por IP).

- `POST /api/v1/auth/google/invitation`: prepara el registro federado guardando el token de invitación en la sesión del servidor para el posterior redireccionamiento a Google.
  - Middleware: `web` y `throttle:auth` (10 peticiones por minuto por IP).
  - Cuerpo JSON:
    - `invitation_token`: cadena obligatoria (token de invitación en claro de 64 caracteres).
  - Comportamiento:
    - Guarda el token en la sesión del servidor para el siguiente registro con Google (`intent=register`).
    - No revela si la invitación es válida ni comprueba su vigencia en este paso (prevención de enumeración de invitaciones). La validación formal y el consumo atómico se realizan en el callback de Google.
  - Respuesta: HTTP 204 No Content.
  - Errores: HTTP 419 (CSRF), HTTP 422 (error de validación en el cuerpo), HTTP 429 (límite de peticiones).

- `GET /api/v1/auth/google/redirect`: inicia el flujo OAuth guardando la intención en la sesión y redirigiendo a la pantalla de consentimiento de Google.
  - Parámetros de consulta (query string):
    - `intent`: cadena opcional (`login` [por defecto], `register`, `link`).
    - Ya no acepta `invitation_token` en la consulta; si se envía dicho parámetro en la query string, responde HTTP 422 Unprocessable Entity.
  - Comportamiento:
    - Si Google no está configurado (`client_id` vacío o no definido), redirige inmediatamente a `config('platform.auth.google_return_url')` con `?google=error&code=not_configured` sin llamar al proveedor.
    - Si `intent=link`: exige una sesión activa de un usuario autenticado. Sin sesión, redirige a la URL de retorno con `?google=error&code=unauthenticated`.
    - Si `intent=register`: requiere que el token de invitación haya sido guardado previamente en la sesión mediante `POST /api/v1/auth/google/invitation`. Sin token guardado en sesión, vuelve redirigiendo a la URL de retorno con `?google=error&code=not_allowed` sin enviar al usuario a Google.
    - Guarda en la sesión la intención (`intent`) y redirige (HTTP 302) a Google con el parámetro `state` (protección CSRF) y los scopes OpenID Connect: `openid email profile`.
  - Respuesta: HTTP 302 Found (redirección a Google o a la URL de retorno ante error previo).
  - Errores: HTTP 422 (si se incluye `invitation_token` en la consulta), HTTP 429 (límite de peticiones).

- `GET /api/v1/auth/google/callback`: receptor del retorno de Google tras la autorización del usuario.
  - Parámetros de consulta recibidos de Google: `code`, `state` (o parámetros de error del proveedor).
  - Comportamiento:
    - Valida `state` frente al almacenado en sesión. Si `state` es inválido, el usuario cancela en la pantalla de consentimiento o se produce un error del proveedor, redirige con `?google=error&code=provider_error`.
    - Si Google no está configurado: redirige a la URL de retorno con `?google=error&code=not_configured`.
    - Obtiene el perfil del usuario mediante Socialite. Requisito común e ineludible: el correo debe venir verificado (`email_verified = true`); si no lo está, redirige con `?google=error&code=email_not_verified`.
    - Procesa según la intención (`intent`):
      - `intent=login`:
        - Identidad (`sub`) ya vinculada a una cuenta `active`: inicia sesión (rota la sesión, almacena `session_version`, actualiza `last_login_at` y `last_used_at` en `user_identities`) y redirige con `?google=ok&action=login`.
        - Cuenta vinculada no activa (`disabled` o `deleted`): redirige con `?google=error&code=not_allowed`.
        - Identidad no vinculada: redirige con `?google=error&code=not_allowed` (mismo código genérico que el caso anterior: no permite saber si existe una cuenta con ese correo). **Nunca se vincula automáticamente por coincidencia de correo.**
      - `intent=register`:
        - Exige invitación válida y no expirada para el correo de Google (misma validación que el registro con contraseña).
        - Si es válida y el correo no está en uso por una cuenta no eliminada: crea la cuenta con estado `active`, rol `user`, sin contraseña (`password = null`), `email_verified_at` fijado, crea la identidad en `user_identities` y consume la invitación en una sola transacción atómica; inicia sesión (rota sesión, guarda `session_version` y `last_login_at`), audita `identity.user.registered_with_google` (actor y objetivo = usuario, sin correo ni `sub` en metadatos) y redirige con `?google=ok&action=registered`.
        - Si la invitación no es válida, ha expirado, ya fue consumida o el correo ya pertenece a una cuenta no eliminada: redirige con `?google=error&code=not_allowed`.
      - `intent=link`:
        - Con sesión iniciada: vincula la identidad a la cuenta actual registrando `linked_at` y `provider_email`, audita `identity.google.linked` (actor y objetivo = usuario, sin correo ni `sub` en metadatos) y redirige con `?google=ok&action=linked`. No exige que los correos coincidan.
        - Si la identidad de Google ya pertenece a otra cuenta o la cuenta actual ya tiene otra identidad de Google vinculada: redirige con `?google=error&code=already_linked`.
    - Siempre termina en una redirección (HTTP 302) a `config('platform.auth.google_return_url')` (por defecto `/console`) añadiendo los parámetros en query string. **Nunca devuelve datos del usuario ni tokens en la URL.**
  - Respuesta: HTTP 302 Found.
  - Errores: HTTP 429.

#### Tabla de valores de retorno de Google callback

La redirección final desde el callback siempre apunta a `config('platform.auth.google_return_url')` añadiendo uno de los siguientes conjuntos de parámetros en la query string:

| Tipo | Parámetro y valor | Significado |
| --- | --- | --- |
| Éxito | `?google=ok&action=login` | Inicio de sesión exitoso con una identidad de Google vinculada a una cuenta activa. |
| Éxito | `?google=ok&action=registered` | Registro exitoso de una nueva cuenta mediante Google consumiendo una invitación válida. |
| Éxito | `?google=ok&action=linked` | Vinculación exitosa de la identidad de Google a la cuenta del usuario autenticado. |
| Error | `?google=error&code=not_configured` | Google OAuth no está configurado en el servidor (`GOOGLE_CLIENT_ID` vacío o ausente). |
| Error | `?google=error&code=unauthenticated` | Se intentó vincular Google (`intent=link`) sin una sesión activa previa. |
| Error | `?google=error&code=email_not_verified` | El correo devuelto por Google no está marcado como verificado (`email_verified = false`). |
| Error | `?google=error&code=not_allowed` | Acceso o registro no permitido (código uniforme contra enumeración): en `login`, identidad no vinculada o cuenta asociada no activa; en `register`, invitación no válida o correo ya en uso. |
| Error | `?google=error&code=already_linked` | En `intent=link`, la identidad de Google ya pertenece a otra cuenta o la cuenta actual ya tiene una identidad de Google vinculada. |
| Error | `?google=error&code=provider_error` | Error de comunicación con Google, parámetro `state` inválido o ausente (fallo CSRF), o usuario que canceló el consentimiento. |

#### Identidades de la cuenta (`/api/v1/account/identities`)

Aplican middleware `web`, `account.session`, `auth:sanctum` y `throttle:session` (120 peticiones por minuto por cuenta).

- `GET /api/v1/account/identities`: lista las identidades externas vinculadas a la cuenta del usuario autenticado. **Nunca expone `provider_subject` ni datos internos.**
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "provider": "google",
          "provider_email": "usuario@gmail.com",
          "linked_at": "2026-10-12T19:00:00Z",
          "last_used_at": "2026-10-12T19:05:00Z"
        }
      ]
    }
    ```
  - Errores: HTTP 401 (sin sesión válida o cuenta inactiva), HTTP 429.

- `DELETE /api/v1/account/identities/google`: desvincula la identidad de Google de la cuenta autenticada. Aplica adicionalmente `throttle:sensitive` (6 peticiones por minuto por cuenta).
  - Comportamiento:
    - Es una operación idempotente si el usuario no tiene ninguna identidad de Google vinculada (devuelve HTTP 204).
    - Si la cuenta no tiene contraseña (`has_password: false`), rechaza la desvinculación respondiendo HTTP 409 Conflict (`{ "message": "..." }`) para evitar dejar la cuenta sin ningún mecanismo de acceso.
    - Si la cuenta tiene contraseña, elimina el registro en `user_identities`, audita `identity.google.unlinked` (actor y objetivo = usuario, sin correo ni `sub` en metadatos) y devuelve HTTP 204 No Content.
  - Respuesta: HTTP 204 No Content.
  - Errores: HTTP 401, HTTP 409 (la cuenta no tiene contraseña configurada), HTTP 419 (CSRF), HTTP 429.

### Contraseña y sesiones

Endpoints para modificación de contraseñas, revocación de sesiones concurrentes y restablecimiento de contraseña de un solo uso (`routes/account/password.php`, `routes/admin/password_resets.php` y `routes/auth/password.php`).

- `PUT /api/v1/account/password`: cambio o establecimiento de contraseña desde la cuenta autenticada.
  - Middleware: `web`, `account.session`, `auth:sanctum`, `throttle:session` y `throttle:sensitive` (6 peticiones por minuto por cuenta).
  - Cuerpo JSON:
    - `current_password`: cadena opcional/condicional. Obligatoria si la cuenta ya tiene contraseña configurada; si la cuenta fue creada con Google (`has_password: false`), no se exige.
    - `password`: cadena obligatoria (mínimo 12 caracteres, máximo 255 caracteres). La nueva contraseña no puede ser idéntica a la actual ni contener el byte nulo (`\0`) (HTTP 422).
    - `password_confirmation`: cadena obligatoria (debe coincidir con `password`).
  - Comportamiento:
    - Responde HTTP 401 Unauthorized si la sesión que realiza la petición ya había sido revocada previamente (la versión de sesión se comprueba bajo bloqueo).
    - Si la cuenta ya tiene contraseña y `current_password` no se envía o es incorrecta, responde HTTP 422 con error en el campo `current_password`.
    - Si la cuenta fue creada con Google (`has_password = false`), establece la contraseña sin pedir la actual.
    - La nueva contraseña no puede ser igual a la actual ni contener el byte nulo (HTTP 422).
    - Cambiar la contraseña anula cualquier token de restablecimiento pendiente de esa cuenta (eliminándolo de `password_reset_tokens`).
    - Incrementa `session_version` en base de datos y actualiza la versión de sesión en la sesión actual, manteniéndola viva mientras se revocan inmediatamente todas las demás sesiones abiertas del usuario.
    - Audita `identity.user.password_changed` (si ya tenía contraseña) o `identity.user.password_set` (si se fija por primera vez).
  - Respuesta: HTTP 204 No Content.
  - Errores: HTTP 401 (sin sesión válida, cuenta inactiva o sesión ya revocada), HTTP 419, HTTP 422 (error de validación, byte nulo o contraseña actual errónea), HTTP 429.

- `POST /api/v1/account/sessions/revoke-others`: revoca todas las demás sesiones activas del usuario en otros dispositivos.
  - Middleware: `web`, `account.session`, `auth:sanctum`, `throttle:session` y `throttle:sensitive` (6 peticiones por minuto por cuenta).
  - Cuerpo JSON: Vacío.
  - Comportamiento: Responde HTTP 401 Unauthorized si la sesión que realiza la petición ya había sido revocada previamente (la versión de sesión se comprueba bajo bloqueo). Incrementa `session_version` en base de datos y actualiza la versión en la sesión actual, cerrando de forma inmediata todas las demás sesiones activas. Audita `identity.user.sessions_revoked`.
  - Respuesta: HTTP 204 No Content.
  - Errores: HTTP 401 (sin sesión válida, cuenta inactiva o sesión ya revocada), HTTP 419, HTTP 429.

- `POST /api/v1/admin/users/{user}/password-reset`: emisión administrativa de un token de restablecimiento de contraseña de un solo uso.
  - Middleware: `web`, `account.session`, `auth:sanctum`, `can:platform.admin` y `throttle:session` (120 peticiones por minuto por cuenta).
  - Parámetros de ruta: `user` (UUID).
  - Cuerpo JSON: Vacío.
  - Comportamiento:
    - Solo permitido para cuentas en estado `active`. Si la cuenta está en otro estado o eliminada, responde HTTP 409 Conflict (`{ "message": "..." }`).
    - Emite un token de un solo uso de 64 caracteres. Almacena únicamente su hash SHA-256 en la tabla `password_reset_tokens` mediante el broker de contraseñas de Laravel.
    - Válido durante el tiempo configurado en `config('platform.auth.password_reset_ttl_minutes')` (por defecto 60 minutos).
    - Emitir un nuevo token invalida y sobrescribe de forma inmediata cualquier token anterior para ese usuario.
    - El token en claro **solo se devuelve una vez** en la respuesta de este endpoint.
    - Audita `identity.user.password_reset_issued` (actor = administrador).
  - Respuesta HTTP 201 Created:
    ```json
    {
      "token": "4a2f8b...",
      "expires_at": "2026-10-12T20:02:00Z"
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 404 (UUID mal formado o inexistente), HTTP 409 (cuenta no activa), HTTP 419, HTTP 429.

- `POST /api/v1/auth/password/reset`: consumo público del token de restablecimiento para asignar una nueva contraseña.
  - Middleware: `web` y `throttle:auth` (10 peticiones por minuto por IP). No requiere sesión previa.
  - Cuerpo JSON:
    - `email`: cadena obligatoria (correo electrónico registrado de la cuenta).
    - `token`: cadena obligatoria (token de 64 caracteres emitido por el administrador).
    - `password`: cadena obligatoria (mínimo 12 caracteres, máximo 255 caracteres; no puede contener el byte nulo `\0`).
    - `password_confirmation`: cadena obligatoria (debe coincidir con `password`).
  - Comportamiento:
    - Si el token es inválido, caducado o ya usado, o si el correo no existe o la cuenta no está en estado `active`, responde HTTP 422 Unprocessable Entity con el **mismo mensaje genérico de error en el campo `token`**, impidiendo cualquier enumeración de usuarios.
    - La nueva contraseña no puede contener el byte nulo (`\0`) (HTTP 422).
    - En caso de éxito: actualiza la contraseña de la cuenta, incrementa `session_version` en base de datos (revocando todas las sesiones existentes en todos los dispositivos), consume el token eliminándolo de `password_reset_tokens` y audita `identity.user.password_reset_completed` (actor = sistema, objetivo = el usuario). **No inicia sesión automáticamente.**
  - Respuesta: HTTP 204 No Content.
  - Errores: HTTP 419 (CSRF), HTTP 422 (error de validación estándar de Laravel o byte nulo), HTTP 429.

### Aplicaciones para el usuario autenticado (`/api/v1/applications`)

Endpoints que permiten al usuario autenticado consultar el catálogo de aplicaciones disponibles y gestionar su activación personal ("instalación"). Aplican los middleware `web`, `account.session`, `auth:sanctum` y `throttle:session` (120 peticiones por minuto por cuenta).

#### Reglas de disponibilidad, activación y acceso

- **Disponible para un usuario**: Una aplicación está disponible si su estado es `status = active` y (su disponibilidad es `availability = everyone` o el usuario cuenta con concesión administrativa explícita en `user_applications`), o bien si `status = development` y el usuario cuenta con concesión administrativa explícita. Si `status = disabled`, la aplicación no está disponible para ningún usuario.
- **Activada**: Una aplicación está activada si el usuario tiene una fila con `activated_at` no nulo en `user_applications`, o bien si la aplicación es obligatoria (`is_mandatory = true`) y está disponible para el usuario (activación implícita, sin necesidad de fila previa).
- **Con acceso**: Una aplicación cuenta con acceso efectivo para un usuario cuando está simultáneamente disponible y activada.
- **Conservación de datos**: Desactivar una aplicación o retirar una concesión nunca elimina datos de negocio ni borra filas en `user_applications`: se anula la fecha correspondiente (`activated_at = null` o `granted_at = null`) y la fila se conserva.
- **Aplicaciones obligatorias**: Una aplicación con `is_mandatory = true` no se puede desactivar (responde HTTP 409 Conflict).
- **Indiferenciabilidad y aislamiento**: Un usuario no puede ver, activar ni desactivar una aplicación que no tiene disponible: cualquier intento responde HTTP 404 Not Found, exactamente igual que si la aplicación no existiera en la plataforma.
- **Límites de administración**: Ser administrador no concede acceso a las aplicaciones; un administrador las consume bajo las mismas reglas que cualquier otro usuario.

#### Middleware de autorización de aplicaciones (`app.access:{key}`)

Middleware que protege el acceso a los servicios y endpoints de las aplicaciones del ecosistema (contrato que utilizarán los módulos Flowt y Zenith). Valida que el usuario autenticado cuenta con acceso efectivo a la aplicación identificada por su clave `{key}` (debe estar disponible y activada). Si el usuario está autenticado pero no tiene acceso a la aplicación, el middleware responde HTTP 403 Forbidden.

#### Endpoints de usuario

- `GET /api/v1/applications`: catálogo de aplicaciones disponibles para el usuario autenticado, ordenadas alfabéticamente por `name`. Listado sin paginación.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "key": "flowt",
          "name": "Flowt",
          "description": "Gestión financiera personal",
          "icon_url": "https://cdn.aether.local/icons/flowt.svg",
          "frontend_url": "https://flowt.aether.local",
          "version": "1.0.0",
          "is_mandatory": false,
          "activated": true,
          "activated_at": "2026-10-12T12:00:00Z",
          "public_config": {}
        }
      ]
    }
    ```
  - Errores: HTTP 401 (sin sesión válida o cuenta inactiva), HTTP 429.

- `POST /api/v1/applications/{key}/activation`: activa ("instala") la aplicación indicada para el usuario autenticado. Operación idempotente.
  - Parámetros de ruta: `key` (clave alfanumérica de la aplicación).
  - Comportamiento: Registra o actualiza la fila en `user_applications` asignando la fecha actual a `activated_at`. Si ya estaba activada, responde con éxito manteniendo el valor existente. Si la aplicación no está disponible para el usuario (restringida o en desarrollo sin concesión, o inexistente), responde HTTP 404 Not Found.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "application": {
        "key": "flowt",
        "name": "Flowt",
        "description": "Gestión financiera personal",
        "icon_url": "https://cdn.aether.local/icons/flowt.svg",
        "frontend_url": "https://flowt.aether.local",
        "version": "1.0.0",
        "is_mandatory": false,
        "activated": true,
        "activated_at": "2026-10-12T12:00:00Z",
        "public_config": {}
      }
    }
    ```
  - Errores: HTTP 401, HTTP 404 (aplicación no disponible o inexistente), HTTP 419, HTTP 429.

- `DELETE /api/v1/applications/{key}/activation`: desactiva ("desinstala") la aplicación indicada para el usuario autenticado. Operación idempotente.
  - Parámetros de ruta: `key` (clave alfanumérica de la aplicación).
  - Comportamiento: Establece `activated_at = null` en `user_applications` conservando la fila y todos los datos asociados. Si la aplicación es obligatoria (`is_mandatory = true`), no se puede desactivar y responde HTTP 409 Conflict (`{ "message": "..." }`). Si la aplicación no está disponible para el usuario, responde HTTP 404 Not Found.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "application": {
        "key": "flowt",
        "name": "Flowt",
        "description": "Gestión financiera personal",
        "icon_url": "https://cdn.aether.local/icons/flowt.svg",
        "frontend_url": "https://flowt.aether.local",
        "version": "1.0.0",
        "is_mandatory": false,
        "activated": false,
        "activated_at": null,
        "public_config": {}
      }
    }
    ```
### Notificaciones (`/api/v1/notifications`)

Endpoints que gestionan la bandeja de notificaciones internas del usuario autenticado (`routes/notifications.php`). Aplican los middleware `web`, `account.session`, `auth:sanctum` y `throttle:session` (120 peticiones por minuto por cuenta).

#### Reglas de acceso y aislamiento

- **Privacidad y aislamiento estricto**: Las notificaciones son estrictamente privadas: cada usuario accede exclusivamente a sus propias notificaciones. Ni siquiera un administrador tiene acceso para consultar, marcar o eliminar notificaciones ajenas.
- **Indiferenciabilidad (HTTP 404)**: Cualquier intento de consultar, marcar o eliminar una notificación perteneciente a otro usuario, expirada o inexistente responde siempre HTTP 404 Not Found de forma indistinguible, impidiendo inferir la existencia o pertenencia de notificaciones ajenas.
- **Enlace de acción interno (`action_url`)**: El campo `action_url` admite exclusivamente rutas relativas internas de la plataforma (por ejemplo, `/apps/flowt`), mitigando cualquier riesgo de redirecciones abiertas (*open redirect*).
- **Exclusión automática de caducadas**: Las consultas de bandeja excluyen automáticamente cualquier notificación cuya fecha `expires_at` sea menor o igual al instante actual UTC.

#### Endpoints de notificaciones

- `GET /api/v1/notifications`: listado paginado de notificaciones del usuario autenticado, ordenadas cronológicamente con las más recientes primero (`created_at` descendente), omitiendo las caducadas.
  - Parámetros de consulta:
    - `unread`: booleano opcional (`true` filtra solo las no leídas; `false` solo las leídas; si se omite, devuelve todas las no caducadas).
    - `per_page`: entero opcional entre 1 y 100 (por defecto 25).
    - `page`: entero opcional mayor o igual a 1 (por defecto 1).
  - Objeto `meta`: contiene la información de paginación estándar (`current_page`, `per_page`, `total`, `last_page`) y añade el campo `unread_count` con el número total de notificaciones no leídas activas del usuario.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "id": "019273c5-9f5a-7b3b-8f2e-4b69d0c6491a",
          "type": "application.access_granted",
          "title": "Acceso concedido a Flowt",
          "body": "Se te ha concedido acceso a la aplicación Flowt. Ya puedes activarla en tu catálogo.",
          "action_url": "/apps/flowt",
          "application": {
            "key": "flowt",
            "name": "Flowt"
          },
          "context": {
            "application_id": "019273c5-8400-721a-9a99-b1d624a682f1"
          },
          "read_at": null,
          "created_at": "2026-10-12T20:15:00Z",
          "expires_at": null
        }
      ],
      "meta": {
        "current_page": 1,
        "per_page": 25,
        "total": 1,
        "last_page": 1,
        "unread_count": 1
      }
    }
    ```
  - Errores: HTTP 401 (sin sesión válida o cuenta inactiva), HTTP 422 (filtros no válidos), HTTP 429.

- `GET /api/v1/notifications/unread-count`: contador de notificaciones no leídas y no caducadas del usuario autenticado.
  - Parámetros de consulta: Ninguno.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": {
        "unread_count": 1
      }
    }
    ```
  - Errores: HTTP 401, HTTP 429.

- `POST /api/v1/notifications/read-all`: marcado masivo de todas las notificaciones pendientes del usuario como leídas. Operación idempotente.
  - Cuerpo JSON: Vacío.
  - Comportamiento: Establece `read_at` con la fecha y hora actual en todas las notificaciones pendientes no caducadas del usuario autenticado.
  - Respuesta HTTP 204 No Content.
  - Errores: HTTP 401, HTTP 419 (CSRF), HTTP 429.

- `POST /api/v1/notifications/{notification}/read`: marcado individual de una notificación específica como leída. Operación idempotente.
  - Parámetros de ruta: `notification` (UUID).
  - Cuerpo JSON: Vacío.
  - Comportamiento: Actualiza `read_at` al instante actual si no estaba leída; si ya lo estaba, devuelve la notificación sin alterarla. Si la notificación pertenece a otro usuario, no existe o ha expirado, responde HTTP 404 Not Found.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": {
        "id": "019273c5-9f5a-7b3b-8f2e-4b69d0c6491a",
        "type": "application.access_granted",
        "title": "Acceso concedido a Flowt",
        "body": "Se te ha concedido acceso a la aplicación Flowt. Ya puedes activarla en tu catálogo.",
        "action_url": "/apps/flowt",
        "application": {
          "key": "flowt",
          "name": "Flowt"
        },
        "context": {
          "application_id": "019273c5-8400-721a-9a99-b1d624a682f1"
        },
        "read_at": "2026-10-12T20:20:00Z",
        "created_at": "2026-10-12T20:15:00Z",
        "expires_at": null
      }
    }
    ```
  - Errores: HTTP 401, HTTP 404 (inexistente, ajena o caducada), HTTP 419, HTTP 429.

- `DELETE /api/v1/notifications/{notification}`: eliminación de una notificación de la bandeja del usuario.
  - Parámetros de ruta: `notification` (UUID).
  - Comportamiento: Elimina físicamente la notificación de la base de datos. Si pertenece a otro usuario, no existe o ha expirado, responde HTTP 404 Not Found.
  - Respuesta HTTP 204 No Content.
  - Errores: HTTP 401, HTTP 404, HTTP 419, HTTP 429.

### Endpoints de administración (`/api/v1/admin`)

Rutas administrativas agrupadas bajo el prefijo `/api/v1/admin`. Aplican los middleware `web`, `account.session`, `auth:sanctum`, `can:platform.admin` y `throttle:session` (120 peticiones por minuto por cuenta). Requieren autenticación válida con cuenta activa y rol `admin`; las solicitudes de usuarios sin dicho permiso responden HTTP 403 Forbidden.

#### Estructura común de listados paginados (`data` + `meta`)

Todos los listados administrativos (`/api/v1/admin/users`, `/api/v1/admin/invitations`, `/api/v1/admin/audit`, `/api/v1/admin/events/outbox`) devuelven un objeto JSON estructurado con:
- `data`: lista de recursos correspondientes a la página solicitada.
- `meta`: objeto de paginación (`current_page`, `per_page`, `total`, `last_page`).

Parámetros comunes de consulta en query string:
- `per_page`: número de elementos por página (entero entre 1 y 100, valor por defecto: 25).
- `page`: número de página solicitada (entero mayor o igual a 1, valor por defecto: 1).

#### Usuarios (`routes/admin/users.php`)

- `GET /api/v1/admin/users`: lista paginada de usuarios en orden descendente de creación e identificador.
  - Parámetros de consulta: `status` (`active`, `disabled`, `deleted`; sin filtro incluye activas y deshabilitadas), `role` (`admin`, `user`), `search` (subcadena literal en nombre o correo, máximo 255 caracteres; `%` y `_` no actúan como comodines), `per_page`, `page`.
  - Respuesta HTTP 200 OK: `{ "data": [ { "id": "uuid", "name": "...", "email": "...", "status": "active|disabled|deleted", "role": "admin|user", "last_login_at": "ISO 8601|null", "created_at": "ISO 8601", "deleted_at": "ISO 8601|null" } ], "meta": { "current_page": 1, "per_page": 25, "total": 1, "last_page": 1 } }`.
  - Errores: HTTP 401 (sin sesión válida o cuenta inactiva), HTTP 403 (falta permiso platform.admin), HTTP 422 (filtros no válidos), HTTP 429 (límite de peticiones).

- `GET /api/v1/admin/users/{user}`: consulta individual de un usuario por su UUID, incluyendo cuentas eliminadas.
  - Parámetros de ruta: `user` (UUID).
  - Respuesta HTTP 200 OK: `{ "user": { "id": "uuid", "name": "...", "email": "...", "status": "...", "role": "...", "last_login_at": "...", "created_at": "...", "deleted_at": "..." } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 404 (UUID no válido o usuario inexistente), HTTP 429.

- `PATCH /api/v1/admin/users/{user}/status`: cambio de estado de una cuenta. Habilita o deshabilita la cuenta de forma idempotente.
  - Parámetros de ruta: `user` (UUID).
  - Cuerpo JSON: `{ "status": "active"|"disabled" }` (obligatorio).
  - Comportamiento: Deshabilitar incrementa `session_version` e invalida las sesiones activas inmediatamente. No permite modificar cuentas eliminadas (HTTP 409). Si se intenta deshabilitar al último administrador activo, responde HTTP 409.
  - Respuesta HTTP 200 OK: `{ "user": { ... } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 409 (cuenta eliminada o último administrador), HTTP 419 (CSRF), HTTP 422, HTTP 429.

- `PATCH /api/v1/admin/users/{user}/role`: asignación del rol de la cuenta (`admin` o `user`).
  - Parámetros de ruta: `user` (UUID).
  - Cuerpo JSON: `{ "role": "admin"|"user" }` (obligatorio).
  - Comportamiento: Cambiar el rol incrementa `session_version` e invalida las sesiones activas del usuario afectado. Repetir el rol actual es inocuo. No permite modificar cuentas eliminadas (HTTP 409). Si se intenta degradar a `user` al último administrador activo, responde HTTP 409.
  - Respuesta HTTP 200 OK: `{ "user": { ... } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 409 (cuenta eliminada o último administrador), HTTP 419, HTTP 422, HTTP 429.

- `DELETE /api/v1/admin/users/{user}`: borrado lógico (`soft delete`) de la cuenta.
  - Parámetros de ruta: `user` (UUID).
  - Comportamiento: Marca `status = "deleted"`, asigna `deleted_at`, incrementa `session_version` e invalida sesiones activas. Si la cuenta ya estaba eliminada, la operación es idempotente (HTTP 204). Si se intenta eliminar al último administrador activo, responde HTTP 409.
  - Respuesta HTTP 204 No Content.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 409 (último administrador), HTTP 419, HTTP 429.

- `POST /api/v1/admin/users/{user}/restore`: restauración de una cuenta previamente eliminada.
  - Parámetros de ruta: `user` (UUID).
  - Comportamiento: Restaura la cuenta en estado `disabled` (debe habilitarse explícitamente después para poder operar). Incrementa `session_version`. Si la cuenta no estaba eliminada, es idempotente y devuelve el usuario sin cambios. Si el correo electrónico ya está en uso por otra cuenta activa o deshabilitada, responde HTTP 409.
  - Respuesta HTTP 200 OK: `{ "user": { ... } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 409 (correo en uso), HTTP 419, HTTP 429.

#### Invitaciones (`routes/admin/invitations.php`)

- `GET /api/v1/admin/invitations`: listado paginado de invitaciones en orden descendente de creación e identificador.
  - Parámetros de consulta: `state` (`pending`, `accepted`, `revoked`, `expired`; estado derivado con precedencia `accepted > revoked > expired > pending`), `search` (subcadena literal del correo, máximo 255 caracteres), `per_page`, `page`.
  - Respuesta HTTP 200 OK: `{ "data": [ { "id": "uuid", "email": "...", "state": "pending|accepted|revoked|expired", "invited_by_user_id": "uuid|null", "accepted_by_user_id": "uuid|null", "expires_at": "ISO 8601", "accepted_at": "ISO 8601|null", "revoked_at": "ISO 8601|null", "created_at": "ISO 8601" } ], "meta": { ... } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 422, HTTP 429.

- `POST /api/v1/admin/invitations`: creación de una nueva invitación.
  - Cuerpo JSON: `{ "email": "correo@ejemplo.com", "expires_in_days": 7 }` (`email` obligatorio, formato email válido, máx. 255; `expires_in_days` opcional entre 1 y 30, valor por defecto: 7).
  - Comportamiento: Genera la invitación y devuelve el token en claro de 64 caracteres **una sola vez** en la respuesta. En base de datos se almacena únicamente el hash SHA-256. Revoca de forma automática cualquier invitación pendiente previa para el mismo correo (`reason: superseded`). Si ya existe una cuenta con ese correo o se produce un conflicto concurrente, responde HTTP 409.
  - Respuesta HTTP 201 Created: `{ "invitation": { ... }, "token": "..." }`.
  - Errores: HTTP 401, HTTP 403, HTTP 409 (cuenta ya existente o conflicto concurrente), HTTP 419, HTTP 422, HTTP 429.

- `DELETE /api/v1/admin/invitations/{invitation}`: revocación de una invitación no aceptada.
  - Parámetros de ruta: `invitation` (UUID).
  - Comportamiento: Marca la invitación como revocada (`revoked_at`). Es idempotente para invitaciones ya revocadas o caducadas (HTTP 204). Si la invitación ya fue aceptada (`accepted_at` no nulo), no puede revocarse y devuelve HTTP 409.
  - Respuesta HTTP 204 No Content.
  - Errores: HTTP 401, HTTP 403, HTTP 404 (UUID inexistente o no válido), HTTP 409 (invitación ya aceptada), HTTP 419, HTTP 429.

#### Auditoría (`routes/admin/audit.php`)

- `GET /api/v1/admin/audit`: consulta paginada del registro inmutable de auditoría en orden descendente de fecha e identificador.
  - Parámetros de consulta: `action` (acción exacta o prefijo terminado en punto `.`, e.g. `identity.user.`), `actor_user_id` (UUID), `actor_type` (`user`, `system`), `target_type` (cadena), `target_id` (UUID), `result` (`success`, `failure`), `from` (fecha y hora ISO 8601 con zona horaria inclusiva), `to` (fecha y hora ISO 8601 con zona horaria inclusiva, posterior o igual a `from`), `per_page`, `page`.
  - Comportamiento: Consulta de solo lectura. **Consultar el registro de auditoría no genera entradas de auditoría.**
  - Respuesta HTTP 200 OK: `{ "data": [ { "id": "uuid", "action": "...", "result": "success|failure", "actor_type": "user|system", "actor_user_id": "uuid|null", "actor": { "id": "...", "name": "...", "email": "..." }|null, "target_type": "...", "target_id": "uuid", "metadata": { ... }, "ip_address": "ip|null", "created_at": "ISO 8601" } ], "meta": { ... } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 422 (formatos de fecha o parámetros no válidos), HTTP 429.

- `GET /api/v1/admin/audit/{entry}`: consulta de una entrada específica de auditoría por su UUID.
  - Parámetros de ruta: `entry` (UUID).
  - Respuesta HTTP 200 OK: `{ "entry": { ... } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 404 (UUID inexistente o no válido), HTTP 429.

#### Catálogo y acceso de aplicaciones (`routes/admin/applications.php`)

Endpoints administrativos para gestionar el catálogo central de aplicaciones y las concesiones de acceso individual a usuarios. Protegidos por el permiso `platform.admin`.

- `GET /api/v1/admin/applications`: listado paginado de aplicaciones registradas en orden alfabético por `name`.
  - Parámetros de consulta: `status` (`active`, `development`, `disabled`), `availability` (`everyone`, `restricted`), `search` (subcadena literal en `key` o `name`, máx. 255 caracteres), `per_page`, `page`.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "id": "uuid",
          "key": "flowt",
          "name": "Flowt",
          "description": "Gestión financiera personal",
          "icon_url": "https://cdn.aether.local/icons/flowt.svg",
          "frontend_url": "https://flowt.aether.local",
          "version": "1.0.0",
          "status": "active",
          "availability": "restricted",
          "is_mandatory": false,
          "public_config": {},
          "users_granted_count": 5,
          "users_activated_count": 3,
          "created_at": "ISO 8601",
          "updated_at": "ISO 8601"
        }
      ],
      "meta": { "current_page": 1, "per_page": 25, "total": 1, "last_page": 1 }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 422, HTTP 429.

- `POST /api/v1/admin/applications`: creación de una nueva aplicación en el catálogo.
  - Cuerpo JSON:
    - `key`: cadena obligatoria con formato `^[a-z][a-z0-9-]{1,31}$`.
    - `name`: cadena obligatoria (máx. 100 caracteres).
    - `description`: texto nullable opcional (máx. 1000 caracteres).
    - `icon_url`: URL nullable opcional.
    - `frontend_url`: URL nullable opcional.
    - `version`: cadena nullable opcional (máx. 32 caracteres).
    - `status`: cadena opcional (`active`, `development`, `disabled`; por defecto `development`).
    - `availability`: cadena opcional (`everyone`, `restricted`; por defecto `restricted`).
    - `is_mandatory`: booleano opcional (por defecto `false`).
    - `public_config`: objeto JSON opcional (por defecto `{}`).
  - Comportamiento: Valida la unicidad de `key`. Si la clave ya está registrada en otra aplicación, responde HTTP 422 con error en el campo `key`.
  - Respuesta HTTP 201 Created: `{ "application": { ... AdminApplication ... } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 419, HTTP 422 (validación o clave duplicada), HTTP 429.

- `GET /api/v1/admin/applications/{application}`: consulta individual de una aplicación por su UUID.
  - Parámetros de ruta: `application` (UUID).
  - Respuesta HTTP 200 OK: `{ "application": { ... AdminApplication ... } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 404 (UUID mal formado o inexistente), HTTP 429.

- `PATCH /api/v1/admin/applications/{application}`: actualización parcial de una aplicación.
  - Parámetros de ruta: `application` (UUID).
  - Cuerpo JSON: campos a modificar (`name`, `description`, `icon_url`, `frontend_url`, `version`, `status`, `availability`, `is_mandatory`, `public_config`).
  - Comportamiento: La clave `key` es estrictamente inmutable; enviar el campo `key` en el cuerpo responde HTTP 422 Unprocessable Entity. No existe borrado de aplicaciones: para retirarlas del catálogo general se actualiza `status` a `disabled`.
  - Respuesta HTTP 200 OK: `{ "application": { ... AdminApplication ... } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 419, HTTP 422 (intento de modificar key o validación fallida), HTTP 429.

- `GET /api/v1/admin/applications/{application}/users`: listado paginado de usuarios que cuentan con registro en `user_applications` para la aplicación.
  - Parámetros de ruta: `application` (UUID).
  - Parámetros de consulta: `per_page`, `page`.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "user": {
            "id": "uuid",
            "name": "...",
            "email": "...",
            "status": "active|disabled|deleted"
          },
          "granted_at": "ISO 8601|null",
          "granted_by_user_id": "uuid|null",
          "activated_at": "ISO 8601|null"
        }
      ],
      "meta": { "current_page": 1, "per_page": 25, "total": 1, "last_page": 1 }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 422, HTTP 429.

- `PUT /api/v1/admin/applications/{application}/users/{user}`: concede acceso explícito a una aplicación para un usuario específico. Operación idempotente.
  - Parámetros de ruta: `application` (UUID), `user` (UUID).
  - Comportamiento: Asigna `granted_at` al timestamp actual y `granted_by_user_id` al ID del administrador autenticado. No permite conceder acceso a cuentas en estado `deleted` (responde HTTP 409 Conflict: `{ "message": "..." }`).
  - Respuesta HTTP 200 OK: `{ "access": { ... ApplicationUserAccess ... } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 409 (usuario eliminado), HTTP 419, HTTP 429.

- `DELETE /api/v1/admin/applications/{application}/users/{user}`: retira la concesión explícita de acceso para el usuario. Operación idempotente.
  - Parámetros de ruta: `application` (UUID), `user` (UUID).
  - Comportamiento: Establece `granted_at = null` y `granted_by_user_id = null`. La fila relacional y el estado de `activated_at` se conservan, preservando la integridad de los datos de dominio del usuario.
  - Respuesta HTTP 204 No Content.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 419, HTTP 429.

- `GET /api/v1/admin/users/{user}/applications`: consulta todas las aplicaciones registradas en el catálogo junto con el estado de acceso de ese usuario.
  - Parámetros de ruta: `user` (UUID).
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "application": {
            "id": "uuid",
            "key": "flowt",
            "name": "Flowt",
            "status": "active",
            "availability": "restricted",
            "is_mandatory": false
          },
          "available": true,
          "activated": false,
          "granted_at": "ISO 8601|null",
          "activated_at": "ISO 8601|null"
        }
      ]
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 429.

#### Administración · Eventos (`routes/admin/events_outbox.php` y `routes/admin/events_failed.php`)

Endpoints administrativos bajo `/api/v1/admin` para monitorizar la bandeja de salida (Transactional Outbox), supervisar la disponibilidad y topología de RabbitMQ e inspeccionar y gestionar las colas de mensajes fallidos (dead-letter queues). Aplican los middleware `web`, `account.session`, `auth:sanctum`, `can:platform.admin` y `throttle:session` (120 peticiones por minuto por cuenta).

- `GET /api/v1/admin/events/outbox`: listado paginado de eventos registrados en la tabla `outbox_messages`, ordenados cronológicamente por fecha de ocurrencia (`occurred_at`) descendente.
  - Parámetros de consulta:
    - `status`: cadena opcional (`pending`, `retrying`, `published`).
    - `event_name`: cadena opcional con el nombre exacto del evento (ej. `platform.system.test`).
    - `per_page`: entero opcional entre 1 y 100 (por defecto 25).
    - `page`: entero opcional mayor o igual a 1 (por defecto 1).
  - Comportamiento: Devuelve el estado de entrega y metadatos de los eventos en la bandeja de salida. Para preservar la privacidad y la confidencialidad, **nunca incluye el payload en el listado**.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "id": "019273c5-1000-7bb0-8001-000000000001",
          "event_name": "platform.system.test",
          "event_version": 1,
          "producer": "platform",
          "aggregate_type": "user",
          "aggregate_id": "019273c5-0001-7aa0-8000-000000000001",
          "user_id": "019273c5-0001-7aa0-8000-000000000001",
          "correlation_id": "019273c5-1000-7bb0-8002-000000000002",
          "status": "published",
          "attempts": 1,
          "last_error": null,
          "occurred_at": "2026-10-12T20:30:00Z",
          "available_at": "2026-10-12T20:30:00Z",
          "published_at": "2026-10-12T20:30:01Z"
        }
      ],
      "meta": {
        "current_page": 1,
        "per_page": 25,
        "total": 1,
        "last_page": 1
      }
    }
    ```
  - Errores: HTTP 401 (sin sesión válida o cuenta inactiva), HTTP 403 (falta permiso platform.admin), HTTP 422 (filtros no válidos), HTTP 429.

- `POST /api/v1/admin/events/test`: emisión administrativa de un evento de diagnóstico (`platform.system.test`).
  - Cuerpo JSON:
    - `fail_for_seconds`: entero opcional entre 0 y 600 (por defecto 0). Si es mayor que 0, indica los segundos durante los cuales el consumidor de diagnóstico debe simular un fallo en el procesamiento del evento (`fail_until = now() + fail_for_seconds`).
  - Comportamiento: Registra el evento en la tabla `outbox_messages` de forma atómica y audita la acción `events.test.emitted` (actor = administrador).
  - Respuesta HTTP 202 Accepted:
    ```json
    {
      "data": {
        "event_id": "019273c5-1000-7bb0-8001-000000000001"
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 419 (CSRF), HTTP 422, HTTP 429.

- `GET /api/v1/admin/events/summary`: resumen del estado del broker RabbitMQ, la bandeja de salida y las colas de los consumidores.
  - Parámetros de consulta: Ninguno.
  - Comportamiento: Sondea la accesibilidad de RabbitMQ, contabiliza los registros de `outbox_messages` según su estado (`pending`, `retrying`, `published`) y obtiene los mensajes encolados (`queued`) y fallidos (`failed`) para cada consumidor registrado en `config/platform.php`. Si el broker RabbitMQ está caído o inaccesible, devuelve HTTP 200 con `broker.reachable = false` y los campos `queued` y `failed` a `null`, permitiendo a la consola administrativa informar del estado sin error 500.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": {
        "broker": {
          "reachable": true
        },
        "outbox": {
          "pending": 0,
          "retrying": 0,
          "published": 14
        },
        "consumers": [
          {
            "name": "platform.notifications",
            "events": [
              "platform.user.registered",
              "platform.application.access_granted"
            ],
            "queued": 0,
            "failed": 0
          },
          {
            "name": "platform.diagnostics",
            "events": [
              "platform.system.test"
            ],
            "queued": 0,
            "failed": 0
          }
        ]
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 429.

- `GET /api/v1/admin/events/failed`: consulta de mensajes en la cola de fallos (dead-letter queue) de un consumidor específico en RabbitMQ.
  - Parámetros de consulta:
    - `consumer`: cadena obligatoria (identificador del consumidor registrado, por ejemplo `platform.diagnostics`).
  - Comportamiento: Inspecciona directamente la cola de fallos duradera `{prefix}.{consumer}.dead` de RabbitMQ sin vaciarla (hasta un máximo de 100 mensajes, sin paginación). No consulta ninguna tabla SQL y **no incluye el payload en la respuesta**. Si el consumidor no existe en la configuración, responde HTTP 422. Si el broker RabbitMQ no está disponible, responde HTTP 503 Service Unavailable.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "message_id": "019273c5-1000-7bb0-8001-000000000002",
          "consumer": "platform.diagnostics",
          "event_name": "platform.system.test",
          "event_version": 1,
          "producer": "platform",
          "user_id": "019273c5-0001-7aa0-8000-000000000001",
          "correlation_id": "019273c5-1000-7bb0-8002-000000000002",
          "occurred_at": "2026-10-12T20:31:00Z",
          "failed_at": "2026-10-12T20:33:05Z",
          "attempts": 4,
          "error": "Fallo simulado hasta 2026-10-12T20:32:00Z.",
          "reprocessed": 0
        }
      ],
      "meta": {
        "total": 1,
        "truncated": false
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 422 (consumidor no especificado o desconocido), HTTP 429, HTTP 503 (`{ "message": "El broker de mensajes no está disponible." }`).

- `POST /api/v1/admin/events/failed/{consumer}/{messageId}/reprocess`: reenvía un mensaje fallido desde la cola de fallos a la cola principal de trabajo.
  - Parámetros de ruta:
    - `consumer`: identificador del consumidor registrado.
    - `messageId`: UUID del mensaje a reprocesar.
  - Comportamiento: Devuelve el mensaje desde `{prefix}.{consumer}.dead` a la cola de trabajo `{prefix}.{consumer}` reiniciando el contador de entregas a 1 e incrementando la cabecera `x-aether-reprocessed`. Registra una entrada en auditoría con la acción `events.message.reprocessed`. Si el mensaje o consumidor no existen en la cola de fallos, responde HTTP 404 Not Found. Si el broker RabbitMQ no está disponible, responde HTTP 503.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": {
        "message_id": "019273c5-1000-7bb0-8001-000000000002",
        "consumer": "platform.diagnostics"
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 404 (mensaje o consumidor inexistente en la cola de fallos), HTTP 419, HTTP 429, HTTP 503 (`{ "message": "El broker de mensajes no está disponible." }`).

- `DELETE /api/v1/admin/events/failed/{consumer}/{messageId}`: descarta definitivamente un mensaje de la cola de fallos.
  - Parámetros de ruta:
    - `consumer`: identificador del consumidor registrado.
    - `messageId`: UUID del mensaje a descartar.
  - Comportamiento: Elimina el mensaje de la cola `{prefix}.{consumer}.dead` sin reprocesarlo ni aplicar sus efectos secundarios. Registra una entrada en auditoría con la acción `events.message.discarded`. Si el mensaje o consumidor no existen en la cola de fallos, responde HTTP 404 Not Found. Si el broker RabbitMQ no está disponible, responde HTTP 503.
  - Respuesta HTTP 204 No Content.
  - Errores: HTTP 401, HTTP 403, HTTP 404 (mensaje o consumidor inexistente), HTTP 419, HTTP 429, HTTP 503 (`{ "message": "El broker de mensajes no está disponible." }`).

## Contrato objetivo

REST JSON versionado bajo `/api/v1`. El cliente envía `Accept: application/json`. Validación en servidor, autorización antes de exponer datos y paginación de listados grandes. Campos de propietario y privilegios nunca se confían a la entrada del cliente.

Códigos de respuesta estándar:
- `200` / `201` / `204`: éxito.
- `401`: sin sesión válida o credenciales no autenticadas.
- `403`: autenticado pero sin permiso suficiente.
- `404`: recurso inexistente o no visible por política de aislamiento.
- `409`: conflicto de negocio o concurrencia.
- `422`: fallo de validación de datos de entrada.
- `429`: exceso de tasa de peticiones (rate limiting).
- `503`: indisponibilidad de dependencias o mantenimiento.

Nunca devolver excepciones de base de datos, trazas completas ni tokens en respuestas públicas ante error.

## Contrato de sesión de primera parte

- Sanctum v4 activo con middleware `statefulApi` para rutas API.
- `SANCTUM_STATEFUL_DOMAINS` define los hosts permitidos para SPA de primera parte.
- `CORS_ALLOWED_ORIGINS` define orígenes explícitos; credenciales activas (`Access-Control-Allow-Credentials: true`) y prohibición de comodines (`*`).
- La cookie de sesión es `HttpOnly` (y `Secure` en producción). La cookie CSRF leída por el cliente no es una credencial de sesión.

## OpenAPI y Swagger

Los atributos PHP 8 (`OpenApi\Attributes`) en controladores y clases dedicadas de esquemas (`src/Platform/*/Http/OpenApi/`) constituyen la **fuente única de verdad** del contrato OpenAPI (decisión D-06 resuelta). Se elimina la especificación YAML manual para evitar desincronizaciones entre copias.

La especificación JSON (`storage/api-docs/api-docs.json`) consumida por Swagger UI (`http://localhost:8000/api/documentation`) se genera de forma reproducible con Artisan:

```sh
docker compose exec app php artisan l5-swagger:generate
```

En entorno de desarrollo local, la variable `L5_SWAGGER_GENERATE_ALWAYS=true` en `.env` regenera automáticamente la documentación en cada petición a la interfaz de Swagger UI.

### Comportamiento CSRF y cookies desde Swagger UI

Swagger UI se sirve desde el mismo origen que la API (`http://localhost:8000`). En Laravel 13, el middleware `PreventRequestForgery` acepta peticiones cuando el navegador envía la cabecera `Sec-Fetch-Site: same-origin`, por lo que desde Swagger UI en un navegador actual las peticiones mutantes (como `POST /api/v1/auth/register`, `POST /api/v1/auth/login` o `POST /api/v1/auth/logout`) se ejecutan directamente sin necesidad de introducir manualmente la cabecera `X-XSRF-TOKEN`.

Cualquier cliente fuera del mismo origen (por ejemplo, llamadas con `curl` o una aplicación SPA servida desde `http://localhost:3000` u otro host) debe:
1. Solicitar previamente `GET /sanctum/csrf-cookie` para inicializar la cookie `XSRF-TOKEN`.
2. Leer y reenviar el valor de la cookie en la cabecera HTTP `X-XSRF-TOKEN` en cada solicitud mutante (POST, PUT, PATCH, DELETE).

## Recorrido manual de autenticación desde Swagger UI

Para verificar el ciclo de vida completo de autenticación y el bloqueo de cuentas desde Swagger UI (`http://localhost:8000/api/documentation`), seguir los siguientes pasos en orden:

1. **Generar una invitación**: Crear un token de invitación desde la terminal:
   ```sh
   docker compose exec app php artisan aether:invite correo@ejemplo.com
   ```
   Copiar el token de 64 caracteres mostrado en la salida.

2. **Registrar la cuenta**: En Swagger UI, abrir `POST /api/v1/auth/register`, pulsar **Try it out** y enviar el JSON con `name`, `email` (`correo@ejemplo.com`), `password` (mínimo 12 caracteres) y el `invitation_token` obtenido en el paso anterior.
   - **Resultado esperado**: HTTP 201 Created con el objeto `user` (`status: "active"`, `role: "user"`). La sesión queda iniciada en el navegador vía cookie.

3. **Consultar identidad**: En Swagger UI, ejecutar `GET /api/v1/auth/me`.
   - **Resultado esperado**: HTTP 200 OK con los datos del usuario autenticado (`id`, `name`, `email`, `status`, `role`).

4. **Cerrar sesión**: En Swagger UI, ejecutar `POST /api/v1/auth/logout`.
   - **Resultado esperado**: HTTP 204 No Content. La sesión se invalida en el servidor y el navegador pierde la autenticación. Al reintentar `GET /api/v1/auth/me` debe responder HTTP 401 Unauthenticated.

5. **Iniciar sesión**: En Swagger UI, ejecutar `POST /api/v1/auth/login` con el correo y la contraseña registrados en el paso 2.
   - **Resultado esperado**: HTTP 200 OK con el objeto `user`. La sesión se restaura.

6. **Comprobar bloqueo de cuenta inactiva**: Deshabilitar la cuenta del usuario desde la terminal:
   ```sh
   docker compose exec app php artisan aether:user:disable correo@ejemplo.com
   ```
   A continuación, sin cerrar sesión en el navegador, ejecutar inmediatamente `GET /api/v1/auth/me` en Swagger UI.
   - **Resultado esperado**: HTTP 401 Unauthorized (`"message": "Unauthenticated."` o descripción de cuenta no activa), verificando que una cuenta deshabilitada o eliminada no puede operar ni con una sesión previamente abierta.

7. **Reactivar la cuenta**: Para devolver la cuenta a estado operativo:
   ```sh
   docker compose exec app php artisan aether:user:enable correo@ejemplo.com
   ```
   Tras reactivar, el usuario puede volver a autenticarse mediante `POST /api/v1/auth/login`.

## Recorrido manual de administración desde Swagger UI

Para verificar el ciclo completo de administración, autorización, protección del último administrador y auditoría desde Swagger UI (`http://localhost:8000/api/documentation`), ejecutar los siguientes pasos en orden:

1. **Invitar al primer administrador desde la consola**:
   Generar la invitación inicial sin credenciales preconfiguradas:
   ```sh
   docker compose exec app php artisan aether:invite admin@ejemplo.com
   ```
   Copiar el token en claro de 64 caracteres devuelto en la consola.

2. **Registrarse en Swagger UI**:
   En Swagger UI, ejecutar `POST /api/v1/auth/register` con `name`, `email` (`admin@ejemplo.com`), `password` (mínimo 12 caracteres) y el `invitation_token` obtenido en el paso 1.
   - **Resultado esperado**: HTTP 201 Created con `status: "active"` y `role: "user"`. La sesión web queda establecida en el navegador.

3. **Conceder el rol de administrador desde la consola**:
   Asignar privilegios administrativos a la cuenta creada:
   ```sh
   docker compose exec app php artisan aether:admin:grant admin@ejemplo.com
   ```
   - **Resultado esperado**: Mensaje informativo de éxito en consola. El comando actualiza el rol a `admin` e incrementa `session_version`, invalidando la sesión web actual.

4. **Volver a iniciar sesión**:
   Cualquier llamada a `/api/v1/admin/*` con la sesión anterior responde HTTP 401 Unauthorized por desincronización de `session_version`. En Swagger UI, autenticarse de nuevo mediante `POST /api/v1/auth/login` con `admin@ejemplo.com` y la contraseña elegida.
   - **Resultado esperado**: HTTP 200 OK con `role: "admin"`. La nueva sesión queda habilitada para acceder a los endpoints administrativos.

5. **Listar usuarios**:
   En Swagger UI, ejecutar `GET /api/v1/admin/users`.
   - **Resultado esperado**: HTTP 200 OK con estructura paginada `{ "data": [ ... ], "meta": { "current_page": 1, "per_page": 25, "total": 1, "last_page": 1 } }`, mostrando el usuario administrador con `status: "active"` y `role: "admin"`.

6. **Crear una invitación y verificar token único**:
   En Swagger UI, ejecutar `POST /api/v1/admin/invitations` con el cuerpo:
   ```json
   {
     "email": "operador@ejemplo.com",
     "expires_in_days": 7
   }
   ```
   - **Resultado esperado**: HTTP 201 Created devolviendo el objeto `invitation` y la propiedad `token` en claro de 64 caracteres. Al consultar el listado `GET /api/v1/admin/invitations`, comprobar que la invitación figura en estado `pending` y que el token en claro **no** vuelve a exponerse.

7. **Deshabilitar y habilitar a otro usuario**:
   Registrar la cuenta `operador@ejemplo.com` en `POST /api/v1/auth/register` utilizando el token de invitación obtenido en el paso 6. Obtener el UUID del nuevo usuario desde la respuesta o desde `GET /api/v1/admin/users`.
   - Enviar `PATCH /api/v1/admin/users/{user}/status` con `{"status": "disabled"}`:
     - **Resultado esperado**: HTTP 200 OK con `status: "disabled"`. El cambio invalida inmediatamente cualquier sesión abierta de dicha cuenta.
   - Enviar `PATCH /api/v1/admin/users/{user}/status` con `{"status": "active"}`:
     - **Resultado esperado**: HTTP 200 OK con `status: "active"`. La cuenta vuelve a permitir inicios de sesión.

8. **Intentar deshabilitarse siendo el único administrador**:
   Copiar el UUID del propio administrador autenticado (`admin@ejemplo.com`) y enviar en `PATCH /api/v1/admin/users/{user}/status`:
   ```json
   {
     "status": "disabled"
   }
   ```
   - **Resultado esperado**: HTTP 409 Conflict (`"message": "No se puede deshabilitar al único administrador activo."`). La protección del último administrador impide dejar el sistema sin administración. La misma restricción aplica al intentar cambiar el rol a `user` o al intentar eliminar la cuenta (`DELETE /api/v1/admin/users/{user}`).

9. **Consultar el registro de auditoría**:
   En Swagger UI, ejecutar `GET /api/v1/admin/audit`.
   - **Resultado esperado**: HTTP 200 OK con la lista paginada de eventos auditados en los pasos anteriores (`identity.invitation.created`, `identity.user.role_changed`, `identity.user.disabled`, `identity.user.enabled`), con su actor (`actor_type: "user"` o `"system"`), objetivo, metadatos y marca temporal. Comprobar que realizar la consulta `GET /api/v1/admin/audit` es una operación de solo lectura y no genera entradas adicionales en el registro.

## Recorrido manual desde la consola de pruebas

La consola de pruebas (`http://localhost:8000/console`) permite validar visualmente en local todos los flujos de autenticación, administración, catálogo de aplicaciones y auditoría sin requerir herramientas externas ni llamadas manuales por consola.

Para verificar el ciclo completo de gestión de aplicaciones y control de acceso:

1. **Entrar como administrador**:
   - Acceder a `http://localhost:8000/console`.
   - En la vista **Acceso**, iniciar sesión con una cuenta con rol `admin` (previamente creada mediante `aether:invite` y `aether:admin:grant`).
   - **Resultado esperado**: La cabecera muestra el distintivo de usuario con rol `admin` y se desbloquea en la barra lateral el grupo de navegación **Administración**.

2. **Crear la aplicación `flowt`**:
   - Navegar a la vista **Admin · Aplicaciones**.
   - En el formulario "Nueva aplicación en catálogo", rellenar:
     - Clave estable (`key`): `flowt`.
     - Nombre público: `Flowt`.
     - Estado inicial: `active`.
     - Disponibilidad: `restricted`.
     - Pulsar "Guardar aplicación".
   - **Resultado esperado**: Notificación de éxito. La aplicación `flowt` aparece en la tabla del catálogo con estado `active` y disponibilidad `restricted`. El panel inferior de depuración muestra la respuesta HTTP 201 Created de `POST /api/v1/admin/applications`.

3. **Comprobar con otro usuario que no la ve**:
   - Cerrar sesión desde la cabecera.
   - Iniciar sesión con un usuario estándar diferente (rol `user` sin concesión previa).
   - Navegar a la vista **Mis aplicaciones**.
   - **Resultado esperado**: La aplicación `flowt` no aparece en el listado ("No hay aplicaciones disponibles en este momento"). Al consultar `GET /api/v1/applications`, la aplicación no es devuelta porque es `restricted` y el usuario carece de concesión explícita. Si el usuario intentara forzar la llamada `POST /api/v1/applications/flowt/activation`, el backend respondería HTTP 404 Not Found indistinguible.

4. **Concederle acceso desde administración**:
   - Cerrar sesión y volver a iniciar sesión como administrador.
   - Navegar a **Admin · Aplicaciones**.
   - En la fila de la aplicación `flowt`, pulsar el botón de gestión de usuarios/acceso.
   - En el modal que se abre, buscar al usuario estándar por correo o nombre, seleccionarlo y pulsar "Conceder acceso" (`PUT /api/v1/admin/applications/{application}/users/{user}`).
   - **Resultado esperado**: Notificación de éxito. El usuario aparece en la tabla del modal con su fecha de concesión registrada (`granted_at`). El contador de concesiones de `flowt` se incrementa.

5. **El usuario ve la aplicación y la activa**:
   - Cerrar sesión como administrador e iniciar sesión con el usuario estándar.
   - Navegar a **Mis aplicaciones**.
   - **Resultado esperado**: La tarjeta de la aplicación `flowt` aparece en el catálogo disponible con su información pública y el botón para activarla.
   - Pulsar el botón "Activar" (`POST /api/v1/applications/flowt/activation`).
   - **Resultado esperado**: La aplicación pasa a estado activada ("instalada"), mostrando el botón para desactivarla y su fecha de activación. En este estado, el usuario tiene acceso efectivo según el middleware `app.access:flowt`.

6. **Marcar la aplicación como `disabled` y comprobar que desaparece**:
   - Cerrar sesión e iniciar sesión como administrador.
   - Ir a **Admin · Aplicaciones**, editar la aplicación `flowt` y cambiar su estado a `disabled` (`PATCH /api/v1/admin/applications/{application}`).
   - Cerrar sesión e iniciar sesión de nuevo con el usuario estándar.
   - Navegar a **Mis aplicaciones**.
   - **Resultado esperado**: La aplicación `flowt` desaparece del catálogo del usuario. Las aplicaciones en estado `disabled` no están disponibles para ningún usuario, independientemente de que tuvieran concesión o la tuvieran activada previamente. Cualquier petición a sus endpoints devuelve HTTP 404 Not Found y el middleware `app.access:flowt` deniega el acceso con HTTP 403 Forbidden.

7. **Ver las entradas en auditoría**:
   - Iniciar sesión como administrador y acceder a la vista **Admin · Auditoría**.
   - **Resultado esperado**: La tabla muestra los eventos registrados en las operaciones anteriores con sus marcas temporales UTC, actor, objetivo y resultado: creación de la aplicación, concesión de acceso al usuario y actualización de estado de la aplicación. Al pulsar "Ver" en cada fila, el modal expone los metadatos contextuales higienizados de cada acción.

## Recorrido manual de la Fase 4 desde la consola de pruebas

Para verificar de forma interactiva en la consola de pruebas (`http://localhost:8000/console`) los flujos de cambio de contraseña, revocación de sesiones, restablecimiento administrativo y autenticación con Google:

1. **Cambiar la contraseña en "Mi cuenta" y comprobar que otra sesión abierta se cierra**:
   - Abrir dos sesiones simultáneas con la misma cuenta de usuario (por ejemplo, en una ventana normal del navegador y en una ventana de incógnito).
   - En la primera ventana, acceder a la vista **Mi cuenta**, localizar el formulario "Cambiar contraseña", introducir la contraseña actual y definir una nueva contraseña (mínimo 12 caracteres) con su confirmación (`PUT /api/v1/account/password`).
   - Pulsar "Actualizar contraseña".
   - **Resultado esperado**: Notificación de éxito en la primera ventana y la sesión actual se mantiene abierta. En la segunda ventana (de incógnito), realizar cualquier acción o recargar la página: la petición responde HTTP 401 Unauthorized y la sesión queda invalidada de inmediato debido a la rotación de `session_version`.

2. **Cerrar las demás sesiones**:
   - Iniciar sesión nuevamente con el usuario en dos ventanas diferentes del navegador.
   - En la primera ventana, acceder a la vista **Mi cuenta** y localizar la sección "Sesiones activas".
   - Pulsar el botón "Cerrar las demás sesiones" (`POST /api/v1/account/sessions/revoke-others`).
   - **Resultado esperado**: Notificación de éxito HTTP 204 No Content en la primera ventana (la sesión en uso continúa activa). En la segunda ventana, al pulsar cualquier botón o recargar, el servidor responde HTTP 401 Unauthorized y la sesión se cierra automáticamente.

3. **Como administrador, emitir un restablecimiento para un usuario y usar el token en "Acceso"**:
   - Iniciar sesión en la consola con una cuenta de rol `admin` y navegar a la vista **Admin · Usuarios**.
   - En la lista de usuarios, localizar una cuenta en estado `active` y pulsar la acción "Restablecer contraseña" (`POST /api/v1/admin/users/{user}/password-reset`).
   - **Resultado esperado**: Notificación de éxito HTTP 201 Created que muestra una única vez el token en claro de 64 caracteres generado y su fecha de expiración (`expires_at`). Copiar el token.
   - Cerrar sesión de administrador (o abrir una ventana limpia) y acceder a la vista **Acceso** en la sección "Restablecer contraseña".
   - Rellenar el formulario con el correo del usuario, el token de 64 caracteres copiado y la nueva contraseña con su confirmación (`POST /api/v1/auth/password/reset`). Pulsar "Restablecer contraseña".
   - **Resultado esperado**: Notificación de éxito HTTP 204 No Content. La contraseña se actualiza, todas las sesiones abiertas previas del usuario se revocan y el token queda consumido. Iniciar sesión a continuación en el formulario de acceso con el correo y la nueva contraseña responde HTTP 200 OK.

4. **Con Google configurado: vincular Google, salir, entrar con Google**:
   - Asegurarse de que `GOOGLE_CLIENT_ID` y `GOOGLE_CLIENT_SECRET` están configurados en `.env`.
   - Iniciar sesión en la consola con una cuenta activa con contraseña y acceder a la vista **Mi cuenta**.
   - En la sección "Identidades externas", pulsar el botón "Vincular cuenta de Google" (`GET /api/v1/auth/google/redirect?intent=link`).
   - En la pantalla de consentimiento de Google, autorizar el acceso con una cuenta de Google que tenga el correo verificado.
   - **Resultado esperado**: Redirección de retorno a la consola con los parámetros `?google=ok&action=linked`. En la vista "Mi cuenta", la tarjeta de Google pasa a estado vinculada (`google_linked: true`), mostrando el correo reportado por Google y la fecha de vinculación.
   - Pulsar "Cerrar sesión" en la cabecera (`POST /api/v1/auth/logout`).
   - En la vista **Acceso**, pulsar el botón "Continuar con Google" (`GET /api/v1/auth/google/redirect?intent=login`).
   - Seleccionar la misma cuenta de Google en la ventana de autorización.
   - **Resultado esperado**: Redirección de retorno con `?google=ok&action=login`. La sesión se inicia automáticamente en la consola y se carga la interfaz de usuario autenticado.

5. **Invitar un correo de Google y registrarse con Google usando la invitación**:
   - Como administrador (en **Admin · Invitaciones** o mediante el comando `php artisan aether:invite nuevo_google@ejemplo.com`), generar una invitación para una dirección de correo de Google que no exista todavía en el sistema. Copiar el token de invitación de 64 caracteres.
   - En una ventana sin sesión activa, acceder a la vista **Acceso** en la consola, sección "Registrarse con invitación".
   - Introducir el token de invitación y pulsar el botón "Registrarme con Google usando esta invitación". La consola valida que el token no esté vacío, envía `POST /api/v1/auth/google/invitation` con el cuerpo `{"invitation_token": "..."}` para guardarlo en la sesión del servidor (sin exponer el token en la URL ni guardarlo en almacenamiento del navegador), y tras recibir HTTP 204 No Content navega a `GET /api/v1/auth/google/redirect?intent=register` (sin el token en la consulta).
   - Completar el flujo en Google iniciando sesión con la cuenta de correo invitada.
   - **Resultado esperado**: Redirección a la consola con `?google=ok&action=registered`. La cuenta queda creada en estado `active` con rol `user`, sin contraseña local (`has_password: false`), con la identidad de Google vinculada y la invitación consumida. La sesión se inicia automáticamente en la consola. En **Mi cuenta**, el usuario puede establecer una contraseña local cuando lo desee sin necesidad de introducir una contraseña actual.

6. **Intentar entrar con una cuenta de Google no vinculada y ver el aviso genérico**:
   - Sin sesión activa en la consola, ir a la vista **Acceso** y pulsar "Continuar con Google" (`GET /api/v1/auth/google/redirect?intent=login`).
   - En la pantalla de Google, seleccionar una cuenta de Google que nunca haya sido vinculada a una cuenta de Aether y que no posea una invitación previa aceptada.
   - **Resultado esperado**: Redirección de retorno a la consola con los parámetros `?google=error&code=not_allowed`. La interfaz muestra un aviso genérico informando de que el acceso no está permitido, sin revelar si el correo existe o no en la plataforma (prevención de enumeración de cuentas).

## Recorrido manual de la Fase 5 desde la consola de pruebas

Para verificar de forma interactiva en la consola de pruebas (`http://localhost:8000/console`) el ciclo completo de eventos de integración, el patrón Transactional Outbox, reintentos con colas de espera, mensajes fallidos y la recepción y gestión de notificaciones internas:

1. **Abrir "Admin · Eventos" y ver el resumen del broker**:
   - Acceder a `http://localhost:8000/console` e iniciar sesión con una cuenta de rol `admin`.
   - En el menú lateral de administración, pulsar **Admin · Eventos**.
   - **Resultado esperado**: La pantalla invoca `GET /api/v1/admin/events/summary` y muestra el estado de conexión del broker (`reachable: true`), el desglose de la bandeja de salida (`outbox`: `pending`, `retrying`, `published`) y la tabla de consumidores registrados (`platform.notifications` y `platform.diagnostics`), detallando sus eventos suscritos y el número de mensajes en cola (`queued`) y fallidos (`failed`).
   - Acceder en paralelo al panel de administración de RabbitMQ en `http://localhost:15672` con las credenciales de desarrollo `guest` / `guest`. En la pestaña **Queues**, comprobar las colas declaradas por la topología:
     - Colas de trabajo: `aether.platform.notifications` y `aether.platform.diagnostics`.
     - Colas de espera por TTL para reintentos: `aether.platform.notifications.retry.1`, `aether.platform.notifications.retry.2`, `aether.platform.notifications.retry.3`, y de forma análoga `aether.platform.diagnostics.retry.1`, `aether.platform.diagnostics.retry.2`, `aether.platform.diagnostics.retry.3`.
     - Colas de fallos definitivos (*dead-letter queues*): `aether.platform.notifications.dead` y `aether.platform.diagnostics.dead`.
     - En la pestaña **Exchanges**, el exchange duradero de tipo topic: `aether.events`.

2. **Enviar un evento de prueba y ver que pasa de pendiente a publicado y que llega una notificación**:
   - En **Admin · Eventos**, situarse en la sección "Emitir evento de prueba".
   - Dejar el campo "Fallo simulado (segundos)" en `0` y pulsar "Emitir evento de prueba" (`POST /api/v1/admin/events/test` con `{"fail_for_seconds": 0}`).
   - **Resultado esperado**: Notificación de éxito con respuesta HTTP 202 Accepted que muestra el UUID del evento emitido.
   - En la pestaña "Bandeja de salida" (`GET /api/v1/admin/events/outbox`), el evento `platform.system.test` aparece inicialmente con estado `pending`.
   - El proceso en segundo plano `outbox` (`php artisan aether:outbox:publish`) extrae el mensaje de PostgreSQL, lo publica en RabbitMQ con confirmación del broker y actualiza la fila a estado `published` con su fecha `published_at` registrada.
   - El worker `consumers` (`php artisan aether:events:consume`) procesa el mensaje en `aether.platform.diagnostics`, registra la idempotencia en `consumed_messages` y emite una notificación para el administrador solicitante. En la cabecera de la consola, el icono de campana de notificaciones muestra un indicador de nueva notificación (`GET /api/v1/notifications/unread-count`).

3. **Enviar otro con fallo simulado de 60 segundos, ver los reintentos, esperar y reprocesarlo**:
   - En el formulario de prueba, introducir `60` en "Fallo simulado (segundos)" y pulsar "Emitir evento de prueba" (`POST /api/v1/admin/events/test` con `{"fail_for_seconds": 60}`).
   - **Resultado esperado**: Notificación de éxito HTTP 202 Accepted.
   - El worker `outbox` publica el evento en RabbitMQ.
   - El consumidor de diagnóstico recibe el evento y, al comprobar que la fecha `fail_until` está en el futuro (60 segundos), lanza una excepción de error simulado.
   - El worker de consumidores rechaza el mensaje y lo enruta a la cola de espera de primer reintento (`aether.platform.diagnostics.retry.1`). Tras expirar el TTL de 5 segundos, el mensaje vuelve automáticamente a la cola principal. Al persistir el fallo simulado, se reintenta y pasa a `.retry.2` (30 segundos). Agotados los reintentos configurados, el mensaje es depositado en la cola de fallos `aether.platform.diagnostics.dead`.
   - En la consola, cambiar a la pestaña "Mensajes fallidos" y seleccionar el consumidor `platform.diagnostics` (`GET /api/v1/admin/events/failed?consumer=platform.diagnostics`).
   - **Resultado esperado**: Aparece el mensaje en la tabla mostrando su identificador, intentos agotados, marca temporal de fallo y el mensaje de error higienizado ("Fallo simulado hasta...").
   - Esperar a que transcurran los 60 segundos del fallo simulado.
   - Pulsar el botón "Reprocesar" en la fila del mensaje (`POST /api/v1/admin/events/failed/platform.diagnostics/{messageId}/reprocess`).
   - **Resultado esperado**: HTTP 200 OK. El mensaje se reinyecta en la cola de trabajo principal con contador de intentos reiniciado a 1 y cabecera de reprocesado incrementada. El worker de consumidores lo consume inmediatamente con éxito, desaparece de la lista de fallos y el efecto queda completado.

4. **Conceder acceso a una aplicación a otro usuario y ver su notificación**:
   - Navegar a **Admin · Aplicaciones**.
   - En la tarjeta o fila de la aplicación `flowt`, pulsar el botón de gestión de usuarios.
   - Buscar y seleccionar un usuario estándar diferente y pulsar "Conceder acceso" (`PUT /api/v1/admin/applications/{application}/users/{user}`).
   - **Resultado esperado**: Notificación de éxito. La acción registra dentro de la transacción PostgreSQL el evento de integración `platform.application.access_granted`.
   - El worker `outbox` publica el evento y el consumidor `platform.notifications` lo procesa, insertando una fila en la tabla `notifications` asociada al usuario al que se le concedió el acceso.
   - Cerrar sesión de administrador e iniciar sesión con la cuenta del usuario estándar.
   - **Resultado esperado**: En la barra superior, el indicador de notificaciones señala 1 notificación no leída. Al pulsar en la campana o navegar a la vista de notificaciones (`GET /api/v1/notifications`), se muestra la tarjeta "Acceso concedido a Flowt" con su cuerpo descriptivo, fecha UTC y enlace de acción `/apps/flowt`.

5. **Marcar notificaciones como leídas**:
   - En la vista de notificaciones del usuario estándar, pulsar en la notificación para marcarla como leída individualmente (`POST /api/v1/notifications/{notification}/read`) o pulsar el botón "Marcar todas como leídas" (`POST /api/v1/notifications/read-all`).
   - **Resultado esperado**: La notificación actualiza visualmente su estado a leída (`read_at` con fecha y hora actual), el contador no leído (`GET /api/v1/notifications/unread-count`) pasa a 0 y desaparece el badge de alerta en la cabecera. Si el usuario pulsa el botón de eliminar (`DELETE /api/v1/notifications/{notification}`), la notificación se borra definitivamente de su bandeja respondiendo HTTP 204 No Content.

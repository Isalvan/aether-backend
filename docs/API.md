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

### Tiempo real y WebSockets (`/broadcasting/auth`)

Sincronización en tiempo real mediante WebSockets con Laravel Reverb (ADR-0013) para avisos mínimos de invalidación de recursos al frontend.

#### `POST /broadcasting/auth`

Autoriza la suscripción del cliente a canales privados de WebSockets.

- **Middleware**: `web`, `account.session`, `auth:sanctum`.
- **Cabeceras**:
  - `Cookie`: sesión web autenticada de Sanctum (`aether_backend_session`).
  - `X-XSRF-TOKEN`: token CSRF obtenido previamente de `GET /sanctum/csrf-cookie`.
  - `Content-Type`: `application/x-www-form-urlencoded` o `application/json`.
- **Cuerpo**:
  - `socket_id`: identificador de conexión asignado por el servidor WebSocket al cliente.
  - `channel_name`: nombre del canal que se desea autorizar. Formato para cuentas: `private-users.{id}`.
- **Comportamiento**:
  - Verifica que exista una sesión activa válida y que la cuenta no esté inhabilitada ni eliminada (`account.session`).
  - Evalúa la autorización del canal privado en `routes/channels.php`: comprueba que `{id}` coincida con el identificador de la cuenta autenticada (`$user->getKey() === $id`). Solo el dueño de la cuenta puede suscribirse a su propio canal.
  - Si no hay sesión o la cuenta está inactiva, responde HTTP 401 Unauthorized.
  - Si el usuario intenta autorizar la suscripción al canal de otro usuario, responde HTTP 403 Forbidden.
  - Solo acepta POST (GET responde 405) y canales que empiecen por `private-users.`; cualquier otro (presencia, públicos, otros prefijos) responde HTTP 403.
- **Respuesta HTTP 200 OK**:
  Firma de autenticación requerida por el protocolo Pusher:
  ```json
  {
    "auth": "aether-local-key:firma..."
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa o cuenta inactiva.
  - HTTP 403: Intento de suscribirse a un canal ajeno.
  - HTTP 419: Token CSRF (`X-XSRF-TOKEN`) ausente o inválido.

#### Evento `resource.changed` (WebSockets)

Aviso mínimo emitido por el backend a través del canal privado `users.{id}` cuando se produce una mutación en un recurso perteneciente a la cuenta del usuario.

- **Canal**: `private-users.{id}` (donde `{id}` es el UUID de la cuenta autenticada).
- **Nombre del evento**: `resource.changed`.
- **Momento de emisión y garantías**:
  - Se difunde tras la confirmación de la transacción de base de datos en PostgreSQL (`afterCommit`).
  - Si la transacción revierte (`rollback`), no se emite ningún evento.
  - Si el servidor Reverb o WebSockets falla, la petición HTTP original no falla (se registra el error).
  - El aviso es un extra: el frontend debe seguir funcionando sin él (volviendo a pedir los datos al recuperar el foco de la ventana o tras cada escritura).
- **Carga útil (*payload*)**:
  ```json
  {
    "app": "flowt",
    "resource": "transactions",
    "action": "created",
    "ids": ["019273c5-9f5a-7b3b-8f2e-4b69d0c6491a"]
  }
  ```
- **Campos de la carga útil**:
  - `app`: aplicación propietaria del recurso (`"flowt"` o `"platform"`).
  - `resource`: recurso afectado.
    - En Flowt: `"transactions"`, `"wallets"`, `"banks"`, `"subscriptions"`, `"categories"`, `"settings"`.
    - En Platform: `"notifications"`.
    - En importaciones completas: `"*"`.
  - `action`: mutación producida (`"created"`, `"updated"`, `"deleted"`, `"voided"`, `"imported"`).
  - `ids`: array de identificadores UUID de los recursos afectados (vacío `[]` cuando `resource: "*"`).
- **Reglas de emisión y efectos colaterales**:
  - Un cambio en un movimiento (`resource: "transactions"`) emite también `wallets` con acción `"updated"` (para reflejar cambios de saldos) y, si el movimiento está asociado a un banco, emite además `banks` con acción `"updated"`.
  - Una importación real de Flowt emite:
    ```json
    {
      "app": "flowt",
      "resource": "*",
      "action": "imported",
      "ids": []
    }
    ```
- **Uso en el cliente y privacidad**:
  - Nunca viajan importes, nombres ni conceptos en el payload del evento.
  - El cliente utiliza el aviso exclusivamente como señal de invalidación de caché para volver a solicitar el recurso por la API REST, que es la única que aplica las reglas de autorización, permisos y serialización canónica.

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

## Cuenta: perfil y preferencias

Actúan siempre sobre la cuenta autenticada. Requieren sesión.

| Método y ruta | Cuerpo | Respuesta |
| --- | --- | --- |
| `GET /api/v1/account/profile` | — | 200 `{ "data": { "id", "name", "email", "avatar_url", "created_at" } }` |
| `PATCH /api/v1/account/profile` | `{ "name": "Nombre visible" }` (1 a 120 caracteres, sin caracteres de control; se recortan los espacios) | 200 con el perfil. Audita `identity.user.profile_updated` solo si el nombre cambia, sin guardar el nombre |
| `GET /api/v1/account/preferences` | — | 200 `{ "data": { "locale": "es-ES", "timezone": "Europe/Madrid", "theme": "system" } }`; sin preferencias guardadas devuelve estos valores por defecto |
| `PUT /api/v1/account/preferences` | cualquier subconjunto no vacío de `locale` (`es-ES`, `en-US`), `timezone` (identificador IANA) y `theme` (`system`, `light`, `dark`) | 200 con las preferencias resultantes; lo no enviado se conserva |

Errores: 401 sin sesión; 422 con el detalle por campo. El correo no se puede cambiar por estos endpoints. `GET /api/v1/auth/me` incluye las preferencias en `user.preferences`.

La zona horaria de la cuenta es la referencia para todos los cálculos de fechas locales de las aplicaciones (por ejemplo, a qué día pertenece un movimiento de Flowt). Los módulos la consultan con `Platform\Accounts\Models\UserPreference::forUser($userId)`.

En la consola de pruebas: vista **Mi cuenta**, tarjetas "Perfil" y "Preferencias". El tema preferido es el que usarán los frontends; no cambia el tema de la propia consola.

## Recorrido manual de la Fase 5 desde la consola de pruebas

Requisitos: `docker compose up -d` (incluye los servicios `outbox`, `consumers` y `scheduler`) y una cuenta con rol `admin`. Todo se hace en `http://localhost:8000/console`.

1. **Resumen del broker.** Entrar en **Admin · Eventos**. El bloque "Resumen de eventos" muestra el estado del broker ("conectado"), los contadores de la bandeja de salida y los dos consumidores (`platform.notifications` y `platform.diagnostics`) con sus mensajes en cola y fallidos. El enlace "Panel de RabbitMQ (15672)" abre `http://localhost:15672` (`guest` / `guest`, solo desarrollo): en **Queues** se ven, por cada consumidor, la cola de trabajo (`aether.<consumidor>`), tres colas de espera (`.retry.1`, `.retry.2`, `.retry.3`) y la cola de fallos (`.dead`); en **Exchanges**, `aether.events`.
2. **Evento de prueba correcto.** En "Evento de prueba", dejar "Fallar durante (segundos)" en `0` y pulsar "Enviar evento de prueba". Aparece el aviso con el identificador del evento. En "Bandeja de salida", pulsar "Recargar": el evento `platform.system.test` figura como `published` (lo habitual es que se publique en menos de un segundo). Entrar en **Notificaciones**: hay una notificación "Evento de prueba procesado" sin leer y el menú lateral muestra `Notificaciones (1)`.
3. **Fallo, reintentos y reproceso.** Enviar otro evento de prueba con `170` segundos. El consumidor falla en cada entrega; con las esperas por defecto (5, 30 y 120 segundos) el mensaje llega a "Mensajes fallidos" unos 155 segundos después, con 4 entregas y el error `RuntimeException: Fallo simulado por el evento de prueba.`. Mientras tanto, en el panel de RabbitMQ se le ve pasar por las colas `.retry`. Pasados los 170 segundos, pulsar "Reprocesar": el mensaje desaparece de la lista, llega una segunda notificación y en **Admin · Auditoría** queda `events.message.reprocessed`. "Descartar" lo elimina sin procesarlo y audita `events.message.discarded`.
4. **Notificación por un cambio real.** En **Admin · Aplicaciones**, conceder acceso a `flowt` a un usuario que no lo tenga. Ese usuario recibe la notificación "Tienes acceso a Flowt". Concederlo una segunda vez no genera otro evento ni otra notificación. Registrar una cuenta nueva con invitación genera "Te damos la bienvenida a Aether".
5. **Bandeja del usuario.** En **Notificaciones**: "Marcar como leída" cambia el estado y baja el contador; "Solo no leídas" + "Filtrar" oculta las leídas; "Marcar todas como leídas" y "Eliminar" hacen lo que indican. Cada usuario ve solo las suyas, también si es administrador.
6. **Caída del broker.** Ejecutar `docker compose stop rabbitmq`, enviar un evento de prueba y pulsar "Actualizar" y "Recargar": el broker aparece "sin conexión", el evento queda `retrying` con el error de conexión y los mensajes fallidos avisan de que el broker no está disponible. Tras `docker compose start rabbitmq`, el evento se publica solo en el siguiente reintento (la espera crece de 5 segundos a un máximo de 5 minutos) y llega su notificación. Nada se pierde y los procesos `outbox` y `consumers` no necesitan reiniciarse.

## Flowt

Endpoints de carteras, categorías y movimientos financieros de Flowt (Fase 7.1, ADR-0007). Todos los endpoints se encuentran bajo el prefijo `/api/v1/flowt`.

### Requisitos de acceso

- **Autenticación**: Exige sesión de primera parte autenticada (`web`, `account.session`, `auth:sanctum`). Peticiones sin sesión responden HTTP 401 Unauthorized.
- **Acceso a la aplicación**: Protegido por el middleware `app.access:flowt`. Requiere que la aplicación `flowt` esté en estado `active` en el catálogo y que el usuario la tenga disponible y activada en su cuenta (`activated_at` no nulo). Si el usuario carece de concesión o no ha activado la aplicación, responde HTTP 403 Forbidden (`{ "message": "Esta aplicación no está disponible o no está activada en tu cuenta." }`).
- **Aislamiento**: Toda consulta filtra por `user_id` de la cuenta autenticada. Un recurso inexistente, de otra cuenta o eliminado lógicamente responde HTTP 404 Not Found con idéntico cuerpo en los tres casos (`{ "message": "Recurso no encontrado." }`). Un identificador de otra cuenta enviado en el cuerpo de una petición (`wallet_id`, `category_id`, `from_wallet_id`, `to_wallet_id`) se trata como inexistente: responde HTTP 422 Unprocessable Entity en ese campo sin desvelar su existencia.
- **Límite de peticiones**: Aplica `throttle:session` (120 peticiones por minuto por cuenta).
- **Zonas horarias**: Los filtros de fecha (`from`, `to`) reciben fechas de calendario en formato `YYYY-MM-DD` locales del usuario. El backend las convierte a instantes UTC utilizando `Platform\Accounts\Models\UserPreference::forUser($userId)->timezone` (por defecto `Europe/Madrid`). Los instantes se persisten y devuelven siempre en UTC (ISO 8601).

### Convención de dinero

- Todo valor monetario se maneja exclusivamente en **unidades mínimas de la divisa** (`*_minor`, céntimos para EUR, USD y GBP) representado como entero estricto de 64 bits (`BIGINT`), junto al código ISO 4217 de la divisa (`CHAR(3)` en mayúsculas).
- **Prohibido el uso de coma flotante y decimales**: Ni en PHP, ni en JSON, ni en SQL se admiten tipos `float` ni cadenas decimales.
- **Ejemplo**: `1250` con divisa `EUR` equivale exactamente a `12,50 €`. Enviar `12.5`, `"12,50"` o notación científica como `1e3` es rechazado con error HTTP 422 Unprocessable Entity.

### Formas de los recursos

- **Listas paginadas**: Estructura canónica `{ "data": [...], "meta": { "current_page": 1, "per_page": 25, "total": 1, "last_page": 1 } }` mediante `Platform\System\Http\Pagination`.
- **Listas no paginadas** (carteras y categorías): `{ "data": [...] }` (en carteras se incluye además `meta: { "totals": [ { "currency": "EUR", "balance_minor": 150000 } ] }`).
- **Recurso individual**: `{ "data": { ... } }`.
- **Marcas temporales**: Cadenas en formato ISO 8601 en UTC (`YYYY-MM-DDTHH:MM:SSZ`).
- **Mensajes de error**: Textos descriptivos en español bajo la clave `message`, con detalle por campo en `errors` para respuestas HTTP 422.

#### Estructura de Cartera (`Wallet`)

```json
{
  "id": "01926b10-7000-7000-8000-000000000001",
  "name": "Principal",
  "currency": "EUR",
  "wallet_type": "primary",
  "allocation_type": "remainder",
  "fixed_allocation_minor": null,
  "allocation_basis_points": null,
  "goal_amount_minor": null,
  "cap_at_goal": false,
  "top_up_source_wallet_id": null,
  "top_up_target_minor": null,
  "extra_allocation_minor": null,
  "extra_allocation_months": null,
  "debt": null,
  "sort_order": 0,
  "is_active": true,
  "balance_minor": 150000,
  "created_at": "2026-10-13T10:00:00Z",
  "updated_at": "2026-10-13T10:00:00Z"
}
```

*Nota*: Si la cartera mantiene deuda pendiente con una prestamista, el campo `debt` contiene un objeto con `{ "lender_wallet_id": "uuid", "lender_wallet_name": "Nombre", "outstanding_minor": entero_positivo }`; en caso contrario es `null`.

#### Estructura de Categoría (`Category`)

```json
{
  "id": "01926b10-8000-7000-8000-000000000001",
  "code": "alimentacion",
  "label": "Alimentación",
  "kind": "expense",
  "is_system": true
}
```

*Nota*: En las categorías propias creadas por el usuario, `code` es `null` e `is_system` es `false`.

#### Estructura de Movimiento (`Transaction`)

```json
{
  "id": "01926b10-9000-7000-8000-000000000001",
  "kind": "expense",
  "status": "posted",
  "concept": "Compra semanal supermercado",
  "amount_minor": 4550,
  "currency": "EUR",
  "compensated_minor": 1500,
  "net_amount_minor": 3050,
  "compensations": [
    {
      "transaction_id": "01926b10-9000-7000-8000-000000000002",
      "concept": "Bizum reembolso mitad compra",
      "kind": "income",
      "amount_minor": 1500
    }
  ],
  "occurred_at": "2026-10-13T14:30:00Z",
  "category": {
    "id": "01926b10-8000-7000-8000-000000000001",
    "label": "Alimentación"
  },
  "subscription": null,
  "financial_account": {
    "id": "01926b10-b000-7000-8000-000000000001",
    "name": "Cuenta Nómina"
  },
  "original_concept": null,
  "notes": "Ticket compra alimentación",
  "source": "manual",
  "entries": [
    {
      "wallet_id": "01926b10-7000-7000-8000-000000000001",
      "wallet_name": "Principal",
      "amount_minor": -4550
    }
  ],
  "created_at": "2026-10-13T14:30:00Z",
  "updated_at": "2026-10-13T14:30:00Z",
  "voided_at": null
}
```

*Nota*: En `entries`, `amount_minor` lleva signo: positivo representa entrada de fondos en la cartera; negativo representa salida de fondos. En compensaciones, `compensated_minor` refleja el importe cubierto por enlaces vigentes con movimientos del tipo contrario, `net_amount_minor` es el neto disponible (`amount_minor - compensated_minor`) y `compensations` enumera los enlaces activos con sus importes. En gastos (`expense`), el campo `subscription` contiene `{ "id": "uuid", "name": "Nombre" }` si el movimiento está asociado a una suscripción propia, o `null` si no lo está; en ingresos y transferencias es siempre `null`. El campo `financial_account` contiene `{ "id": "uuid", "name": "Nombre" }` si el movimiento está asociado a una cuenta financiera o banco de procedencia, o `null` si no lo está. `original_concept` conserva el concepto bancario original antes de cualquier edición por el usuario, o `null`.

#### Estructura de Banco (`Bank`)

```json
{
  "id": "01926b10-b000-7000-8000-000000000001",
  "name": "Cuenta Nómina",
  "catalog_key": "es_bbva",
  "currency": "EUR",
  "is_active": true,
  "anchor_balance_minor": 150000,
  "anchored_at": "2026-10-14T08:00:00Z",
  "last_offset_minor": 0,
  "estimated_balance_minor": 145450,
  "movements_since_anchor": 1,
  "created_at": "2026-10-14T08:00:00Z",
  "updated_at": "2026-10-14T08:00:00Z"
}
```

*Nota*: `anchor_balance_minor`, `anchored_at` y `last_offset_minor` reflejan el último saldo de referencia (ancla) fijado manualmente o en la importación. Si el banco no tiene ancla fijada, estos tres campos son `null`, `estimated_balance_minor` es `null` y `movements_since_anchor` es `0`. `catalog_key` es la clave identificadora opcional de la entidad en el catálogo, o `null`.

#### Estructura de Suscripción (`Subscription`)

```json
{
  "id": "01926b10-a000-7000-8000-000000000001",
  "name": "Servicio de Streaming",
  "total_amount_minor": 1799,
  "user_amount_minor": 899,
  "currency": "EUR",
  "frequency": "monthly",
  "start_date": "2026-10-01",
  "payment_day": 1,
  "category": "streaming",
  "color": "#8b5cf6",
  "is_active": true,
  "cancel_effective_date": null,
  "effectively_active": true,
  "wallet_id": "01926b10-7000-7000-8000-000000000003",
  "wallet_name": "Suscripciones",
  "monthly_equivalent_minor": 899,
  "next_charge_date": "2026-11-01",
  "created_at": "2026-10-13T10:00:00Z",
  "updated_at": "2026-10-13T10:00:00Z"
}
```

*Nota*: `total_amount_minor` es el coste íntegro del servicio y `user_amount_minor` la porción que paga el usuario (o `null` si la abona entera). `monthly_equivalent_minor` es el coste mensual equivalente derivado de lo que paga el usuario. `effectively_active` (`true`/`false`) refleja si la suscripción está activa y no tiene una baja efectiva hoy o antes (según la zona horaria de la cuenta). `next_charge_date` indica el siguiente cobro a partir de hoy inclusive; nunca es anterior a `start_date` y se fija a `null` si la suscripción no es efectivamente activa o si el cobro coincide o supera `cancel_effective_date`.

#### Estructura de Ajustes de Flowt (`FlowtSettings`)

```json
{
  "base_currency": "EUR",
  "period_start": 1,
  "weekly_hours": 40,
  "small_purchase_threshold_minor": 1000,
  "highlighted_figure": "Ahorro anual",
  "has_pin": true,
  "pin_locked_until": null
}
```

*Nota*: `period_start` puede ser `"payroll"` o un entero del 1 al 28. `has_pin` refleja si la cuenta dispone de PIN de privacidad. `pin_locked_until` es una marca temporal ISO 8601 en UTC mientras el PIN permanezca bloqueado tras 5 fallos consecutivos, o `null` si no lo está. El hash del PIN nunca se expone en la API.

---

### Carteras (`/api/v1/flowt/wallets`)

#### `GET /api/v1/flowt/wallets`
Lista todas las carteras de la cuenta del usuario autenticado (sin paginar), ordenadas por `sort_order ASC, created_at ASC`.

- **Parámetros de consulta (query string)**:
  - `include_inactive`: booleano opcional (`true` o `false`, por defecto `false`). Si es `false`, devuelve exclusivamente las carteras activas (`is_active = true`).
- **Respuesta HTTP 200 OK**:
  ```json
  {
    "data": [
      {
        "id": "01926b10-7000-7000-8000-000000000001",
        "name": "Principal",
        "currency": "EUR",
        "wallet_type": "primary",
        "allocation_type": "remainder",
        "fixed_allocation_minor": null,
        "allocation_basis_points": null,
        "goal_amount_minor": null,
        "cap_at_goal": false,
        "top_up_source_wallet_id": null,
        "top_up_target_minor": null,
        "extra_allocation_minor": null,
        "extra_allocation_months": null,
        "debt": null,
        "sort_order": 0,
        "is_active": true,
        "balance_minor": 150000,
        "created_at": "2026-10-13T10:00:00Z",
        "updated_at": "2026-10-13T10:00:00Z"
      },
      {
        "id": "01926b10-7000-7000-8000-000000000002",
        "name": "Gastos comunes",
        "currency": "EUR",
        "wallet_type": "standard",
        "allocation_type": "fixed",
        "fixed_allocation_minor": 20000,
        "allocation_basis_points": null,
        "goal_amount_minor": 100000,
        "cap_at_goal": false,
        "top_up_source_wallet_id": "01926b10-7000-7000-8000-000000000001",
        "top_up_target_minor": 50000,
        "extra_allocation_minor": 15000,
        "extra_allocation_months": [6, 12],
        "debt": {
          "lender_wallet_id": "01926b10-7000-7000-8000-000000000001",
          "lender_wallet_name": "Principal",
          "outstanding_minor": 35000
        },
        "sort_order": 1,
        "is_active": true,
        "balance_minor": 50000,
        "created_at": "2026-10-13T10:05:00Z",
        "updated_at": "2026-10-13T10:05:00Z"
      }
    ],
    "meta": {
      "totals": [
        {
          "currency": "EUR",
          "balance_minor": 200000
        }
      ]
    }
  }
  ```
- **Errores**: HTTP 401, HTTP 403 (sin aplicación Flowt activa).

#### `POST /api/v1/flowt/wallets`
Crea una nueva cartera colocándola al final del listado (`sort_order = máximo + 1`, o 0 si es la primera). Audita `flowt.wallet.created` con `target` = cartera y metadatos sin importes ni nombres.

- **Cuerpo JSON**:
  - `name`: cadena obligatoria (1 a 100 caracteres, sin caracteres de control).
  - `currency`: cadena opcional de 3 letras mayúsculas ISO 4217 (debe pertenecer a `config('flowt.currencies')`, por defecto la primera: `EUR`).
  - `wallet_type`: cadena opcional (`standard`, `primary`, `subscriptions`, `cash`, `internal`; por defecto `standard`). Como máximo puede existir una cartera `primary` y una `subscriptions` activas por divisa por cuenta.
  - `allocation_type`: cadena opcional (`fixed`, `percentage`, `remainder`, `none`; por defecto `none`).
  - `fixed_allocation_minor`: entero nullable (obligatorio y >= 0 si `allocation_type = fixed`; debe ser nulo en los demás).
  - `allocation_basis_points`: entero nullable (obligatorio y entre 0 y 10000 si `allocation_type = percentage`; debe ser nulo en los demás).
  - `goal_amount_minor`: entero nullable (>= 0 y <= `config('flowt.max_amount_minor')`).
  - `cap_at_goal`: booleano opcional (por defecto `false`).
  - `top_up_source_wallet_id`: UUID nullable de otra cartera propia activa y de la misma divisa.
  - `top_up_target_minor`: entero nullable (>= 0 y <= `config('flowt.max_amount_minor')`).
  - `extra_allocation_minor`: entero nullable (>= 0 y <= `config('flowt.max_amount_minor')`).
  - `extra_allocation_months`: array de enteros nullable (meses de 1 a 12, máx. 12 elementos, sin repetir).
- **Ejemplo de solicitud**:
  ```json
  {
    "name": "Fondo de emergencia",
    "currency": "EUR",
    "wallet_type": "standard",
    "allocation_type": "fixed",
    "fixed_allocation_minor": 15000,
    "goal_amount_minor": 600000,
    "cap_at_goal": true,
    "top_up_source_wallet_id": "01926b10-7000-7000-8000-000000000001",
    "top_up_target_minor": 50000,
    "extra_allocation_minor": 30000,
    "extra_allocation_months": [6, 12]
  }
  ```
- **Respuesta HTTP 201 Created**: Devuelve `{ "data": { ... } }` con la cartera creada, `balance_minor: 0`, `debt: null` y `sort_order` asignado.
- **Errores**:
  - HTTP 422: Error de validación (por ejemplo, incoherencia entre `allocation_type` y sus campos; divisa no admitida; prestamista inválida, inactiva o de otra divisa; meses extra fuera de 1–12 o repetidos; más de una cartera `primary` o `subscriptions` activa por divisa; superación del límite máximo de carteras `config('flowt.max_wallets')` = 100).

#### `GET /api/v1/flowt/wallets/{wallet}`
Consulta el detalle de una cartera por su UUID, calculando su `balance_minor` y su objeto `debt` en tiempo real.

- **Respuesta HTTP 200 OK**: `{ "data": { ... } }`.
- **Errores**: HTTP 404 Not Found si no existe, pertenece a otra cuenta o fue eliminada.

#### `PATCH /api/v1/flowt/wallets/{wallet}`
Modifica los datos de una cartera existente. Admite cambiar cualquiera de los campos configurables salvo `currency` (enviar una divisa diferente responde HTTP 422). Admite archivar la cartera (`is_active: false`) incluso si mantiene saldo, pero requiere saldar antes toda deuda: si la cartera mantiene deuda pendiente con otra o ha prestado fondos a otra (`debts->involves`), responde HTTP 422 en `is_active` (`"Hay que saldar la deuda entre carteras antes de archivarla."`). Si cambia `is_active`, audita `flowt.wallet.archived` o `flowt.wallet.restored` sin datos sensibles en metadatos.

- **Cuerpo JSON**: Cualquier subconjunto no vacío de `name`, `wallet_type`, `allocation_type`, `fixed_allocation_minor`, `allocation_basis_points`, `goal_amount_minor`, `cap_at_goal`, `top_up_source_wallet_id`, `top_up_target_minor`, `extra_allocation_minor`, `extra_allocation_months` e `is_active`.
- **Ejemplo de solicitud**:
  ```json
  {
    "name": "Fondo de imprevistos",
    "goal_amount_minor": 800000,
    "top_up_target_minor": 60000
  }
  ```
- **Respuesta HTTP 200 OK**: `{ "data": { ... } }` con los datos actualizados.
- **Errores**:
  - HTTP 404: Cartera no encontrada o ajena.
  - HTTP 422: Cambio de divisa no permitido; deuda pendiente al intentar archivar (`is_active: false`); prestamista inválida; violación de unicidad de tipo `primary`/`subscriptions` activa al reactivar o editar.

#### `PUT /api/v1/flowt/wallets/order`
Reordena todas las carteras activas de la cuenta.

- **Cuerpo JSON**:
  - `wallet_ids`: array con los UUIDs de **todas** las carteras activas no eliminadas del usuario, sin omisiones ni repeticiones. Reasigna secuencialmente `sort_order` desde 0 hasta n-1.
- **Ejemplo de solicitud**:
  ```json
  {
    "wallet_ids": [
      "01926b10-7000-7000-8000-000000000002",
      "01926b10-7000-7000-8000-000000000001"
    ]
  }
  ```
- **Respuesta HTTP 200 OK**: Devuelve la lista completa de carteras reordenadas con su `meta.totals`.
- **Errores**:
  - HTTP 422: Si la lista de identificadores no coincide exactamente con el conjunto de carteras activas de la cuenta (faltan carteras, incluye IDs repetidos o incluye IDs ajenos/inexistentes).

#### `DELETE /api/v1/flowt/wallets/{wallet}`
Eliminación lógica de una cartera. Exige que la cartera no mantenga deuda pendiente (como deudora o como prestamista) y que no tenga ningún asiento en su historia (`WalletBalances::hasHistory = false`). Audita `flowt.wallet.deleted` con `target` = cartera y metadatos sin importes ni nombres.

- **Respuesta HTTP 204 No Content**: Si no tiene historia ni deuda.
- **Errores**:
  - HTTP 404: Si no existe, es de otra cuenta o ya fue eliminada.
  - HTTP 409 Conflict:
    - Si la cartera tiene deuda pendiente como deudora o como prestamista:
      ```json
      {
        "message": "Hay que saldar la deuda entre carteras antes de eliminarla."
      }
      ```
    - Si la cartera contiene algún movimiento histórico contabilizado o anulado:
      ```json
      {
        "message": "La cartera tiene movimientos y no se puede eliminar. Puedes archivarla."
      }
      ```

#### `POST /api/v1/flowt/wallets/{wallet}/top-up`
Subsanar el déficit de una cartera hasta su umbral mínimo configurado mediante un préstamo desde una cartera prestamista.
Genera automáticamente una transferencia entre carteras (`source: 'automation'`) y registra el apunte correspondiente en el libro de deudas.

- **Parámetros de ruta**: `wallet` (UUID de la cartera a subsanar).
- **Cuerpo JSON**: Vacío.
- **Comportamiento**:
  - La cartera debe estar activa (`is_active = true`) y tener configurado `top_up_target_minor`.
  - El saldo actual debe ser inferior al mínimo objetivo (`top_up_target_minor`). Si ya lo alcanza o supera, responde HTTP 422.
  - Selecciona la prestamista: si `top_up_source_wallet_id` está definido, usa esa cartera; si no, escoge la primera cartera activa utilizable de la misma divisa con `allocation_type = remainder`, luego `wallet_type = primary`, o la primera disponible por orden.
  - Restricción de prestamista única: si la cartera deudora ya debe dinero a otra prestamista distinta de la seleccionada, responde HTTP 422 exigiendo saldar primero la deuda existente.
  - Calcula el importe exacto `amount = top_up_target_minor - balance_actual`.
  - Contabiliza una transferencia con concepto `"Préstamo a {nombre_cartera}"` (`-amount` en la prestamista, `+amount` en la deudora).
  - Registra una fila en `flowt_wallet_debt_entries` (`amount_minor = amount`).
  - Audita `flowt.wallet.topped_up` con target = cartera, sin importes ni nombres en metadatos.
- **Ejemplo de respuesta HTTP 201 Created**:
  ```json
  {
    "data": {
      "wallet": {
        "id": "01926b10-7000-7000-8000-000000000002",
        "name": "Gastos comunes",
        "currency": "EUR",
        "wallet_type": "standard",
        "allocation_type": "fixed",
        "fixed_allocation_minor": 20000,
        "allocation_basis_points": null,
        "goal_amount_minor": 100000,
        "cap_at_goal": false,
        "top_up_source_wallet_id": "01926b10-7000-7000-8000-000000000001",
        "top_up_target_minor": 50000,
        "extra_allocation_minor": 15000,
        "extra_allocation_months": [6, 12],
        "debt": {
          "lender_wallet_id": "01926b10-7000-7000-8000-000000000001",
          "lender_wallet_name": "Principal",
          "outstanding_minor": 35000
        },
        "sort_order": 1,
        "is_active": true,
        "balance_minor": 50000,
        "created_at": "2026-10-13T10:05:00Z",
        "updated_at": "2026-10-13T10:05:00Z"
      },
      "transaction": {
        "id": "01926b10-9000-7000-8000-000000000050",
        "kind": "transfer",
        "status": "posted",
        "concept": "Préstamo a Gastos comunes",
        "amount_minor": 35000,
        "currency": "EUR",
        "compensated_minor": 0,
        "net_amount_minor": 35000,
        "compensations": [],
        "occurred_at": "2026-10-13T16:00:00Z",
        "category": null,
        "notes": null,
        "source": "automation",
        "entries": [
          {
            "wallet_id": "01926b10-7000-7000-8000-000000000001",
            "wallet_name": "Principal",
            "amount_minor": -35000
          },
          {
            "wallet_id": "01926b10-7000-7000-8000-000000000002",
            "wallet_name": "Gastos comunes",
            "amount_minor": 35000
          }
        ],
        "created_at": "2026-10-13T16:00:00Z",
        "updated_at": "2026-10-13T16:00:00Z",
        "voided_at": null
      }
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Cartera no encontrada o ajena.
  - HTTP 422: Cartera inactiva, sin mínimo configurado, saldo ya suficiente, sin prestamista utilizable, deuda viva con otra prestamista, o importe que supera el máximo permitido por movimiento (`config('flowt.max_amount_minor')`).
  - HTTP 429: Demasiadas solicitudes.

#### `POST /api/v1/flowt/wallets/{wallet}/debt/settle`
Salda íntegramente toda la deuda pendiente de una cartera mediante una transferencia a su cartera prestamista.

- **Parámetros de ruta**: `wallet` (UUID de la cartera deudora).
- **Cuerpo JSON**: Vacío.
- **Comportamiento**:
  - La cartera debe tener deuda pendiente calculada (`outstanding_minor > 0`).
  - Tanto la cartera deudora como la prestamista deben estar activas y compartir la misma divisa.
  - Contabiliza una transferencia con concepto `"Devolución a {nombre_prestamista}"` y `source = 'automation'` (`-amount` en la deudora, `+amount` en la prestamista) por el importe total adeudado.
  - Registra un apunte negativo en `flowt_wallet_debt_entries` (`amount_minor = -amount`), cancelando la deuda pendiente (`debt: null`).
  - Audita `flowt.wallet.debt_settled` con target = cartera deudora, sin importes ni nombres en metadatos.
- **Ejemplo de respuesta HTTP 201 Created**:
  ```json
  {
    "data": {
      "wallet": {
        "id": "01926b10-7000-7000-8000-000000000002",
        "name": "Gastos comunes",
        "currency": "EUR",
        "wallet_type": "standard",
        "allocation_type": "fixed",
        "fixed_allocation_minor": 20000,
        "allocation_basis_points": null,
        "goal_amount_minor": 100000,
        "cap_at_goal": false,
        "top_up_source_wallet_id": "01926b10-7000-7000-8000-000000000001",
        "top_up_target_minor": 50000,
        "extra_allocation_minor": 15000,
        "extra_allocation_months": [6, 12],
        "debt": null,
        "sort_order": 1,
        "is_active": true,
        "balance_minor": 15000,
        "created_at": "2026-10-13T10:05:00Z",
        "updated_at": "2026-10-13T10:05:00Z"
      },
      "transaction": {
        "id": "01926b10-9000-7000-8000-000000000060",
        "kind": "transfer",
        "status": "posted",
        "concept": "Devolución a Principal",
        "amount_minor": 35000,
        "currency": "EUR",
        "compensated_minor": 0,
        "net_amount_minor": 35000,
        "compensations": [],
        "occurred_at": "2026-10-13T17:00:00Z",
        "category": null,
        "notes": null,
        "source": "automation",
        "entries": [
          {
            "wallet_id": "01926b10-7000-7000-8000-000000000002",
            "wallet_name": "Gastos comunes",
            "amount_minor": -35000
          },
          {
            "wallet_id": "01926b10-7000-7000-8000-000000000001",
            "wallet_name": "Principal",
            "amount_minor": 35000
          }
        ],
        "created_at": "2026-10-13T17:00:00Z",
        "updated_at": "2026-10-13T17:00:00Z",
        "voided_at": null
      }
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Cartera no encontrada o ajena.
  - HTTP 422: Cartera sin deuda pendiente, carteras inactivas o de distinta divisa, o deuda que supera el máximo permitido por movimiento.
  - HTTP 429: Demasiadas solicitudes.

#### `POST /api/v1/flowt/wallets/{wallet}/reconcile`
Cuadra el saldo de una cartera no de efectivo registrando un movimiento de ajuste (`adjustment`) de un solo asiento contable con signo, sin alterar otras carteras.

- **Parámetros de ruta**: `wallet` (UUID de la cartera a conciliar).
- **Cuerpo JSON**:
  - `delta_minor`: entero JSON estricto obligatorio distinto de cero (`delta_minor != 0`, valor absoluto de 1 a `config('flowt.max_amount_minor')`). Valores positivos incrementan el saldo de la cartera; valores negativos lo minoran.
- **Comportamiento**:
  - Exige que la cartera exista, pertenezca a la cuenta del usuario autenticado, esté activa (`is_active = true`) y no sea una cartera de efectivo (`wallet_type != 'cash'`).
  - Bloquea pesimistamente la cartera y registra un movimiento de tipo `adjustment` (`kind = 'adjustment'`) con concepto `"Ajuste para cuadrar con el banco"`, estado `posted`, divisa de la cartera, fecha actual en UTC y `source = 'manual'`.
  - El importe de cabecera es `amount_minor = abs(delta_minor)`.
  - Registra exactamente un solo asiento en `flowt_transaction_entries` sobre la cartera con importe con signo `amount_minor = delta_minor`.
  - El movimiento resultante se puede anular con posterioridad (`POST /api/v1/flowt/transactions/{transaction}/void`) como cualquier otro, revirtiendo el efecto del ajuste sobre el saldo de la cartera de forma trazable e inmutable.
  - Audita `flowt.wallet.reconciled` con target = cartera y metadatos `{ "transaction_id": uuid }`.
- **Ejemplo de solicitud**:
  ```json
  {
    "delta_minor": -1250
  }
  ```
- **Ejemplo de respuesta HTTP 201 Created**:
  ```json
  {
    "data": {
      "id": "01926b10-9000-7000-8000-000000000070",
      "kind": "adjustment",
      "status": "posted",
      "concept": "Ajuste para cuadrar con el banco",
      "amount_minor": 1250,
      "currency": "EUR",
      "compensated_minor": 0,
      "net_amount_minor": 1250,
      "compensations": [],
      "occurred_at": "2026-10-14T10:00:00Z",
      "category": null,
      "subscription": null,
      "financial_account": null,
      "original_concept": null,
      "notes": null,
      "source": "manual",
      "entries": [
        {
          "wallet_id": "01926b10-7000-7000-8000-000000000001",
          "wallet_name": "Principal",
          "amount_minor": -1250
        }
      ],
      "created_at": "2026-10-14T10:00:00Z",
      "updated_at": "2026-10-14T10:00:00Z",
      "voided_at": null
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Cartera no encontrada o ajena (`"Cartera no encontrada."`).
  - HTTP 422: Cartera inactiva o de efectivo (`"Elige una cartera activa que no sea de efectivo."`), o `delta_minor` igual a cero, no entero o superior al límite admitido.
  - HTTP 429: Demasiadas solicitudes.

---

### Categorías (`/api/v1/flowt/categories`)

#### `GET /api/v1/flowt/categories`
Lista todas las categorías disponibles para el usuario autenticado (categorías predeterminadas del sistema y categorías propias no eliminadas), sin paginar. Ordenadas mostrando primero las del sistema y después por etiqueta alfabéticamente.

- **Parámetros de consulta (query string)**:
  - `kind`: cadena opcional (`expense` o `income`). Si se indica, devuelve las categorías de ese tipo más las configuradas para ambos (`kind = both`).
- **Respuesta HTTP 200 OK**:
  ```json
  {
    "data": [
      {
        "id": "01926b10-8000-7000-8000-000000000001",
        "code": "alimentacion",
        "label": "Alimentación",
        "kind": "expense",
        "is_system": true
      },
      {
        "id": "01926b10-8000-7000-8000-000000000012",
        "code": null,
        "label": "Cursos online",
        "kind": "expense",
        "is_system": false
      }
    ]
  }
  ```
- **Errores**: HTTP 401, HTTP 403.

#### `POST /api/v1/flowt/categories`
Crea una nueva categoría personalizada propia de la cuenta.

- **Cuerpo JSON**:
  - `label`: cadena obligatoria (1 a 50 caracteres, recortada, sin caracteres de control). Debe ser única entre las categorías propias de la cuenta, insensible a mayúsculas.
  - `kind`: cadena obligatoria (`expense`, `income` o `both`).
- **Ejemplo de solicitud**:
  ```json
  {
    "label": "Cursos online",
    "kind": "expense"
  }
  ```
- **Respuesta HTTP 201 Created**: Devuelve `{ "data": { ... } }` con la categoría creada (`code: null`, `is_system: false`).
- **Errores**:
  - HTTP 422: Etiqueta duplicada en la misma cuenta; formato de texto inválido; o superación del límite máximo de categorías propias (`config('flowt.max_custom_categories')` = 200).

#### `PATCH /api/v1/flowt/categories/{category}`
Modifica una categoría propia de la cuenta.

- **Cuerpo JSON**:
  - `label`: cadena opcional (1 a 50 caracteres).
  - `kind`: cadena opcional (`expense`, `income`, `both`). Solo se permite modificar si ningún movimiento contabilizado o anulado utiliza esta categoría; en caso contrario, responde HTTP 422.
- **Ejemplo de solicitud**:
  ```json
  {
    "label": "Formación y cursos"
  }
  ```
- **Respuesta HTTP 200 OK**: `{ "data": { ... } }` con los datos actualizados.
- **Errores**:
  - HTTP 403 Forbidden: Si se intenta modificar una categoría del sistema:
    ```json
    {
      "message": "Las categorías del sistema no se pueden modificar."
    }
    ```
  - HTTP 404: Si es una categoría inexistente o de otra cuenta.
  - HTTP 422: Etiqueta duplicada o intento de cambiar `kind` cuando existen movimientos vinculados.

#### `DELETE /api/v1/flowt/categories/{category}`
Elimina de forma lógica (`softDeletes`) una categoría propia. Los movimientos existentes que la utilicen conservan su asociación histórica y la siguen mostrando.

- **Respuesta HTTP 204 No Content**: En caso de éxito.
- **Errores**:
  - HTTP 403 Forbidden: Si se intenta eliminar una categoría del sistema:
    ```json
    {
      "message": "Las categorías del sistema no se pueden modificar."
    }
    ```
  - HTTP 404: Si no existe, es de otra cuenta o ya fue eliminada.

---

### Movimientos (`/api/v1/flowt/transactions`)

#### `GET /api/v1/flowt/transactions`
Lista paginada de movimientos de la cuenta autenticada, ordenados por `occurred_at DESC, id DESC`.

- **Parámetros de consulta (query string)**:
  - `page`: entero opcional (página actual, por defecto 1).
  - `per_page`: entero opcional (elementos por página, por defecto 25, mín. 1, máx. 500).
  - `kind`: filtro por tipo (`income`, `expense`, `transfer`, `adjustment`).
  - `status`: filtro por estado (`posted` [por defecto], `voided`, `all`).
  - `wallet_id`: UUID de cartera; filtra movimientos con al menos un asiento en dicha cartera.
  - `subscription_id`: UUID de suscripción propia no eliminada; filtra movimientos de gasto vinculados a dicha suscripción.
  - `financial_account_id`: UUID de cuenta bancaria o banco propio (o la cadena literal `none` para movimientos sin banco asignado).
  - `category_id`: UUID de categoría (o la cadena literal `none` para movimientos sin categoría).
  - `compensable_with`: UUID opcional de un ingreso o gasto propio contabilizado (`status = 'posted'`). Filtra movimientos contabilizados del tipo contrario (`kind` opuesto: ingresos si se indica un gasto, o gastos si se indica un ingreso), de la misma divisa y con importe disponible para compensar mayor que cero (`available_minor > 0`). Se combina con los demás filtros. Si el identificador no existe o no corresponde a un ingreso o gasto propio contabilizado, responde HTTP 422.
  - `from`: fecha de inicio inclusiva (`YYYY-MM-DD` en zona local del usuario).
  - `to`: fecha de fin inclusiva (`YYYY-MM-DD` en zona local del usuario).
  - `search`: subcadena para búsqueda por concepto (máx. 100 caracteres, insensible a mayúsculas, escapando `%` y `_`).
- **Respuesta HTTP 200 OK**:
  ```json
  {
    "data": [
      {
        "id": "01926b10-9000-7000-8000-000000000001",
        "kind": "expense",
        "status": "posted",
        "concept": "Compra semanal supermercado",
        "amount_minor": 4550,
        "currency": "EUR",
        "compensated_minor": 0,
        "net_amount_minor": 4550,
        "compensations": [],
        "occurred_at": "2026-10-13T14:30:00Z",
        "category": {
          "id": "01926b10-8000-7000-8000-000000000001",
          "label": "Alimentación"
        },
        "subscription": null,
        "financial_account": {
          "id": "01926b10-b000-7000-8000-000000000001",
          "name": "Cuenta Nómina"
        },
        "original_concept": null,
        "notes": null,
        "source": "manual",
        "entries": [
          {
            "wallet_id": "01926b10-7000-7000-8000-000000000001",
            "wallet_name": "Principal",
            "amount_minor": -4550
          }
        ],
        "created_at": "2026-10-13T14:30:00Z",
        "updated_at": "2026-10-13T14:30:00Z",
        "voided_at": null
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
- **Errores**: HTTP 401, HTTP 403, HTTP 422 (formatos de fecha o parámetros inválidos, o movimiento base no válido para `compensable_with`).

#### `POST /api/v1/flowt/transactions`
Contabiliza atómicamente un nuevo movimiento y sus correspondientes asientos financieros mediante la acción `PostTransaction`. Bloquea pesimistamente las carteras implicadas en orden ascendente de UUID, valida propiedad, estado activo y coherencia de divisa, inserta movimiento y asientos, y verifica el invariante contable antes del commit.

- **Reglas del cuerpo de la petición**:
  - **Campos comunes**:
    - `kind`: cadena obligatoria (`income`, `expense`, `transfer`; el tipo `adjustment` está reservado y no se admite por API pública → HTTP 422).
    - `concept`: cadena obligatoria (1 a 500 caracteres, recortada, sin caracteres de control ni saltos de línea).
    - `amount_minor`: entero estricto positivo (1 a `config('flowt.max_amount_minor')` = 1.000.000.000.000). Valores decimales o cadenas se rechazan con HTTP 422.
    - `occurred_at`: timestamp ISO 8601 con zona opcional (por defecto el instante actual; no puede superar más de 1 día en el futuro).
    - `category_id`: UUID nullable de categoría (debe ser visible para la cuenta, no estar eliminada y aplicar al tipo del movimiento según `appliesTo`). No admitido en transferencias.
    - `subscription_id`: UUID nullable de una suscripción propia no eliminada. Solo se admite en gastos (`kind = 'expense'`); si se envía en ingresos o transferencias o si pertenece a otra cuenta, responde HTTP 422 en `subscription_id` (`"Elige una suscripción propia no eliminada y úsala solo en gastos."`), tratando identificadores ajenos exactamente igual que inexistentes.
    - `financial_account_id`: UUID nullable de un banco o cuenta de procedencia propia activa (`flowt_financial_accounts`). Si se envía un banco inexistente o perteneciente a otra cuenta, responde HTTP 422 en `financial_account_id` tratándolo como no existente.
    - `notes`: texto opcional nullable (hasta 2000 caracteres).
  - **Específicos para `income` y `expense`**:
    - Se puede enviar `wallet_id` (todo el importe a una cartera) o `entries: [ { "wallet_id": uuid, "amount_minor": entero_positivo } ]` (de 1 a 20 asientos, sin repetir cartera, que suman exactamente `amount_minor`). Enviar ambos responde 422.
    - **Sin `wallet_id` ni `entries`, el movimiento se asigna automáticamente**, con las mismas reglas que la aplicación Flowt actual (`distributeIncome`, `fallbackHucha` y `expenseHucha`):
      - **Ingreso automático**: Se reparte entre las carteras activas ordinarias en un orden estricto de cuatro fases:
        1. **Aportaciones fijas**: Cada cartera con `allocation_type = 'fixed'` recibe su `fixed_allocation_minor`.
        2. **Aportaciones extra de nómina**: Cada cartera con `extra_allocation_minor > 0` recibe su aportación extra si se cumplen las condiciones de nómina y calendario:
           - **Criterio de nómina**: Se considera nómina si se envía la categoría del sistema con código `nomina` (`category_id` no nulo) o, si se omite la categoría (`category_id` nulo), si el concepto contiene como palabra completa `nomina`, `salario` o `sueldo` (expresión regular `/(?<![\p{L}\p{N}_])(?:nomina|salario|sueldo)(?![\p{L}\p{N}_])/u` sobre el texto en minúsculas y sin tildes). Categorías personalizadas u otras del sistema no activan la condición de nómina aunque el concepto incluya esos términos.
           - **Cálculo del mes**: El mes se calcula convirtiendo la fecha del movimiento (`occurred_at`, o el instante UTC actual si se omite) a la zona horaria del usuario (`UserPreference::timezone`) en formato `YYYY-MM`.
           - **Mes configurado**: El mes local (entero del 1 al 12) debe figurar en la lista `extra_allocation_months` de la cartera.
           - **Una vez por cartera y mes**: Se comprueba en `flowt_wallet_extra_applications` que no exista un registro para esa cartera, usuario y mes vinculado a un movimiento contabilizado (`status = 'posted'`). Al contabilizar el movimiento se guarda el apunte correspondiente. Si el movimiento se anula con posterioridad, la extra vuelve a quedar disponible para ese mes.
        3. **Aportaciones por porcentaje**: Cada cartera con `allocation_type = 'percentage'` recibe su porcentaje del importe total del ingreso (`allocation_basis_points`, redondeo al alza en el medio céntimo). Si la suma de porcentajes de las carteras activas supera el 100 % (10.000 puntos básicos), responde HTTP 422.
        4. **Resto**: El importe sobrante se asigna a la cartera con `allocation_type = 'remainder'`. Si no existe, a la de tipo `primary` (Principal), y en su defecto a la primera cartera activa según su orden (`sort_order`, `id`).
      - **Topes en objetivo**: Una cartera con tope en su objetivo (`cap_at_goal = true`) solo recibe hasta completar `goal_amount_minor` según su saldo actual y lo asignado en fases previas del mismo ingreso. Si una aportación fija o extra excede el margen, se acota a lo que quepa; si no cabe nada, la extra no se aplica ni se registra en `flowt_wallet_extra_applications`. Excepción: la cartera de tipo `subscriptions` recibe su aportación fija completa aunque supere el tope.
      - **Devolución automática de deuda**: En cada porción asignada a una cartera en las fases anteriores (`give()`), si la cartera tiene deuda viva con una prestamista activa de la misma divisa (`outstanding_minor > 0`), el importe asignado devuelve prioritariamente dicha deuda hasta liquidarla (`outstanding_minor`), abonándose a la prestamista y generando un apunte negativo en `flowt_wallet_debt_entries`. Solo el sobrante tras saldar la deuda incrementa el saldo de la cartera deudora. No se encadenan devoluciones (la prestamista no devuelve deudas a su vez con este abono).
      - **Gasto automático**: Sin cartera indicada, un gasto se asigna a la cartera `primary` (Principal); si no existe, a la de tipo `remainder`, y si no, a la primera cartera activa utilizable.
      - **Carteras excluidas**: Las carteras de metálico (`wallet_type = 'cash'`) y las archivadas (`is_active = false`) no participan en la asignación automática ordinaria de ingresos ni gastos (aunque una prestamista de metálico sí puede recibir la devolución automática de su deuda).
      - **Exclusión con carteras explícitas**: Si se proporciona `wallet_id` o `entries` en la petición, no se aplican aportaciones extra ni devoluciones automáticas de deuda. Responde 422 en `wallet_id` si no hay ninguna cartera utilizable para asignación automática.
    - En gastos (`expense`), los asientos se guardan con signo negativo en base de datos.
  - **Específicos para `transfer`**:
    - Requiere `from_wallet_id` y `to_wallet_id` (UUIDs distintos). Genera automáticamente dos asientos: `-amount_minor` en la cartera origen y `+amount_minor` en la cartera destino.
    - No admite `category_id`, `wallet_id` ni `entries` (responde HTTP 422 si se envían).
  - **Reglas de cartera y divisa**:
    - Todas las carteras involucradas deben pertenecer a la cuenta autenticada, estar activas (`is_active = true`), no estar eliminadas y compartir la misma divisa. La divisa del movimiento se adopta automáticamente de las carteras (el parámetro `currency` no se envía en la petición).
    - Se permite que los saldos queden en negativo en esta entrega.
- **Ejemplo de ingreso repartido (`income`)**:
  ```json
  {
    "kind": "income",
    "concept": "Nómina mensual",
    "amount_minor": 200000,
    "occurred_at": "2026-10-13T08:00:00Z",
    "category_id": "01926b10-8000-7000-8000-000000000015",
    "entries": [
      {
        "wallet_id": "01926b10-7000-7000-8000-000000000001",
        "amount_minor": 160000
      },
      {
        "wallet_id": "01926b10-7000-7000-8000-000000000002",
        "amount_minor": 40000
      }
    ]
  }
  ```
- **Ejemplo de gasto directo (`expense`)**:
  ```json
  {
    "kind": "expense",
    "concept": "Compra supermercado",
    "amount_minor": 4550,
    "wallet_id": "01926b10-7000-7000-8000-000000000001",
    "category_id": "01926b10-8000-7000-8000-000000000001"
  }
  ```
- **Ejemplo de transferencia entre carteras (`transfer`)**:
  ```json
  {
    "kind": "transfer",
    "concept": "Aportación mensual para ahorro",
    "amount_minor": 10000,
    "from_wallet_id": "01926b10-7000-7000-8000-000000000001",
    "to_wallet_id": "01926b10-7000-7000-8000-000000000002"
  }
  ```
- **Respuesta HTTP 201 Created**: Devuelve `{ "data": { ... } }` con el movimiento contabilizado, `status: "posted"` y sus asientos con signo en `entries`.
- **Errores**:
  - HTTP 422: Importe decimal; suma de asientos no coincide con `amount_minor`; carteras con distinta divisa; carteras inactivas; cartera origen y destino idénticas en transferencia; categoría que no aplica al tipo de movimiento; o identificador de cartera/categoría ajeno (tratado como no existente).

#### `GET /api/v1/flowt/transactions/{transaction}`
Consulta un movimiento individual por su UUID con el detalle de sus asientos.

- **Respuesta HTTP 200 OK**: `{ "data": { ... } }`.
- **Errores**: HTTP 404 Not Found si no existe o es de otra cuenta.

#### `PATCH /api/v1/flowt/transactions/{transaction}`
Modifica únicamente metadatos de un movimiento contabilizado. No permite alterar importes, divisas ni carteras (los asientos son inmutables). No audita.

- **Campos admitidos en el cuerpo**: `concept`, `category_id` (o `null` para desvincular), `subscription_id` (o `null` para desvincular; solo permitido en movimientos de tipo `expense` y exigiendo una suscripción propia no eliminada → HTTP 422 en caso contrario), `financial_account_id` (o `null` para desvincular; exigiendo un banco propio activo → HTTP 422 en caso contrario), `notes`, y `occurred_at`.
- **Condición**: Solo se permite si el movimiento está en estado `posted`.
- **Ejemplo de solicitud**:
  ```json
  {
    "concept": "Compra alimentación y droguería",
    "notes": "Incluye productos de limpieza"
  }
  ```
- **Respuesta HTTP 200 OK**: `{ "data": { ... } }` con los datos actualizados.
- **Errores**:
  - HTTP 404: Movimiento inexistente o ajeno.
  - HTTP 409 Conflict: Si el movimiento ya está anulado (`status = 'voided'`), impidiendo cualquier modificación posterior.
  - HTTP 422: Error de validación en campos permitidos.

#### `POST /api/v1/flowt/transactions/{transaction}/void`
Anula un movimiento contabilizado. Marca `status = 'voided'` y `voided_at = now()`. Los asientos correspondientes permanecen registrados para trazabilidad pero dejan de computar en los saldos de sus carteras.

- **Idempotencia**: Si el movimiento ya estaba anulado previamente, devuelve HTTP 200 OK inmediatamente sin modificar `voided_at` ni generar una nueva auditoría.
- **Auditoría**: Audita `flowt.transaction.voided` con `target` = movimiento y sin importes ni conceptos en los metadatos.
- **Respuesta HTTP 200 OK**: Devuelve `{ "data": { ... } }` con el movimiento en estado `voided` y su marca temporal de anulación.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404 Not Found: Si el movimiento no existe o pertenece a otra cuenta.
  - HTTP 409 Conflict:
    - Si la anulación dejaría una deuda entre carteras en negativo (`NegativeWalletDebt`):
      ```json
      {
        "message": "No se puede anular: dejaría una deuda entre carteras en negativo. Anula antes las devoluciones posteriores."
      }
      ```
    - Si la anulación restauraría una deuda con otra prestamista distinta a la actual (`ConflictingWalletDebt`):
      ```json
      {
        "message": "No se puede anular: restauraría deuda con otra prestamista. Salda primero la deuda pendiente actual."
      }
      ```
  - HTTP 429: Demasiadas solicitudes.

#### `POST /api/v1/flowt/transactions/{transaction}/correct`
Anula el movimiento original y contabiliza uno nuevo en una sola operación atómica. Si cualquiera de los dos pasos falla, el original permanece intacto.

- **Parámetros de ruta**: `transaction` (UUID del movimiento a corregir).
- **Cuerpo JSON**: Mismas reglas y campos que `POST /api/v1/flowt/transactions` (`kind`, `concept`, `amount_minor`, `wallet_id` o `entries`, `from_wallet_id`, `to_wallet_id`, `category_id`, `subscription_id`, `financial_account_id`, `occurred_at`, `notes`).
- **Comportamiento**:
  - Exige que el movimiento original pertenezca a la cuenta del usuario autenticado y se encuentre en estado contabilizado (`status = 'posted'`).
  - Bloquea pesimistamente el movimiento original (`lockForUpdate()`) y bloquea todas las carteras de la cuenta ordenadas por su UUID (`lockForUpdate()`) antes de ejecutar la anulación, garantizando un orden de bloqueo coherente con el reparto automático y evitando condiciones de carrera.
  - **Comprobaciones y conflictos (HTTP 409)**:
    - Si el movimiento original está anulado: responde HTTP 409 Conflict (`"No se puede corregir un movimiento anulado."`).
    - Si el movimiento original mantiene compensaciones activas con otros movimientos: responde HTTP 409 Conflict (`"No se puede corregir un movimiento con compensaciones activas. Elimina las compensaciones antes de corregirlo."`).
    - Si la anulación del original dejaría una deuda entre carteras en negativo o restauraría deuda con otra prestamista: responde HTTP 409 Conflict (mismas comprobaciones que `VoidTransaction`).
  - Anula el movimiento original (`VoidTransaction`), fijando `status = 'voided'` y `voided_at = now()`, deshaciendo sus posibles devoluciones de deuda o aplicaciones de aportaciones extra de nómina.
  - Contabiliza el nuevo movimiento de reemplazo (`RecordTransaction`), aplicando el reparto automático ordinario si no se indican carteras explícitas.
  - Audita `flowt.transaction.corrected` con target = nuevo movimiento y metadatos `{ "original_transaction_id": uuid, "new_transaction_id": uuid }`.
- **Ejemplo de solicitud**:
  ```json
  {
    "kind": "expense",
    "concept": "Compra semanal supermercado rectificada",
    "amount_minor": 5200,
    "wallet_id": "01926b10-7000-7000-8000-000000000001",
    "category_id": "01926b10-8000-7000-8000-000000000001",
    "financial_account_id": "01926b10-b000-7000-8000-000000000001"
  }
  ```
- **Ejemplo de respuesta HTTP 201 Created**:
  ```json
  {
    "data": {
      "id": "01926b10-9000-7000-8000-000000000080",
      "kind": "expense",
      "status": "posted",
      "concept": "Compra semanal supermercado rectificada",
      "amount_minor": 5200,
      "currency": "EUR",
      "compensated_minor": 0,
      "net_amount_minor": 5200,
      "compensations": [],
      "occurred_at": "2026-10-14T11:00:00Z",
      "category": {
        "id": "01926b10-8000-7000-8000-000000000001",
        "label": "Alimentación"
      },
      "subscription": null,
      "financial_account": {
        "id": "01926b10-b000-7000-8000-000000000001",
        "name": "Cuenta Nómina"
      },
      "original_concept": null,
      "notes": null,
      "source": "manual",
      "entries": [
        {
          "wallet_id": "01926b10-7000-7000-8000-000000000001",
          "wallet_name": "Principal",
          "amount_minor": -5200
        }
      ],
      "created_at": "2026-10-14T11:00:00Z",
      "updated_at": "2026-10-14T11:00:00Z",
      "voided_at": null
    },
    "meta": {
      "voided_transaction_id": "01926b10-9000-7000-8000-000000000001"
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Movimiento original no encontrado o ajeno (`"Movimiento no encontrado."`).
  - HTTP 409 Conflict: Movimiento original ya anulado, no contabilizado, con compensaciones activas o restricciones de deuda que impiden anularlo.
  - HTTP 422: Datos del nuevo movimiento inválidos o rechazo de negocio en el campo indicado.
  - HTTP 429: Demasiadas solicitudes.

#### `POST /api/v1/flowt/transactions/{transaction}/compensations`
Compensa un ingreso o gasto propio contabilizado con uno o varios movimientos contabilizados del tipo contrario, asociando sus importes sin alterar saldos de carteras ni generar nuevos asientos contables.

- **Parámetros de ruta**:
  - `transaction`: UUID del movimiento base (debe ser un ingreso o gasto propio en estado `posted`).
- **Cuerpo JSON**:
  - `allocations`: lista obligatoria (de 1 a 20 elementos) con las compensaciones a vincular.
    - `transaction_id`: UUID del movimiento contrario. Debe ser distinto del movimiento base, no repetirse en la lista, pertenecer a la misma cuenta, estar contabilizado (`status = 'posted'`), ser del tipo contrario (`kind = 'expense'` si la base es `income`, o `kind = 'income'` si la base es `expense`) y compartir la misma divisa.
    - `amount_minor`: entero JSON estricto mayor que cero (`amount_minor > 0`), expresado en céntimos.
- **Comportamiento y reglas de negocio**:
  - **Bloqueo atómico y ordenado**: Bloquea pesimistamente todos los movimientos implicados (`lockForUpdate()`) ordenados por identificador (`sort($ids, SORT_STRING)`), garantizando atomicidad y serializando peticiones concurrentes desde cualquiera de los dos lados de la compensación.
  - **Validación del disponible**: Cada asignación no puede superar el disponible del otro movimiento (`available_minor = amount_minor - compensated_minor`). Asimismo, la suma de todas las asignaciones no puede superar el disponible del movimiento base. La operación es atómica: todo o nada.
  - **Persistencia acumulativa**: Si ya existe una compensación entre la misma pareja en `flowt_transaction_compensations`, se suma el importe al enlace existente (`amount_minor += allocation`). En caso contrario, se inserta una nueva fila.
  - **Efecto en lecturas**: Los campos `compensated_minor` y `net_amount_minor` se recalculan en tiempo de lectura únicamente a partir de enlaces cuyos dos movimientos permanezcan contabilizados (`status = 'posted'`). Si uno de los movimientos se anula, el enlace deja de restar de su disponible automáticamente sin necesidad de borrar la fila.
  - **Auditoría**: Registra `flowt.transaction.compensated` con `target` = movimiento base, sin registrar importes ni conceptos en los metadatos.
- **Ejemplo de solicitud**:
  ```json
  {
    "allocations": [
      {
        "transaction_id": "01926b10-9000-7000-8000-000000000002",
        "amount_minor": 1500
      }
    ]
  }
  ```
- **Ejemplo de respuesta HTTP 200 OK**:
  ```json
  {
    "data": {
      "id": "01926b10-9000-7000-8000-000000000001",
      "kind": "expense",
      "status": "posted",
      "concept": "Cena de grupo",
      "amount_minor": 4500,
      "currency": "EUR",
      "compensated_minor": 1500,
      "net_amount_minor": 3000,
      "compensations": [
        {
          "transaction_id": "01926b10-9000-7000-8000-000000000002",
          "concept": "Bizum cena Carlos",
          "kind": "income",
          "amount_minor": 1500
        }
      ],
      "occurred_at": "2026-10-13T20:30:00Z",
      "category": {
        "id": "01926b10-8000-7000-8000-000000000001",
        "label": "Alimentación"
      },
      "notes": null,
      "source": "manual",
      "entries": [
        {
          "wallet_id": "01926b10-7000-7000-8000-000000000001",
          "wallet_name": "Principal",
          "amount_minor": -4500
        }
      ],
      "created_at": "2026-10-13T20:30:00Z",
      "updated_at": "2026-10-13T20:30:00Z",
      "voided_at": null
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Movimiento base no encontrado o ajeno (`"Movimiento no encontrado."`).
  - HTTP 422: Movimiento base no es ingreso o gasto contabilizado; lista vacía o de más de 20 elementos; identificadores duplicados o inválidos; movimientos del mismo tipo o distinta divisa; movimiento no contabilizado; o importe superior al disponible del movimiento base o del otro movimiento (`"El importe supera el disponible del otro movimiento."`, `"La suma supera el disponible del movimiento base."`).
  - HTTP 429: Demasiadas solicitudes.

#### `DELETE /api/v1/flowt/transactions/{transaction}/compensations/{other}`
Elimina físicamente el enlace de compensación entre dos movimientos propios. Se puede invocar indistintamente desde cualquiera de los dos lados de la relación.

- **Parámetros de ruta**:
  - `transaction`: UUID del movimiento base.
  - `other`: UUID del otro movimiento vinculado.
- **Comportamiento**:
  - Ambos movimientos deben pertenecer a la cuenta autenticada.
  - Se permite desvincular incluso si uno o ambos movimientos han sido anulados (`status = 'voided'`).
  - Bloquea pesimistamente ambos movimientos ordenados por identificador (`sort($ids, SORT_STRING)`).
  - Elimina físicamente la fila correspondiente de la tabla `flowt_transaction_compensations`.
  - Los importes compensados se liberan de inmediato, restableciendo el importe disponible de ambos movimientos sin alterar saldos ni asientos contables.
  - Audita `flowt.transaction.compensation_removed` con `target` = movimiento base (`transaction`), sin importes ni conceptos en los metadatos.
- **Respuesta HTTP 200 OK**: Devuelve `{ "data": { ... } }` con el recurso actualizado del movimiento base (`transaction`).
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Si alguno de los movimientos no existe, pertenece a otra cuenta o no existe un enlace de compensación entre ellos (`"Movimiento o compensación no encontrado."`).
  - HTTP 429: Demasiadas solicitudes.

---

### Suscripciones (`/api/v1/flowt/subscriptions`)

Endpoints para la gestión de suscripciones privadas, periodicidad de cobros y proyección en el calendario local del usuario.

#### `GET /api/v1/flowt/subscriptions`
Lista todas las suscripciones de la cuenta del usuario autenticado (sin paginar), ordenadas por `name ASC, id ASC`.

- **Parámetros de consulta (query string)**:
  - `status`: cadena opcional (`active`, `inactive`, `all`, por defecto `all`). Filtra por si la suscripción está efectivamente activa (`is_active = true` y sin baja programada efectiva hoy o antes en la zona local del usuario).
- **Comportamiento y totales**:
  - Los totales nunca mezclan divisas.
  - `meta.currency`: divisa base de la cuenta (`FlowtSettings::forUser($userId)->base_currency`).
  - `meta.monthly_total_minor`: coste mensual total de las suscripciones efectivamente activas en la divisa base. Se calcula en doceavos enteros y se redondea una sola vez al final (`intdiv(2 * sum + 12, 24)`).
  - `meta.yearly_total_minor`: coste anual total sin redondeo de las suscripciones activas en la divisa base.
  - `meta.count_active`: número total de suscripciones efectivamente activas de la cuenta en todas las divisas.
  - `meta.totals`: array con el desglose independiente por divisa (`currency`, `monthly_total_minor`, `yearly_total_minor`, `count_active`) de las suscripciones activas.
- **Ejemplo de respuesta HTTP 200 OK**:
  ```json
  {
    "data": [
      {
        "id": "01926b10-a000-7000-8000-000000000001",
        "name": "Cloud Storage Anual",
        "total_amount_minor": 12000,
        "user_amount_minor": 6000,
        "currency": "EUR",
        "frequency": "annual",
        "start_date": "2026-10-01",
        "payment_day": 1,
        "category": "software",
        "color": "#8b5cf6",
        "is_active": true,
        "cancel_effective_date": null,
        "effectively_active": true,
        "wallet_id": "01926b10-7000-7000-8000-000000000003",
        "wallet_name": "Suscripciones",
        "monthly_equivalent_minor": 500,
        "next_charge_date": "2027-10-01",
        "created_at": "2026-10-13T10:00:00Z",
        "updated_at": "2026-10-13T10:00:00Z"
      },
      {
        "id": "01926b10-a000-7000-8000-000000000002",
        "name": "Gimnasio",
        "total_amount_minor": 3500,
        "user_amount_minor": null,
        "currency": "EUR",
        "frequency": "monthly",
        "start_date": "2026-10-05",
        "payment_day": 5,
        "category": "fitness",
        "color": "#8b5cf6",
        "is_active": true,
        "cancel_effective_date": null,
        "effectively_active": true,
        "wallet_id": "01926b10-7000-7000-8000-000000000003",
        "wallet_name": "Suscripciones",
        "monthly_equivalent_minor": 3500,
        "next_charge_date": "2026-11-05",
        "created_at": "2026-10-13T10:05:00Z",
        "updated_at": "2026-10-13T10:05:00Z"
      }
    ],
    "meta": {
      "currency": "EUR",
      "monthly_total_minor": 4000,
      "yearly_total_minor": 48000,
      "count_active": 2,
      "totals": [
        {
          "currency": "EUR",
          "monthly_total_minor": 4000,
          "yearly_total_minor": 48000,
          "count_active": 2
        }
      ]
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 422: Filtro `status` inválido.

#### `POST /api/v1/flowt/subscriptions`
Crea una nueva suscripción y mantiene sincronizada su correspondiente cartera de suscripciones.

- **Cuerpo JSON**:
  - `name`: cadena obligatoria (1 a 100 caracteres).
  - `total_amount_minor`: entero JSON estricto obligatorio en unidades mínimas (0 a `config('flowt.max_amount_minor')` = 1.000.000.000.000).
  - `user_amount_minor`: entero JSON estricto nullable y opcional (0 a `total_amount_minor`). Si se omite o es `null`, se asume que el usuario abona el total.
  - `currency`: cadena opcional (`EUR`, `USD`, `GBP`; por defecto la divisa base de la cuenta en `flowt_user_settings`).
  - `frequency`: cadena obligatoria (`monthly`, `quarterly`, `semiannual`, `annual`).
  - `start_date`: fecha `YYYY-MM-DD` opcional (por defecto hoy en la zona horaria del usuario; ancla el mes del ciclo de cobro).
  - `payment_day`: entero opcional entre 1 y 31 (por defecto el día de `start_date`). En cobros se recorta al último día de los meses más cortos.
  - `category`: cadena obligatoria (`streaming`, `musica`, `software`, `gaming`, `fitness`, `noticias`, `otros`).
  - `color`: cadena hexadecimal opcional (`^#[0-9a-f]{6}$`, por defecto `#8b5cf6`).
  - `is_active`: booleano opcional (por defecto `true`).
  - `wallet_id`: UUID nullable de cartera propia, activa y de la misma divisa. Si se envía `null` o se omite, se asigna automáticamente a la cartera de suscripciones de esa divisa (`Suscripciones`).
  - `cancel_effective_date`: prohibido en la creación (`missing`).
  - `user_id`: prohibido (`missing`).
- **Comportamiento**:
  - Bloquea pesimistamente el usuario y carteras (`SyncSubscriptionsWallet::lock`).
  - Valida el límite de suscripciones de la cuenta (`config('flowt.max_subscriptions')` = 200).
  - Si `wallet_id` es nulo, localiza o crea de forma automática una cartera de tipo `subscriptions` con nombre "Suscripciones" en esa divisa.
  - Sincroniza la cartera de suscripciones de esa divisa: actualiza `fixed_allocation_minor` y `goal_amount_minor` (este último nulo si el total es 0) al total mensual de las suscripciones activas de esa divisa asignadas a ella o sin cartera específica. Nunca altera el saldo (`current_balance_minor`).
  - Audita `flowt.subscription.created` con `target` = suscripción, sin importes ni nombres en metadatos.
- **Ejemplo de solicitud**:
  ```json
  {
    "name": "Cloud Storage Anual",
    "total_amount_minor": 12000,
    "user_amount_minor": 6000,
    "currency": "EUR",
    "frequency": "annual",
    "start_date": "2026-10-01",
    "payment_day": 1,
    "category": "software",
    "color": "#8b5cf6",
    "is_active": true
  }
  ```
- **Respuesta HTTP 201 Created**: Devuelve `{ "data": { ... } }` con la suscripción creada y su cartera asignada.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 422: Datos inválidos (`user_amount_minor > total_amount_minor`; cartera inactiva o de distinta divisa; o superación del límite de suscripciones o carteras).

#### `GET /api/v1/flowt/subscriptions/upcoming`
Consulta todos los cobros proyectados dentro de la ventana de calendario local, ordenados cronológicamente.

- **Parámetros de consulta (query string)**:
  - `days`: entero opcional entre 1 y 366 (por defecto 30).
- **Comportamiento**:
  - Calcula la ventana local desde hoy hasta hoy + `days - 1` días en la zona horaria del usuario.
  - Para cada suscripción efectivamente activa hoy, proyecta cada cobro de su ciclo (`nextCharge`) que caiga en la ventana, excluyendo cobros que coincidan o superen la fecha de baja programada (`cancel_effective_date`).
  - Ordena los cobros por `date ASC, name ASC, subscription_id ASC`.
- **Ejemplo de respuesta HTTP 200 OK**:
  ```json
  {
    "data": [
      {
        "subscription_id": "01926b10-a000-7000-8000-000000000002",
        "name": "Gimnasio",
        "date": "2026-11-05",
        "user_amount_minor": 3500,
        "currency": "EUR",
        "wallet_id": "01926b10-7000-7000-8000-000000000003"
      }
    ]
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 422: Ventana `days` fuera de rango (1–366).

#### `GET /api/v1/flowt/subscriptions/{subscription}`
Consulta una suscripción individual propia por su UUID.

- **Respuesta HTTP 200 OK**: `{ "data": { ... } }`.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Suscripción no encontrada o ajena.

#### `PATCH /api/v1/flowt/subscriptions/{subscription}`
Modifica datos de una suscripción o programa/retira su baja.

- **Cuerpo JSON**: Cualquier subconjunto no vacío de `name`, `total_amount_minor`, `user_amount_minor`, `frequency`, `start_date`, `payment_day`, `category`, `color`, `is_active`, `wallet_id` y `cancel_effective_date`.
  - La divisa (`currency`) no se puede modificar una vez creada (enviar una divisa distinta responde HTTP 422).
  - `cancel_effective_date`: fecha `YYYY-MM-DD` para programar la baja a partir de ese día local, o `null` para retirar la baja programada.
- **Comportamiento**:
  - Actualiza la suscripción y valida coherencia (`user_amount_minor <= total_amount_minor`, cartera propia, activa y misma divisa).
  - Sincroniza la cartera de suscripciones de esa divisa (`SyncSubscriptionsWallet`).
  - Si `cancel_effective_date` cambia: audita `flowt.subscription.cancellation_scheduled` (si se establece fecha) o `flowt.subscription.cancellation_removed` (si se retira con `null`), sin importes ni nombres en metadatos.
- **Ejemplo de solicitud (programar baja)**:
  ```json
  {
    "cancel_effective_date": "2026-12-01"
  }
  ```
- **Respuesta HTTP 200 OK**: `{ "data": { ... } }` con los datos actualizados.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Suscripción no encontrada o ajena.
  - HTTP 422: Intento de cambio de divisa, datos inválidos o cartera no admitida.

#### `DELETE /api/v1/flowt/subscriptions/{subscription}`
Eliminación lógica (`softDeletes`) de una suscripción propia.

- **Comportamiento**:
  - Marca la suscripción como eliminada (`deleted_at = now()`), conservando los enlaces históricos en movimientos contables pasados (`flowt_transactions.subscription_id`).
  - Sincroniza la cartera de suscripciones de su divisa.
  - Audita `flowt.subscription.deleted` con `target` = suscripción.
- **Respuesta HTTP 204 No Content**.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Suscripción no encontrada, ajena o ya eliminada.

---

### Bancos (`/api/v1/flowt/banks`)

Endpoints para gestionar las cuentas bancarias o entidades de procedencia de los movimientos, registrar saldos de referencia (anclas) y consultar estimaciones derivadas frente a las carteras.

#### Reglas de negocio del saldo estimado y bancos

- **Cálculo del saldo estimado (`BankBalances`)**:
  - `saldo estimado = saldo de referencia (ancla) + ingresos − gastos contabilizados de ese banco y de su misma divisa posteriores al ancla`
  - Solo computan movimientos con estado contabilizado (`status = 'posted'`), asociados a ese banco (`financial_account_id`), con la misma divisa del banco (`t.currency = b.currency`) y cuya fecha sea estrictamente posterior al instante del ancla (`occurred_at > anchored_at`).
  - **Exclusiones**: No cuentan transferencias (`transfer`), ajustes (`adjustment`), movimientos anulados (`status = 'voided'`), ni ingresos que tengan algún asiento en una cartera de efectivo (`wallet_type = 'cash'`).
  - Si el banco no dispone de un saldo de referencia registrado (`anchored_at = null`), su saldo estimado (`estimated_balance_minor`) es `null` y el contador de movimientos posteriores (`movements_since_anchor`) es `0`.
- **Unicidad de nombres**: Los nombres deben ser únicos entre los bancos activos (`is_active = true`) de la cuenta, evaluándose sin distinguir mayúsculas, minúsculas, espacios redundantes ni acentos/tildes.
- **Límite de bancos**: Máximo de 50 bancos activos por cuenta (`config('flowt.max_banks', 50)`).
- **Totales y conciliación en `meta`**:
  - Los totales de `meta` comparan exclusivamente bancos y carteras de la divisa base de la cuenta (`FlowtSettings::forUser()->base_currency`).
  - `total_estimated_minor`: suma de los saldos estimados de los bancos activos de la divisa base (los bancos sin ancla aportan 0).
  - `missing_anchor_count`: número de bancos activos de la divisa base que carecen de ancla fijada.
  - `wallets_total_minor`: suma de los saldos de todas las carteras activas de la divisa base que no sean de efectivo (`wallet_type != 'cash'`).
  - `difference_minor`: diferencia entre el total estimado de bancos y el total de carteras (`total_estimated_minor - wallets_total_minor`). Si `missing_anchor_count > 0`, se devuelve `null` al no disponer de una estimación completa.

#### `GET /api/v1/flowt/banks`
Lista todos los bancos propios activos de la cuenta autenticada, ordenados por `name ASC, id ASC`, calculando para cada uno su saldo estimado y devolviendo en `meta` la comparación de saldos en la divisa base.

- **Respuesta HTTP 200 OK**:
  ```json
  {
    "data": [
      {
        "id": "01926b10-b000-7000-8000-000000000001",
        "name": "Cuenta Nómina",
        "catalog_key": "es_bbva",
        "currency": "EUR",
        "is_active": true,
        "anchor_balance_minor": 150000,
        "anchored_at": "2026-10-14T08:00:00Z",
        "last_offset_minor": 0,
        "estimated_balance_minor": 145450,
        "movements_since_anchor": 1,
        "created_at": "2026-10-14T08:00:00Z",
        "updated_at": "2026-10-14T08:00:00Z"
      }
    ],
    "meta": {
      "total_estimated_minor": 145450,
      "missing_anchor_count": 0,
      "wallets_total_minor": 145450,
      "difference_minor": 0
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 429: Demasiadas solicitudes.

#### `POST /api/v1/flowt/banks`
Crea una nueva cuenta bancaria o entidad propia activa.

- **Cuerpo JSON**:
  - `name`: cadena obligatoria (1 a 40 caracteres, espacios recortados y colapsados; único entre bancos activos sin distinguir acentos ni mayúsculas).
  - `catalog_key`: cadena opcional nullable (1 a 80 caracteres, patrón `^[a-z0-9_-]{1,80}$`).
  - `currency`: código ISO 4217 de 3 letras opcional (por defecto la divisa base de la cuenta en `flowt_user_settings`).
- **Comportamiento**:
  - Bloquea pesimistamente el usuario y bancos para validar el límite de 50 bancos activos y la regla de unicidad de nombre.
  - Audita `flowt.bank.created` con target = banco.
- **Ejemplo de solicitud**:
  ```json
  {
    "name": "Cuenta Nómina",
    "catalog_key": "es_bbva",
    "currency": "EUR"
  }
  ```
- **Respuesta HTTP 201 Created**: Devuelve `{ "data": { ... } }` con el banco creado, `anchor_balance_minor: null`, `anchored_at: null`, `last_offset_minor: null`, `estimated_balance_minor: null` y `movements_since_anchor: 0`.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 422: Nombre duplicado (`"Ya existe un banco activo con este nombre."`), formato de clave de catálogo inválido, divisa no permitida o límite de 50 bancos alcanzado (`"Se ha alcanzado el límite de 50 bancos."`).
  - HTTP 429: Demasiadas solicitudes.

#### `PATCH /api/v1/flowt/banks/{bank}`
Modifica el nombre de un banco propio activo.

- **Parámetros de ruta**: `bank` (UUID del banco).
- **Cuerpo JSON**:
  - `name`: cadena obligatoria (1 a 40 caracteres, único entre bancos activos sin distinguir acentos ni mayúsculas).
- **Comportamiento**:
  - Bloquea pesimistamente el usuario y bancos para validar la unicidad del nuevo nombre.
  - Audita `flowt.bank.updated` con target = banco.
- **Ejemplo de solicitud**:
  ```json
  {
    "name": "Cuenta Principal BBVA"
  }
  ```
- **Respuesta HTTP 200 OK**: `{ "data": { ... } }` con el banco actualizado.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Banco no encontrado o ajeno (`"Banco no encontrado."`).
  - HTTP 422: Nombre inválido o duplicado (`"Ya existe un banco activo con este nombre."`).
  - HTTP 429: Demasiadas solicitudes.

#### `DELETE /api/v1/flowt/banks/{bank}`
Elimina de forma lógica un banco propio desactivándolo (`is_active = false`, `deleted_at = now()`).

- **Parámetros de ruta**: `bank` (UUID del banco).
- **Comportamiento**:
  - Marca `is_active = false` y ejecuta borrado lógico (`softDeletes`).
  - Los movimientos existentes vinculados al banco conservan su clave foránea `financial_account_id` para trazabilidad e histórico.
  - Audita `flowt.bank.deleted` con target = banco.
- **Respuesta HTTP 204 No Content**.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Banco no encontrado o ajeno (`"Banco no encontrado."`).
  - HTTP 429: Demasiadas solicitudes.

#### `PUT /api/v1/flowt/banks/{bank}/anchor`
Establece o actualiza el saldo de referencia (ancla) del banco y su desfase en el instante actual.

- **Parámetros de ruta**: `bank` (UUID del banco).
- **Cuerpo JSON**:
  - `balance_minor`: entero JSON estricto obligatorio de 64 bits en unidades mínimas (-100.000.000 a 10.000.000.000 céntimos).
  - `offset_minor`: entero JSON estricto opcional nullable de 64 bits (por defecto `null`).
- **Comportamiento**:
  - Actualiza `anchor_balance_minor = balance_minor`, `last_offset_minor = offset_minor` y fija `anchored_at = now()->utc()->startOfSecond()`.
  - Recalcula el saldo estimado a partir del nuevo ancla (`estimated_balance_minor = anchor_balance_minor` y `movements_since_anchor = 0`).
  - Audita `flowt.bank.anchored` con target = banco.
- **Ejemplo de solicitud**:
  ```json
  {
    "balance_minor": 150000,
    "offset_minor": 0
  }
  ```
- **Respuesta HTTP 200 OK**: `{ "data": { ... } }` con el banco actualizado y su saldo estimado.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Banco no encontrado o ajeno (`"Banco no encontrado."`).
  - HTTP 422: Saldo o desfase fuera de rango o no enteros.
  - HTTP 429: Demasiadas solicitudes.

---

### Ajustes y PIN (`/api/v1/flowt/settings`)

Endpoints para configurar los parámetros personales de Flowt y gestionar el PIN de privacidad de la interfaz.

#### `GET /api/v1/flowt/settings`
Consulta los ajustes de Flowt y el estado del PIN de privacidad de la cuenta autenticada.

- **Comportamiento**:
  - Devuelve los ajustes registrados en `flowt_user_settings` o los valores por defecto si aún no han sido guardados (`base_currency: 'EUR'`, `period_start: 1`, `weekly_hours: null`, `small_purchase_threshold_minor: 1000`, `highlighted_figure: null`, `has_pin: false`, `pin_locked_until: null`).
  - El hash del PIN nunca se expone en la respuesta.
- **Ejemplo de respuesta HTTP 200 OK**:
  ```json
  {
    "data": {
      "base_currency": "EUR",
      "period_start": 1,
      "weekly_hours": 40,
      "small_purchase_threshold_minor": 1000,
      "highlighted_figure": "Ahorro anual",
      "has_pin": false,
      "pin_locked_until": null
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.

#### `PUT /api/v1/flowt/settings`
Actualiza uno o varios ajustes propios de Flowt de la cuenta autenticada.

- **Cuerpo JSON**: Cualquier subconjunto no vacío de:
  - `base_currency`: cadena ISO 4217 de 3 letras admitida (`EUR`, `USD`, `GBP`).
  - `period_start`: cadena `"payroll"` o entero del 1 al 28.
  - `weekly_hours`: entero nullable entre 1 y 80, o `null`.
  - `small_purchase_threshold_minor`: entero entre 100 y 10000 (1,00 a 100,00 unidades de la divisa).
  - `highlighted_figure`: cadena nullable de 1 a 128 caracteres sin caracteres de control, o `null`.
- **Ejemplo de solicitud**:
  ```json
  {
    "period_start": 5,
    "weekly_hours": 38,
    "small_purchase_threshold_minor": 1500,
    "highlighted_figure": "Ahorro anual"
  }
  ```
- **Respuesta HTTP 200 OK**: `{ "data": { ... } }` con los ajustes actualizados.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 422: Cuerpo vacío o valores fuera de rango permitido.

#### `PUT /api/v1/flowt/settings/pin`
Establece o cambia el PIN de privacidad de la interfaz.

- **Middleware**: `throttle:sensitive` (6 peticiones por minuto por cuenta).
- **Cuerpo JSON**:
  - `pin`: cadena numérica obligatoria de 4 a 8 dígitos (`^[0-9]{4,8}$`).
  - `current_pin`: cadena numérica de 4 a 8 dígitos. Obligatoria si la cuenta ya tiene un PIN configurado (`has_pin = true`); opcional en el alta inicial.
- **Comportamiento**:
  - Si la cuenta ya tiene PIN, exige verificar `current_pin`. Cada intento fallido incrementa el contador de fallos. Al acumular 5 fallos consecutivos (contador compartido con verificar y quitar), bloquea el PIN durante 5 minutos (`pin_locked_until = now() + 5 min`), audita `flowt.settings.pin_locked` y responde HTTP 423 Locked. Si falla sin alcanzar 5, responde HTTP 422.
  - Si está bloqueado (`pin_locked_until` en el futuro), responde HTTP 423.
  - Si es correcto (o primer PIN): guarda `privacy_pin_hash = Hash::make($pin)`, pone a cero los intentos fallidos y el bloqueo, y audita `flowt.settings.pin_set`.
- **Ejemplo de solicitud**:
  ```json
  {
    "pin": "1234"
  }
  ```
- **Respuesta HTTP 204 No Content**.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 422: Formato inválido o `current_pin` incorrecto (`{"errors": {"pin": ["El PIN no es correcto."]}}`).
  - HTTP 423: PIN temporalmente bloqueado (`"PIN bloqueado temporalmente. Inténtalo más tarde."`).
  - HTTP 429: Límite de peticiones excedido (`throttle:sensitive`).

#### `DELETE /api/v1/flowt/settings/pin`
Elimina el PIN de privacidad configurado en la cuenta.

- **Middleware**: `throttle:sensitive` (6 peticiones por minuto por cuenta).
- **Cuerpo JSON**:
  - `current_pin`: cadena numérica obligatoria de 4 a 8 dígitos (`^[0-9]{4,8}$`).
- **Comportamiento**:
  - Exige verificar `current_pin` bajo la misma política de bloqueo por 5 fallos (HTTP 423).
  - Si es correcto, elimina el PIN (`privacy_pin_hash = null`, `pin_locked_until = null`, `failed_pin_attempts = 0`).
  - Audita `flowt.settings.pin_removed`.
- **Ejemplo de solicitud**:
  ```json
  {
    "current_pin": "1234"
  }
  ```
- **Respuesta HTTP 204 No Content**.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 409: No hay un PIN configurado.
  - HTTP 422: `current_pin` incorrecto.
  - HTTP 423: PIN temporalmente bloqueado.
  - HTTP 429: Límite de peticiones excedido.

#### `POST /api/v1/flowt/settings/pin/verify`
Verifica si el PIN introducido coincide con el configurado en la cuenta.

- **Middleware**: `throttle:sensitive` (6 peticiones por minuto por cuenta).
- **Cuerpo JSON**:
  - `pin`: cadena numérica obligatoria de 4 a 8 dígitos (`^[0-9]{4,8}$`).
- **Comportamiento**:
  - Si la cuenta no tiene PIN configurado (`has_pin = false`), responde HTTP 409 Conflict (`"No hay un PIN configurado."`).
  - Si el PIN está temporalmente bloqueado (`pin_locked_until` futuro), responde HTTP 423 Locked (`"PIN bloqueado temporalmente. Inténtalo más tarde."`).
  - Si es incorrecto, incrementa `failed_pin_attempts`. Si llega a 5 fallos, fija `pin_locked_until` a 5 minutos en el futuro, resetea el contador, audita `flowt.settings.pin_locked` y responde HTTP 423. Si falla sin llegar a 5, responde HTTP 422 (`{"errors": {"pin": ["El PIN no es correcto."]}}`).
  - Si coincide, resetea `failed_pin_attempts = 0` y `pin_locked_until = null` y responde HTTP 200 OK.
- **Ejemplo de solicitud**:
  ```json
  {
    "pin": "1234"
  }
  ```
- **Ejemplo de respuesta HTTP 200 OK**:
  ```json
  {
    "data": {
      "valid": true
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 409: No hay un PIN configurado.
  - HTTP 422: PIN incorrecto.
  - HTTP 423: PIN temporalmente bloqueado.
  - HTTP 429: Límite de peticiones excedido.

---

## Recorrido manual de la Fase 7.1 desde la consola de pruebas

Todo se hace en `http://localhost:8000/console` con una cuenta que tenga Flowt concedido. En la consola los importes se escriben en formato normal (`1.500,00`, `42,35` o `200`); ella los convierte a céntimos antes de llamar a la API.

1. **Activar Flowt.** En **Mis aplicaciones**, activar Flowt si no lo está. Sin Flowt activado, las vistas de Flowt muestran un aviso y la API responde 403.
2. **Carteras.** En **Flowt · Carteras**, crear "Principal" (tipo Principal, aportación Resto) y "Ahorro" (tipo Normal, aportación Porcentaje `12,5`, objetivo `1.000,00` con tope). Intentar crear una segunda cartera de tipo Principal: se rechaza con el error en el campo del tipo.
3. **Categoría propia.** En el bloque "Categorías" de la misma vista, crear "Mascotas" de tipo Gasto. Aparece bajo las propias; las 18 del sistema no se pueden cambiar.
4. **Ingreso automático.** En **Flowt · Movimientos**, tipo Ingreso, importe `1.500,00` y la cartera en "Automático": con las carteras del paso 2, Ahorro recibe `187,50` (12,5 %) y Principal el resto, `1.312,50`. Anularlo antes de seguir para que los saldos de los pasos siguientes coincidan.
4b. **Ingreso repartido a mano.** Tipo Ingreso, concepto "Nómina", importe `1.500,00`, categoría Nómina, marcar el reparto entre varias carteras y asignar `1.000,00` a Principal y `500,00` a Ahorro. Si el reparto no suma el total, la consola indica cuánto falta y no envía.
5. **Gasto.** Tipo Gasto, concepto "Veterinario", importe `42,35`, categoría Mascotas, cartera Principal.
6. **Transferencia.** Tipo Transferencia, importe `200`, de Principal a Ahorro.
7. **Saldos.** En **Flowt · Carteras**: Principal `757,65 €`, Ahorro `700,00 €`, total `1.457,65 €`.
8. **Anular.** En **Flowt · Movimientos**, anular el gasto. Principal vuelve a `800,00 €`. El movimiento no desaparece: se ve con el filtro de estado en Anulados o Todos, y queda `flowt.transaction.voided` en **Admin · Auditoría** (sin importes).
9. **Eliminar y archivar.** Eliminar "Ahorro" responde que tiene movimientos y no se puede eliminar. Archivarla la quita de la lista de activas y de los selectores de movimientos, conservando su saldo y su historia (casilla "Mostrar archivadas").
10. **Aislamiento.** Iniciar sesión con otra cuenta con Flowt: no ve ninguna de estas carteras ni movimientos.

## Recorrido manual de la Fase 7.4 desde la consola de pruebas

Para verificar de forma interactiva en la consola de pruebas (`http://localhost:8000/console`) los flujos de suscripciones, ajustes propios de Flowt y PIN de privacidad con una cuenta que tenga Flowt activado:

1. **Crear una suscripción compartida anual**:
   - Navegar a la vista **Flowt · Suscripciones**.
   - En el formulario "Nueva suscripción", rellenar:
     - Nombre: `Cloud Storage Anual`.
     - Importe total: `120,00`.
     - Marcar la casilla "Es compartida" y en "Tu parte": `60,00`.
     - Frecuencia: seleccionar `Anual`.
     - Categoría: seleccionar `Software`.
     - Cartera: dejar en `Automática (cartera de suscripciones)`.
     - Pulsar "Guardar suscripción".
   - **Resultado esperado**: Notificación de éxito HTTP 201 Created. La suscripción aparece en la tabla con frecuencia Anual, total `120,00 €`, tu parte `60,00 €` y coste mensual equivalente de `5,00 €` (`60,00 € / 12`).

2. **Crear una suscripción mensual completa**:
   - En el mismo formulario "Nueva suscripción", rellenar:
     - Nombre: `Gimnasio`.
     - Importe total: `35,00`.
     - Dejar desmarcada la casilla de compartida.
     - Frecuencia: seleccionar `Mensual`.
     - Categoría: seleccionar `Fitness`.
     - Cartera: dejar en `Automática (cartera de suscripciones)`.
     - Pulsar "Guardar suscripción".
   - **Resultado esperado**: Notificación de éxito HTTP 201 Created. La suscripción se añade a la tabla con coste mensual de `35,00 €`.

3. **Ver totales y la cartera "Suscripciones"**:
   - En las tarjetas de resumen superiores de **Flowt · Suscripciones**, comprobar los totales de la divisa base (EUR):
     - Total mensual: `40,00 €` (`5,00 € + 35,00 €`).
     - Total anual: `480,00 €` (`60,00 € + 420,00 €`).
     - Activas: `2`.
   - Navegar a la vista **Flowt · Carteras**:
     - Se ha generado automáticamente la cartera "Suscripciones" con divisa EUR y tipo `Suscripciones`.
     - Su aportación fija (`fixed_allocation_minor`) se ha ajustado sola a `40,00 €` y su objetivo (`goal_amount_minor`) a `40,00 €`.
     - Su saldo permanece intacto en `0,00 €`.

4. **Programar y quitar una baja**:
   - Volver a **Flowt · Suscripciones**.
   - En la fila de "Gimnasio", pulsar el botón "Programar baja".
   - En el modal, seleccionar una fecha futura (por ejemplo, el primer día del mes siguiente) y pulsar "Programar baja".
   - **Resultado esperado**: Notificación de éxito. La insignia de estado de "Gimnasio" pasa de "Activa" a "Baja el YYYY-MM-DD". La acción de la fila cambia a "Quitar baja".
   - Pulsar "Quitar baja" en esa misma fila y confirmar en el diálogo del navegador.
   - **Resultado esperado**: Notificación de éxito. La suscripción recupera el estado "Activa" y el botón vuelve a ser "Programar baja".

5. **Consultar próximos cobros**:
   - En la sección "Próximos cobros" de la misma vista, pulsar sobre los botones de ventana temporal (`30 días`, `60 días`, `90 días`, `365 días`).
   - **Resultado esperado**: La tabla se actualiza mostrando las fechas locales de cobro proyectadas en ese intervalo, el nombre de la suscripción y el importe a pagar por el usuario (`user_amount_minor`).

6. **Guardar ajustes de Flowt**:
   - Navegar a la vista **Flowt · Ajustes**.
   - En el formulario "Ajustes de la cuenta":
     - Divisa base: `EUR`.
     - Inicio de periodo: seleccionar `Día fijo` e indicar `5`.
     - Horas semanales: `40`.
     - Umbral de compra pequeña: `15,00`.
     - Cifra destacada: `Ahorro anual`.
     - Pulsar "Guardar ajustes".
   - **Resultado esperado**: Notificación de éxito HTTP 200 OK ("Ajustes guardados correctamente"). Al recargar la vista, los campos reflejan los nuevos valores persistidos.

7. **Establecer, probar, bloquear (5 fallos) y quitar el PIN**:
   - En la sección "PIN de privacidad", comprobar que la insignia indica "No establecido".
   - En el formulario "Establecer PIN", escribir un PIN de 4 dígitos: `1234`. Pulsar "Guardar PIN".
   - **Resultado esperado**: Notificación de éxito HTTP 204 No Content. La insignia cambia a "Configurado" (verde), el título pasa a "Cambiar PIN" (solicitando ahora el PIN actual) y se muestran las tarjetas "Probar PIN" y "Eliminar PIN".
   - En "Probar PIN", teclear `1234` y pulsar "Verificar PIN":
     - **Resultado esperado**: Mensaje en verde: "El PIN es correcto." (HTTP 200 OK).
   - En "Probar PIN", teclear `0000` (erróneo) y pulsar "Verificar PIN":
     - **Resultado esperado**: Mensaje en rojo indicando que el PIN no es correcto (HTTP 422).
   - Repetir la introducción de un PIN erróneo 4 veces más consecutivas (total de 5 fallos seguidos):
     - **Resultado esperado**: Al quinto fallo, la API responde HTTP 423 Locked. La insignia de estado cambia a "Bloqueado" (rojo) y se muestra la fecha y hora de desbloqueo (5 minutos después). Cualquier intento de verificación, cambio o eliminación durante ese periodo es rechazado de inmediato con HTTP 423.
   - En "Eliminar PIN", introducir el PIN actual `1234` y pulsar "Eliminar PIN", confirmando en el diálogo del navegador:
     - **Resultado esperado**: Notificación de éxito HTTP 204 No Content. El PIN queda eliminado, la insignia vuelve a "No establecido" y desaparecen las tarjetas de prueba y eliminación.


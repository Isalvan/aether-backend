# Contrato de API

## Disponible en el código

### Servicios y salud
- `GET /api/v1/health`: registrado en `PlatformServiceProvider`. Devuelve estado general (`ok`), timestamp y estado de conectividad con `database`, `redis` y `rabbitmq` (HTTP 200 o 503). No equivale a una prueba completa de consumo del broker.
- `GET /up`: comprobación de salud nativa de Laravel.
- `/api/documentation`: Swagger UI interactivo generado por L5 Swagger. Expone la documentación interactiva y permite probar los endpoints de salud y autenticación. Junto con `/docs` (el JSON de OpenAPI) solo se sirve con `AETHER_API_DOCS=true`; por defecto está activo fuera de producción y en producción responde 404.
- `/`: vista inicial del framework.
- `GET /sanctum/csrf-cookie`: cookie CSRF para clientes de primera parte; no autentica por sí sola.

### Flujo de autenticación de primera parte (`routes/api.php`)
- `POST /api/v1/auth/register`: recibe `name`, `email`, `password` (no puede contener el byte nulo `\0`) e `invitation_token`. Exige invitación válida no expirada, crea la cuenta con estado `active` y rol `user` (ignorando roles enviados por cliente), consume la invitación de forma atómica y establece sesión de primera parte (HTTP 201). Si la invitación es inválida o el correo entra en conflicto con otra cuenta, devuelve el mismo HTTP 422 en `invitation_token`.
- `POST /api/v1/auth/login`: recibe `email` y `password`. Autentica cuentas en estado `active`, rota la sesión, actualiza `last_login_at` y devuelve la identidad mínima (HTTP 200). Rechaza credenciales inválidas y cuentas inactivas con error genérico (HTTP 422). Además del límite de 10 peticiones por minuto e IP, tras 10 contraseñas fallidas para un mismo correo en 15 minutos responde HTTP 429 con `Retry-After` desde cualquier IP; un inicio de sesión correcto pone el contador a cero.
- `GET /api/v1/auth/me`: requiere sesión activa de Sanctum (`auth:sanctum`). Devuelve el usuario autenticado (`id`, `name`, `email`, `status`, `role`, `has_password`, `google_linked`). Solicitudes anónimas o con cuenta inactiva devuelven HTTP 401.
- `POST /api/v1/auth/logout`: requiere sesión autenticada. Cierra la sesión web, la invalida y regenera el token CSRF (HTTP 204).

Las rutas de autenticación aplican middleware `web` y validación estricta. `register` y `login` comparten un límite de 10 peticiones por minuto por IP (`throttle:auth`). `me` y `logout` usan un límite aparte de 120 por minuto por cuenta (`throttle:session`). Un inicio de sesión o registro correcto descarta cualquier confirmación previa de reautenticación con Google.

### Google

Endpoints para el flujo de autenticación federada con Google OAuth y gestión de identidades vinculadas (`routes/auth/google.php` y `routes/account/identities.php`).

#### Endpoints de flujo OAuth (`/api/v1/auth/google`)

Aplican middleware `web` y `throttle:auth`.

- `POST /api/v1/auth/google/invitation`: prepara el registro federado guardando el token de invitación en la sesión del servidor para el posterior redireccionamiento a Google.
  - Middleware: `web` y `throttle:auth`.
  - Cuerpo JSON:
    - `invitation_token`: cadena obligatoria (token de invitación en claro de 64 caracteres).
  - Comportamiento:
    - Guarda el token en la sesión del servidor para el siguiente registro con Google (`intent=register`).
    - No revela si la invitación es válida ni comprueba su vigencia en este paso (prevención de enumeración de invitaciones). La validación formal y el consumo atómico se realizan en el callback de Google.
  - Respuesta: HTTP 204 No Content.
  - Errores: HTTP 419 (CSRF), HTTP 422 (error de validación en el cuerpo), HTTP 429 (límite de peticiones).

- `GET /api/v1/auth/google/redirect`: inicia el flujo OAuth guardando la intención en la sesión y redirigiendo a la pantalla de consentimiento de Google.
  - Parámetros de consulta (query string):
    - `intent`: cadena opcional (`login` [por defecto], `register`, `link`, `reauth`).
    - `return`: URL de vuelta opcional. Solo se usa si coincide, salvo la barra final, con una de `AETHER_GOOGLE_RETURN_URLS` (`config('platform.auth.google_return_urls')`) o con la `frontend_url` de una aplicación del catálogo no desactivada; si no, se ignora y se vuelve a `google_return_url`. Así cada frontend (consola, Flowt, Zenith) recibe su propio retorno sin abrir una redirección arbitraria.
    - Ya no acepta `invitation_token` en la consulta; si se envía dicho parámetro en la query string, responde HTTP 422 Unprocessable Entity.
  - Comportamiento:
    - Si Google no está configurado (`client_id` vacío o no definido), redirige inmediatamente a `config('platform.auth.google_return_url')` con `?google=error&code=not_configured` sin llamar al proveedor.
    - Si `intent=link` o `intent=reauth`: exige una sesión activa de un usuario autenticado. Sin sesión, redirige a la URL de retorno con `?google=error&code=unauthenticated`.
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
        - Identidad no vinculada y existe una invitación pendiente (no aceptada, no revocada, no caducada) para el correo verificado de Google, sin cuenta no eliminada con ese correo: crea la cuenta como en `intent=register` sin necesidad de token, acepta esa invitación, concede y activa sus aplicaciones y redirige con `?google=ok&action=registered`. Así el administrador solo tiene que invitar el correo (desde 2026-12-22).
        - Identidad no vinculada sin invitación pendiente: redirige con `?google=error&code=not_allowed` (mismo código genérico que el caso anterior: no permite saber si existe una cuenta con ese correo). **Nunca se vincula automáticamente por coincidencia de correo** a una cuenta existente.
      - `intent=register`:
        - Exige invitación válida y no expirada para el correo de Google (misma validación que el registro con contraseña).
        - Si es válida y el correo no está en uso por una cuenta no eliminada: crea la cuenta con estado `active`, rol `user`, sin contraseña (`password = null`), `email_verified_at` fijado, crea la identidad en `user_identities` y consume la invitación en una sola transacción atómica; inicia sesión (rota sesión, guarda `session_version` y `last_login_at`), audita `identity.user.registered_with_google` (actor y objetivo = usuario, sin correo ni `sub` en metadatos) y redirige con `?google=ok&action=registered`.
        - Si la invitación no es válida, ha expirado, ya fue consumida o el correo ya pertenece a una cuenta no eliminada: redirige con `?google=error&code=not_allowed`.
        - Al aceptar cualquier invitación (contraseña o Google) se conceden y activan las aplicaciones guardadas en ella (`applications`).
      - `intent=link`:
        - Con sesión iniciada: vincula la identidad a la cuenta actual registrando `linked_at` y `provider_email`, audita `identity.google.linked` (actor y objetivo = usuario, sin correo ni `sub` en metadatos) y redirige con `?google=ok&action=linked`. No exige que los correos coincidan.
        - Si la identidad de Google ya pertenece a otra cuenta o la cuenta actual ya tiene otra identidad de Google vinculada: redirige con `?google=error&code=already_linked`.
      - `intent=reauth`:
        - Con sesión iniciada, comprueba que el `sub` de Google es la identidad vinculada a la cuenta de la sesión. Guarda el identificador de esa cuenta y la hora de la confirmación en sesión, audita `identity.google.reauthenticated` y redirige con `?google=ok&action=reauthenticated`.
        - La cuenta confirmada puede omitir `current_pin` en `DELETE /api/v1/flowt/settings/pin` una sola vez durante los 5 minutos siguientes para restablecer un PIN olvidado.
        - Si la cuenta de Google no es la vinculada (o no hay ninguna vinculada): redirige con `?google=error&code=reauth_mismatch`.
    - Siempre termina en una redirección (HTTP 302) a `config('platform.auth.google_return_url')` (por defecto `/console`), o a la URL permitida pedida con `return`, añadiendo los parámetros en query string. **Nunca devuelve datos del usuario ni tokens en la URL.**
  - Respuesta: HTTP 302 Found.
  - Errores: HTTP 429.

- `POST /api/v1/auth/google/id-token`: acceso con Google desde las apps nativas (Google no permite su pantalla de acceso dentro de un WebView; la app pide un ID token al sistema con Credential Manager).
  - Cuerpo JSON: `id_token` (obligatorio, hasta 4096 caracteres) e `intent` (`login` [por defecto] o `reauth`).
  - Comprueba el token en `https://oauth2.googleapis.com/tokeninfo` (firma, caducidad y emisor) y exige que `aud` sea `GOOGLE_CLIENT_ID` o uno de `GOOGLE_ID_TOKEN_AUDIENCES` (p. ej. el cliente web del proyecto de Firebase con el que firma la app Android de Flowt).
  - `intent=login`: mismas reglas que el callback con `login` (identidad vinculada a una cuenta activa; nunca por coincidencia de correo). Rota la sesión y responde `200 {"action":"login"}`.
  - `intent=reauth` exige sesión y un token emitido hace como máximo 5 minutos (`iat`). El token se admite una sola vez para reautenticación. Un token antiguo, sin un `iat` válido o reutilizado devuelve `422` con `code=provider_error`. Si la identidad de Google corresponde a la cuenta de la sesión, habilita la misma operación que la reautenticación por redirección (5 minutos, un uso) y responde `200 {"action":"reauthenticated"}`.
  - Errores: `{"message", "code"}` con 422 (`provider_error`, `email_not_verified`, `not_allowed`, `reauth_mismatch`), 401 (`unauthenticated`, reauth sin sesión), 503 (`not_configured`), además de 419 y 429.

#### Tabla de valores de retorno de Google callback

La redirección final desde el callback siempre apunta a `config('platform.auth.google_return_url')` añadiendo uno de los siguientes conjuntos de parámetros en la query string:

| Tipo | Parámetro y valor | Significado |
| --- | --- | --- |
| Éxito | `?google=ok&action=login` | Inicio de sesión exitoso con una identidad de Google vinculada a una cuenta activa. |
| Éxito | `?google=ok&action=registered` | Registro exitoso de una nueva cuenta mediante Google consumiendo una invitación válida. |
| Éxito | `?google=ok&action=linked` | Vinculación exitosa de la identidad de Google a la cuenta del usuario autenticado. |
| Éxito | `?google=ok&action=reauthenticated` | El titular de la sesión ha vuelto a entrar con su Google vinculado (`intent=reauth`). |
| Error | `?google=error&code=not_configured` | Google OAuth no está configurado en el servidor (`GOOGLE_CLIENT_ID` vacío o ausente). |
| Error | `?google=error&code=unauthenticated` | Se intentó vincular Google (`intent=link`) sin una sesión activa previa. |
| Error | `?google=error&code=email_not_verified` | El correo devuelto por Google no está marcado como verificado (`email_verified = false`). |
| Error | `?google=error&code=not_allowed` | Acceso o registro no permitido (código uniforme contra enumeración): en `login`, identidad no vinculada o cuenta asociada no activa; en `register`, invitación no válida o correo ya en uso. |
| Error | `?google=error&code=already_linked` | En `intent=link`, la identidad de Google ya pertenece a otra cuenta o la cuenta actual ya tiene una identidad de Google vinculada. |
| Error | `?google=error&code=reauth_mismatch` | En `intent=reauth`, la cuenta de Google no es la vinculada a la cuenta de la sesión. |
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

### Acceso de una cuenta para aplicaciones con servidor propio

- `GET /api/v1/applications/{key}/access/{userId}` responde `{ "access": true|false }`, sin sesión ni cookies. Lo llama el servidor de una aplicación que no vive en este backend (Percha, Radar) antes de atender una petición y antes de hacer algo solo para esa persona. Es `false` si se la han quitado, la cuenta no está activa, o la cuenta o la aplicación no existen. No da el motivo ni datos de la cuenta. Límite: 6000 por minuto e IP.

### Aplicaciones para el usuario autenticado (`/api/v1/applications`)

Endpoints que permiten al usuario autenticado consultar el catálogo de aplicaciones disponibles y gestionar su activación personal ("instalación"). Aplican los middleware `web`, `account.session`, `auth:sanctum` y `throttle:session` (120 peticiones por minuto por cuenta).

#### Reglas de disponibilidad, activación y acceso

- **Disponible para un usuario**: Una aplicación está disponible si su estado es `status = active` y (su disponibilidad es `availability = everyone` o el usuario cuenta con concesión administrativa explícita en `user_applications`), o bien si `status = development` y el usuario cuenta con concesión administrativa explícita. Si `status = disabled`, la aplicación no está disponible para ningún usuario. Por encima de todo, si el administrador se la ha quitado (`blocked_at` no nulo) no está disponible.
- **Activada**: Una aplicación está activada si el usuario tiene una fila con `activated_at` no nulo en `user_applications`, o bien si la aplicación es obligatoria (`is_mandatory = true`) y está disponible para el usuario (activación implícita, sin necesidad de fila previa). Lo mismo ocurre con las abiertas a todas las cuentas (`availability = everyone`): se entra sin activarlas, y `activated_at` guarda la primera vez que se usaron.
- **Con acceso**: Una aplicación cuenta con acceso efectivo para un usuario cuando está simultáneamente disponible y activada.
- **Conservación de datos**: Desactivar una aplicación o retirar una concesión nunca elimina datos de negocio ni borra filas en `user_applications`: se anula la fecha correspondiente (`activated_at = null` o `granted_at = null`) y la fila se conserva.
- **Aplicaciones obligatorias**: Una aplicación con `is_mandatory = true` no se puede desactivar (responde HTTP 409 Conflict), ni tampoco una abierta a todas las cuentas.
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

#### Avisos push a móviles (`/api/v1/account/push-devices`)

Aplican middleware `web`, `account.session`, `auth:sanctum` y `throttle:session`.

- `PUT /api/v1/account/push-devices`: registra o renueva el token FCM del móvil. Cuerpo: `application` (clave del catálogo, p. ej. `flowt`), `token` (20 a 4096 caracteres), `platform` (`android` [por defecto], `ios`, `web`). Un token que estaba en otra cuenta pasa a la de la sesión. El token se guarda cifrado y se busca por su SHA-256; nunca se devuelve. 204.
- `DELETE /api/v1/account/push-devices`: cuerpo `token`. Lo borra de la cuenta de la sesión (al cerrar sesión en el móvil). Idempotente, 204.
- Envío: `Platform\Notifications\Actions\SendPush` por FCM HTTP v1 con la cuenta de servicio de `FCM_CREDENTIALS` (ruta al JSON del proyecto de Firebase de las apps). Sin credenciales no envía nada. Los tokens que FCM da por muertos (`UNREGISTERED`, 404, token no válido) se borran; un fallo nunca interrumpe a quien envía. En la pantalla de bloqueo el aviso sale sin texto (`visibility=PRIVATE`).
- Flowt avisa de los movimientos que lee del banco (no de las aprobaciones manuales ni de los reintegros en cajero) con el mismo texto que la app Android recibía: «Gasto de 12,34 €» y el concepto, o «N movimientos nuevos» y la lista; canal `movimientos`, `data.tipo = movimientos`.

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
  - `app`: aplicación propietaria del recurso (`"flowt"`, `"zenith"` o `"platform"`).
  - `resource`: recurso afectado.
    - En Flowt: `"transactions"`, `"wallets"`, `"banks"`, `"subscriptions"`, `"categories"`, `"settings"`.
    - En Zenith: el primer segmento de la ruta tras `/api/v1/zenith/` con guiones bajos (`"workouts"`, `"routines"`, `"exercises"`, `"plan"`, `"plan_templates"`, `"body_weight"`, `"streak_protections"`, `"settings"`, `"achievements"`…). Se emite tras cada escritura correcta (`POST`, `PUT`, `PATCH`, `DELETE` con respuesta 2xx), con `action` `"created"` (POST), `"updated"` (PUT/PATCH) o `"deleted"`, e `ids` con el UUID de la ruta si lo hay (`/workouts/{id}/complete` → `[id]`; `/routines` → `[]`). Los efectos colaterales (racha, marcas, cumplimiento) no se avisan aparte: el cliente vuelve a leer lo que depende del recurso.
    - En Platform: `"notifications"`.
    - En importaciones completas: `"*"`.
    - En cualquier aplicación del catálogo: `"access"`, con acción `"revoked"` o `"granted"` e `ids` vacío, cuando el administrador se la quita o devuelve a la cuenta. La pantalla abierta debe cerrarse o volver a comprobar el acceso.
  - `action`: mutación producida (`"created"`, `"updated"`, `"deleted"`, `"voided"`, `"imported"`).
  - `ids`: array de identificadores UUID de los recursos afectados (vacío `[]` cuando `resource: "*"`).
- **Reglas de emisión y efectos colaterales**:
  - Un cambio en un movimiento (`resource: "transactions"`) emite también `wallets` con acción `"updated"` (para reflejar cambios de saldos) y, si el movimiento está asociado a un banco, emite además `banks` con acción `"updated"`.
  - Una importación real de Zenith (`zenith:import` sin `--dry-run`) emite un único aviso `{"app": "zenith", "resource": "*", "action": "imported", "ids": []}`.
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

- `POST /api/v1/admin/users`: creación directa de una cuenta con contraseña, sin invitación.
  - Cuerpo JSON: `{ "name": "...", "email": "...", "password": "...", "applications": ["flowt"] }` (`password` mínimo 12 caracteres y sin byte nulo; `applications` opcional, claves del catálogo que se conceden y activan).
  - Comportamiento: crea la cuenta `active` con rol `user`, revoca invitaciones pendientes de ese correo, audita `identity.user.created_by_admin` y emite `platform.user.registered`.
  - Respuesta HTTP 201 Created: `{ "user": { ... } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 409 (correo en uso por una cuenta no eliminada), HTTP 419, HTTP 422, HTTP 429.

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
  - Respuesta HTTP 200 OK: `{ "data": [ { "id": "uuid", "email": "...", "state": "pending|accepted|revoked|expired", "invited_by_user_id": "uuid|null", "accepted_by_user_id": "uuid|null", "expires_at": "ISO 8601", "accepted_at": "ISO 8601|null", "revoked_at": "ISO 8601|null", "created_at": "ISO 8601", "applications": ["flowt"] } ], "meta": { ... } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 422, HTTP 429.

- `POST /api/v1/admin/invitations`: creación de una nueva invitación.
  - Cuerpo JSON: `{ "email": "correo@ejemplo.com", "expires_in_days": 7, "applications": ["flowt", "zenith"] }` (`email` obligatorio, formato email válido, máx. 255; `expires_in_days` opcional entre 1 y 30, valor por defecto: 7; `applications` opcional, claves del catálogo que se conceden y activan al aceptarla). Con la invitación creada, esa persona ya puede entrar con Google con ese correo sin usar el token.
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
    - `availability`: cadena opcional (`everyone`, `restricted`; por defecto `everyone`).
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
          "activated_at": "ISO 8601|null",
          "blocked_at": "ISO 8601|null"
        }
      ],
      "meta": { "current_page": 1, "per_page": 25, "total": 1, "last_page": 1 }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 422, HTTP 429.

- `PUT /api/v1/admin/applications/{application}/users/{user}`: da (o devuelve) una aplicación a un usuario. Operación idempotente.
  - Parámetros de ruta: `application` (UUID), `user` (UUID).
  - Comportamiento: Asigna `granted_at` al timestamp actual y `granted_by_user_id` al ID del administrador autenticado, y anula `blocked_at`. No permite conceder acceso a cuentas en estado `deleted` (responde HTTP 409 Conflict: `{ "message": "..." }`).
  - Respuesta HTTP 200 OK: `{ "access": { ... ApplicationUserAccess ... } }`.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 409 (usuario eliminado), HTTP 419, HTTP 429.

- `DELETE /api/v1/admin/applications/{application}/users/{user}`: quita la aplicación al usuario, aunque esté abierta a todas las cuentas o nunca haya entrado. Operación idempotente.
  - Parámetros de ruta: `application` (UUID), `user` (UUID).
  - Comportamiento: Establece `blocked_at` y anula `granted_at` y `granted_by_user_id`. Desde ese momento se rechazan sus peticiones (también con tokens MCP), la aplicación desaparece de su catálogo, se para lo que hacía sola (correos del banco, carteras de suscripciones, cumplimiento, recordatorios, multas nuevas) y se emite `resource.changed` con recurso `access` y acción `revoked`. Conexiones y tokens se conservan: al devolvérsela sigue donde estaba, y Flowt lee los correos de esos días. La fila relacional y el estado de `activated_at` se conservan, preservando la integridad de los datos de dominio del usuario.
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
          "activated_at": "ISO 8601|null",
          "blocked_at": "ISO 8601|null"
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

- Sanctum v4 (guard `auth:sanctum`). Las rutas de la API con sesión llevan el grupo `web` (cookies cifradas, sesión y CSRF); no se usa `statefulApi`, que arrancaba la sesión una segunda vez y estrenaba una por petición.
- Cerrar sesión invalida la sesión y recuerda su id durante su vida útil: una petición que seguía en curso no puede volver a guardarla con la cuenta dentro.
- `CORS_ALLOWED_ORIGINS` define orígenes explícitos, y se le suma el origen de la `frontend_url` de cada aplicación del catálogo no desactivada (caché de 5 minutos, que se vacía al guardar una aplicación); así una app nueva no necesita tocar el `.env`; credenciales activas (`Access-Control-Allow-Credentials: true`) y prohibición de comodines (`*`).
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

#### `POST /api/v1/flowt/wallets/{wallet}/loan`

Préstamo a plazos desde otra cartera (el interruptor «Es un préstamo» del traspaso de Flowt). La cartera de la ruta recibe el dinero.

- **Cuerpo JSON**: `lender_wallet_id` (UUID), `amount_minor` (entero ≥ 1), `months` (entero de 1 a 36).
- **Comportamiento**:
  - Las dos carteras deben ser propias, distintas, activas, no de metálico y de la misma divisa.
  - La deudora no puede tener otra deuda pendiente; la prestamista necesita saldo suficiente. Si no, HTTP 422.
  - Contabiliza una transferencia `"Préstamo a {nombre}"` (`source: 'automation'`), registra la deuda y fija `debt_installment_minor = ceil(amount_minor / months)`.
  - Desde entonces, cada nómina repartida automáticamente devuelve como mucho la cuota; cualquier otro ingreso llega entero a la cartera. Saldar la deuda borra la cuota.
  - Audita `flowt.wallet.loan_received` con target = cartera, sin importes ni nombres.
- **Respuesta HTTP 201**: misma forma que `top-up` (`data.wallet` con `debt` y `debt_installment_minor`, y `data.transaction`).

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
  - **Retirada en cajero**: una transferencia asociada a un banco que mete dinero en una cartera de efectivo resta su importe del banco.
  - **Exclusiones**: No cuentan el resto de transferencias (`transfer`), los ajustes (`adjustment`), los movimientos anulados (`status = 'voided'`), ni los ingresos que tengan algún asiento en una cartera de efectivo (`wallet_type = 'cash'`).
- **Banco de los correos**: los movimientos leídos de un aviso, también los aprobados a mano, se apuntan en el banco activo cuyo nombre corresponde al dominio del remitente (`Flowt\Banks\BankFromSender`). Si la cuenta no lo tiene añadido, quedan sin banco; no se crea ninguno.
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
  - `current_pin`: cadena numérica de 4 a 8 dígitos (`^[0-9]{4,8}$`). Obligatoria salvo en los 5 minutos siguientes a `intent=reauth` con Google.
- **Comportamiento**:
  - Exige verificar `current_pin` bajo la misma política de bloqueo por 5 fallos (HTTP 423).
  - La petición sin `current_pin` consume una confirmación reciente emitida para esa misma cuenta mediante la redirección de Google o el ID token nativo, ambos con `intent=reauth`.
  - Si es correcto, elimina el PIN (`privacy_pin_hash = null`, `pin_locked_until = null`, `failed_pin_attempts = 0`).
  - Audita `flowt.settings.pin_removed` con `method` = `pin` o `google_reauth`.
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
  - HTTP 422: `current_pin` incorrecto, o falta sin una reautenticación con Google reciente.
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

### Correos bancarios (`/api/v1/flowt/mail`)

Endpoints para conectar Gmail en modo de solo lectura, configurar la clave de Gemini y los remitentes bancarios de la cuenta, y revisar, aprobar, reintentar o descartar correos bancarios (`routes/flowt/mail.php`).

Todas las rutas bajo `/api/v1/flowt/mail` aplican los middlewares `web`, `account.session`, `auth:sanctum`, `app.access:flowt` y `throttle:session` (120 peticiones por minuto por cuenta), y devuelven la cabecera `Cache-Control: no-store`. La guía funcional completa se encuentra en [docs/flowt/correos-bancarios.md](flowt/correos-bancarios.md).

#### `GET /api/v1/flowt/mail/settings`
Consulta los ajustes de lectura y extracción de correos bancarios y el estado de la conexión con Gmail de la cuenta autenticada.

- **Comportamiento**:
  - Devuelve en `data` los ajustes de `flowt_mail_settings` (o los valores por defecto si aún no se han guardado: `has_gemini_api_key: false`, `model: "gemini-3.5-flash-lite"`, `senders: []`, `retention_days: 90`, `confidence_threshold: 90`, `enabled: false`).
  - Devuelve en `connection` el estado de `flowt_mail_connections` (`gmail_account`, `status`, `read_from_at`, `last_read_at`) o `null` si nunca se ha conectado una cuenta de Gmail.
  - **Nunca devuelve la clave de Gemini en claro (`gemini_api_key`) ni el token OAuth (`token`).**
- **Ejemplo de respuesta HTTP 200 OK**:
  ```json
  {
    "data": {
      "has_gemini_api_key": true,
      "model": "gemini-3.5-flash-lite",
      "senders": [
        "alertas@bbva.com",
        "avisos@caixabank.es"
      ],
      "retention_days": 90,
      "confidence_threshold": 90,
      "enabled": true
    },
    "connection": {
      "gmail_account": "usuario@gmail.com",
      "status": "active",
      "read_from_at": "2026-10-15T10:00:00.000000Z",
      "last_read_at": "2026-10-15T10:05:00.000000Z"
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 429: Demasiadas solicitudes.

#### `PUT /api/v1/flowt/mail/settings`
Actualiza uno o varios ajustes de lectura y extracción de correos bancarios de la cuenta autenticada.

- **Cuerpo JSON**: Cualquier subconjunto no vacío de los siguientes campos (cualquier campo ajeno a esta lista es rechazado con HTTP 422; enviar un cuerpo vacío devuelve HTTP 422 con `{"errors": {"settings": ["Indica al menos un ajuste."]}}`):
  - `gemini_api_key`: cadena nullable de 1 a 500 caracteres sin espacios en blanco (`not_regex:/\s/u`). Si se omite en la petición, se conserva la clave guardada actualmente; si se envía `null`, se elimina la clave guardada. Se persiste cifrada (`encrypted`).
  - `model`: cadena de hasta 100 caracteres con formato `^gemini-[a-zA-Z0-9._-]+$`.
  - `senders`: lista (`array` indexado) de hasta 100 elementos. Cada elemento debe ser una dirección de correo válida (`email:rfc`), de hasta 254 caracteres, con formato `^[a-zA-Z0-9.!#$%&'*+/=?^_`{|}~-]+@[a-zA-Z0-9.-]+$` y sin duplicados (`distinct:ignore_case`). Se normalizan a minúsculas. No se admiten operadores ni sintaxis de búsqueda de Gmail.
  - `retention_days`: entero entre `1` y `3650`.
  - `confidence_threshold`: entero entre `0` y `100` (en el alta automática el umbral efectivo es siempre `max(90, confidence_threshold)`).
  - `enabled`: booleano.
- **Comportamiento**:
  - Guarda los ajustes bajo bloqueo pesimista del usuario (`lockForUpdate`).
  - Emite aviso en tiempo real por el canal privado de la cuenta (`app: "flowt"`, `resource: "mail_settings"`, `action: "updated"`).
- **Ejemplo de solicitud**:
  ```json
  {
    "gemini_api_key": "AIzaSyEjemploClaveUsuario",
    "model": "gemini-3.5-flash-lite",
    "senders": [
      "alertas@bbva.com"
    ],
    "retention_days": 90,
    "confidence_threshold": 90,
    "enabled": true
  }
  ```
- **Respuesta HTTP 200 OK**: Devuelve `{ "data": { ... } }` con el recurso de ajustes actualizado (sin exponer `gemini_api_key`).
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 422: Cuerpo vacío, campos desconocidos, modelo inválido, remitente que no es un correo exacto o valores fuera de rango.
  - HTTP 429: Demasiadas solicitudes.

#### `POST /api/v1/flowt/mail/gmail/connect`
Inicia el flujo OAuth 2.0 para conectar una cuenta de Gmail con permiso exclusivo de solo lectura.

- **Middleware adicional**: `throttle:sensitive` (6 peticiones por minuto por cuenta).
- **Cuerpo JSON**: Vacío.
- **Comportamiento**:
  - Genera un parámetro `state` aleatorio de 64 caracteres y guarda en la sesión del servidor (`flowt.gmail`) el objeto `{ state, user_id, expires_at: now + 600 }`.
  - Construye la URL de autorización de Google (`https://accounts.google.com/o/oauth2/v2/auth`) usando `services.google.client_id`, `redirect_uri = config('flowt.mail.redirect_uri')`, `response_type = code`, `scope = https://www.googleapis.com/auth/gmail.readonly`, `access_type = offline`, `prompt = consent` e `include_granted_scopes = false`.
  - Si las credenciales de Google (`GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET`) no están configuradas en el servidor, devuelve HTTP 503.
- **Ejemplo de respuesta HTTP 200 OK**:
  ```json
  {
    "data": {
      "url": "https://accounts.google.com/o/oauth2/v2/auth?client_id=...&redirect_uri=...&response_type=code&scope=https%3A%2F%2Fwww.googleapis.com%2Fauth%2Fgmail.readonly&access_type=offline&prompt=consent&include_granted_scopes=false&state=..."
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 429: Límite de peticiones excedido (`throttle:sensitive`).
  - HTTP 503: Credenciales OAuth de Google no configuradas (`{"message": "No se pudo iniciar la conexión de Gmail."}`).

#### `GET /api/v1/flowt/mail/gmail/callback`
Recibe el retorno de Google OAuth tras autorizar la lectura de Gmail y redirige de vuelta al cliente o consola.

- **Parámetros de consulta recibidos de Google**: `code`, `state` (o `error`).
- **Comportamiento**:
  - Extrae y elimina de la sesión `flowt.gmail` (`session()->pull('flowt.gmail')`).
  - Verifica que el estado de sesión exista, no haya expirado (`expires_at >= now`), pertenezca al mismo `user_id` autenticado, que `state` coincida en tiempo constante (`hash_equals`), que no venga `error` y que `code` sea una cadena no vacía.
  - Intercambia `code` en `https://oauth2.googleapis.com/token` y verifica que los permisos concedidos incluyan `https://www.googleapis.com/auth/gmail.readonly` y **ningún otro permiso de Gmail** (`https://mail.google.com/` ni otro `https://www.googleapis.com/auth/gmail.*`), y que la respuesta contenga `access_token` y `refresh_token`.
  - Consulta `https://gmail.googleapis.com/gmail/v1/users/me/profile` para obtener `emailAddress` y `historyId`.
  - Bajo bloqueo del usuario (`lockForUpdate`), guarda o actualiza `flowt_mail_connections` con `status = 'active'`, `gmail_account`, `token` cifrado (`encrypted:array`) y `last_history_id`. Si es la primera conexión o cambia la dirección `gmail_account` respecto a la anterior, fija `read_from_at = now()->utc()->startOfSecond()` y `last_read_at = null`; si es la misma dirección `gmail_account`, conserva `read_from_at` y `last_read_at`.
  - Emite aviso en tiempo real (`app: "flowt"`, `resource: "mail_connection"`, `action: "connected"`).
  - Redirige siempre mediante **HTTP 302 Found** (con cabeceras `Cache-Control: no-store` y `Referrer-Policy: no-referrer`) a `config('flowt.mail.return_url') ?: config('platform.auth.google_return_url')` añadiendo `?gmail=connected` en caso de éxito o `?gmail=error` ante cualquier fallo. Nunca incluye tokens ni datos sensibles en la URL.
- **Respuesta**: HTTP 302 Found.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.

#### `DELETE /api/v1/flowt/mail/gmail`
Desconecta la cuenta de Gmail y borra el token OAuth almacenado.

- **Middleware adicional**: `throttle:sensitive` (6 peticiones por minuto por cuenta).
- **Comportamiento**:
  - Si existe registro en `flowt_mail_connections`, actualiza `status = 'disconnected'` y `token = null`.
  - Elimina `flowt.gmail` de la sesión.
  - Conserva los registros históricos en `flowt_bank_emails` y `flowt_mail_movements` para mantener la trazabilidad e idempotencia. No modifica el buzón de Gmail ni revoca en Google el token del cliente OAuth compartido con el inicio de sesión.
  - Emite aviso en tiempo real (`app: "flowt"`, `resource: "mail_connection"`, `action: "disconnected"`).
- **Respuesta HTTP 204 No Content**.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 429: Límite de peticiones excedido (`throttle:sensitive`).

#### `GET /api/v1/flowt/mail/emails`
Lista paginada de los correos bancarios registrados en la cuenta autenticada, ordenados por `created_at DESC, id DESC`.

- **Parámetros de consulta (query string)**:
  - `status`: opcional, uno de los estados válidos: `pending`, `processing`, `processed`, `failed`, `needs_review`, `discarded`.
  - `page`: entero opcional `>= 1` (por defecto `1`).
  - `per_page`: entero opcional entre `1` y `100` (por defecto `25`).
- **Comportamiento**:
  - Devuelve la lista resumida de correos de la cuenta sin incluir `body`, `authenticated` ni `extracted_movements` (esos campos solo se incluyen en el detalle individual).
- **Ejemplo de respuesta HTTP 200 OK**:
  ```json
  {
    "data": [
      {
        "id": "01929000-1000-7000-8000-000000000001",
        "gmail_account": "usuario@gmail.com",
        "gmail_message_id": "1928f9a1b2c3d4e5",
        "gmail_thread_id": "1928f9a1b2c3d4e5",
        "gmail_url": "https://mail.google.com/mail/u/0/#all/1928f9a1b2c3d4e5",
        "sender": "BBVA <alertas@bbva.com>",
        "subject": "Aviso de cargo con tarjeta",
        "received_at": "2026-10-15T10:12:00.000000Z",
        "status": "needs_review",
        "error_reason": "La confianza del análisis es inferior al umbral configurado.",
        "attempts": 1,
        "transaction_ids": [],
        "processed_at": null,
        "created_at": "2026-10-15T10:15:00.000000Z",
        "updated_at": "2026-10-15T10:15:02.000000Z"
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
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 422: Filtro `status` o parámetros de paginación inválidos.
  - HTTP 429: Demasiadas solicitudes.

#### `GET /api/v1/flowt/mail/emails/{email}`
Obtiene el detalle completo de un correo bancario propio, incluyendo el cuerpo (`body`, o `null` si ya fue vaciado por retención), el indicador `authenticated` (verificación DMARC) y la lista de movimientos propuestos (`extracted_movements`).

- **Parámetros de ruta**: `email` (UUIDv7 del correo en `flowt_bank_emails`).
- **Ejemplo de respuesta HTTP 200 OK**:
  ```json
  {
    "data": {
      "id": "01929000-1000-7000-8000-000000000001",
      "gmail_account": "usuario@gmail.com",
      "gmail_message_id": "1928f9a1b2c3d4e5",
      "gmail_thread_id": "1928f9a1b2c3d4e5",
      "gmail_url": "https://mail.google.com/mail/u/0/#all/1928f9a1b2c3d4e5",
      "sender": "BBVA <alertas@bbva.com>",
      "subject": "Aviso de cargo con tarjeta",
      "received_at": "2026-10-15T10:12:00.000000Z",
      "status": "needs_review",
      "error_reason": "La confianza del análisis es inferior al umbral configurado.",
      "attempts": 1,
      "transaction_ids": [],
      "processed_at": null,
      "created_at": "2026-10-15T10:15:00.000000Z",
      "updated_at": "2026-10-15T10:15:02.000000Z",
      "body": "Has realizado un pago de 24,50 EUR en Supermercado.",
      "authenticated": true,
      "extracted_movements": [
        {
          "kind": "expense",
          "amount": 24.5,
          "currency": "EUR",
          "date": "2026-10-15T10:12:00Z",
          "description": "Supermercado",
          "confidence": 80,
          "category_id": null
        }
      ]
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Correo no encontrado o perteneciente a otro usuario (`"Correo bancario no encontrado."`).
  - HTTP 429: Demasiadas solicitudes.

#### `POST /api/v1/flowt/mail/emails/{email}/retry`
Devuelve un correo con estado `failed` a la cola `pending` reiniciando su contador de intentos para que la siguiente ejecución de `flowt:mail:sync` vuelva a procesarlo.

- **Parámetros de ruta**: `email` (UUIDv7).
- **Cuerpo JSON**: Vacío.
- **Comportamiento**:
  - Exige que el correo esté actualmente en `status = 'failed'`; en cualquier otro estado responde HTTP 409 Conflict (`"Solo se pueden reintentar correos fallidos."`).
  - Restablece `status = 'pending'`, `attempts = 0`, `error_reason = null`, `processing_token = null` y `processing_started_at = null`, concediendo hasta 3 nuevos intentos.
  - Emite aviso en tiempo real (`app: "flowt"`, `resource: "bank_emails"`, `action: "pending"`).
- **Respuesta HTTP 200 OK**: Devuelve `{ "data": { ... } }` con el detalle completo del correo en estado `pending`.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Correo no encontrado o ajeno (`"Correo bancario no encontrado."`).
  - HTTP 409: El correo no está en estado `failed` (`"Solo se pueden reintentar correos fallidos."`).
  - HTTP 429: Demasiadas solicitudes.

#### `POST /api/v1/flowt/mail/emails/{email}/approve`
Aprueba un correo en revisión (`needs_review`) contabilizando los movimientos indicados por el usuario.

- **Parámetros de ruta**: `email` (UUIDv7).
- **Cuerpo JSON**:
  - `movements`: lista obligatoria de entre `1` y `20` objetos (en la raíz se prohíben `user_id`, `status` y `transaction_ids` con `missing`). Cada elemento admite únicamente las claves `kind`, `concept`, `amount_minor`, `currency`, `occurred_at`, `wallet_id` y `category_id`:
    - `kind`: obligatorio, `"income"` o `"expense"`.
    - `concept`: cadena obligatoria de 1 a 100 caracteres sin caracteres de control ni de formato (`not_regex:/[\p{Cc}\p{Cf}]/u`).
    - `amount_minor`: entero JSON estricto obligatorio positivo menor de `10000000` (`1 <= amount_minor < 10_000_000`, es decir, menos de `100.000,00 €`).
    - `currency`: obligatorio, `"EUR"`.
    - `occurred_at`: fecha/hora ISO 8601 obligatoria con zona horaria explícita (`Z` o desplazamiento `±HH:MM`), con año `>= 1900` y no posterior a mañana en UTC (`now('UTC')->addDay()`).
    - `wallet_id`: UUID opcional nullable de una cartera propia, activa y en `EUR`. Si se omite o es `null`, los ingresos se reparten según las reglas de aportación de la cuenta y los gastos se cargan en la cartera de la suscripción coincidente o en la cartera `primary` activa en `EUR`.
    - `category_id`: UUID opcional nullable de una categoría visible para el usuario del mismo tipo (`income` o `expense`).
- **Comportamiento**:
  - Si el correo ya se encontraba en `status = 'processed'`, la operación es idempotente y devuelve HTTP 200 con el detalle del correo sin duplicar movimientos.
  - Si el correo está en un estado distinto de `needs_review` (y distinto de `processed`), responde HTTP 409 Conflict (`"Solo se pueden aprobar correos pendientes de revisión."`).
  - En la aprobación manual no se exige que los dígitos de `amount_minor` aparezcan en `body` (que puede haber sido vaciado por retención o corregido por el usuario).
  - Contabiliza los movimientos en `flowt_transactions` con `source = 'email'`, registra los enlaces idempotentes en `flowt_mail_movements`, actualiza el correo a `status = 'processed'` con `transaction_ids`, `error_reason = null` y `processed_at`, y emite aviso en tiempo real (`app: "flowt"`, `resource: "bank_emails"`, `action: "processed"`).
- **Ejemplo de solicitud**:
  ```json
  {
    "movements": [
      {
        "kind": "expense",
        "concept": "Supermercado",
        "amount_minor": 2450,
        "currency": "EUR",
        "occurred_at": "2026-10-15T10:12:00Z",
        "wallet_id": null,
        "category_id": null
      }
    ]
  }
  ```
- **Respuesta HTTP 200 OK**: Devuelve `{ "data": { ... } }` con el detalle del correo en estado `processed` y los identificadores creados en `transaction_ids`.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Correo no encontrado o ajeno (`"Correo bancario no encontrado."`).
  - HTTP 409: El correo no está en estado `needs_review` ni `processed` (`"Solo se pueden aprobar correos pendientes de revisión."`).
  - HTTP 422: Datos de movimientos no válidos, cartera inexistente/inactiva/otra divisa, categoría inválida o ausencia de cartera principal activa en `EUR`.
  - HTTP 429: Demasiadas solicitudes.

#### `POST /api/v1/flowt/mail/emails/{email}/discard`
Descarta un correo bancario para que no contabilice movimientos ni vuelva a procesarse.

- **Parámetros de ruta**: `email` (UUIDv7).
- **Cuerpo JSON**: Vacío.
- **Comportamiento**:
  - Si el correo ya está en `status = 'discarded'`, es idempotente y devuelve HTTP 200 OK.
  - Se permite descartar correos en estado `needs_review`, `failed` o `pending`. Si el correo está en `processing` o `processed`, responde HTTP 409 Conflict (`"Este correo no se puede descartar en su estado actual."`).
  - Actualiza `status = 'discarded'`, `error_reason = null`, `processing_token = null` y `processing_started_at = null`, conservando la fila del correo como recibo para que no se vuelva a importar desde Gmail.
  - Emite aviso en tiempo real (`app: "flowt"`, `resource: "bank_emails"`, `action: "discarded"`).
- **Respuesta HTTP 200 OK**: Devuelve `{ "data": { ... } }` con el detalle del correo en estado `discarded`.
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 403: Sin acceso a la aplicación Flowt.
  - HTTP 404: Correo no encontrado o ajeno (`"Correo bancario no encontrado."`).
  - HTTP 409: El correo está en `processing` o `processed` (`"Este correo no se puede descartar en su estado actual."`).
  - HTTP 429: Demasiadas solicitudes.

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

## Zenith

Módulo de entrenamiento de fuerza, seguimiento de rutinas, catálogo de ejercicios y registro de peso corporal (Fase 8.1, ADR-0010).

### Requisitos de acceso y autorización

Todas las rutas bajo `/api/v1/zenith` aplican los siguientes middlewares del framework y de plataforma:
- `web`: gestión de cookies de sesión seguras y protección CSRF.
- `account.session`: verificación de sesión activa, cuenta activa e integridad de `session_version`.
- `auth:sanctum`: autenticación con sesión web de primera parte.
- `app.access:zenith`: comprueba que el usuario autenticado tiene la aplicación `zenith` disponible, concedida en `user_applications` y activada ("instalada"). Si la aplicación no está concedida o no está activada, responde HTTP 403 Forbidden.
- `throttle:session`: límite de 120 peticiones por minuto por cuenta.

El rol de administrador (`admin`) no proporciona acceso implícito ni privilegios especiales sobre Zenith: un administrador no puede acceder a las rutas de Zenith de otros usuarios ni utilizar las propias sin tener la aplicación concedida y activada.

### Convención de pesos y unidades

- **Unidad canónica en kilogramos**: Todos los pesos (peso corporal, peso objetivo del usuario y peso objetivo en series de entrenamiento) se almacenan, envían y devuelven obligatoriamente en **kilogramos** (`kg`).
- **Formato numérico**: Los pesos se representan como números JSON (`numeric` / `float`), con un máximo de dos decimales (por ejemplo `75.5` o `80.0`). No se admiten cadenas de texto para valores numéricos.
- **Preferencia de presentación**: El campo `weight_unit` (`kg` o `lb`) en los ajustes del usuario (`zenith_user_settings`) es estrictamente una preferencia de visualización para las interfaces clientes; la API no realiza conversiones automáticas ni almacena valores en libras.

### Formas de los recursos

#### Ajustes de entrenamiento (`ZenithUserSettings`)
```json
{
  "weight_unit": "kg",
  "distance_unit": "km",
  "weekly_workout_goal": 4,
  "available_days": [1, 2, 4, 5],
  "height_cm": 178.5,
  "birth_date": "1995-06-15",
  "target_weight_kg": 75.0,
  "goal": "Fuerza e hipertrofia",
  "injuries": null,
  "description": null,
  "effort_scale": "rpe",
  "internal_reminders_enabled": false,
  "reminder_time": null,
  "reminder_days": null,
  "rest_push_enabled": false,
  "theme": null,
  "title": null
}
```

#### Ejercicio (`ZenithExercise`)
```json
{
  "id": "01928df7-7000-7000-8000-000000000001",
  "name": "PRESS DE BANCA",
  "muscle_code": "chest",
  "equipment_code": "barbell",
  "is_system": true,
  "is_active": true,
  "system_key": "bench-press",
  "created_at": "2026-10-14T10:00:00Z",
  "updated_at": "2026-10-14T10:00:00Z"
}
```
En modo compacto (dentro de las opciones de huecos de rutinas), incluye únicamente `id`, `name`, `muscle_code`, `equipment_code`, `is_system` e `is_active`.

#### Resumen de rutina (`ZenithRoutineSummary`)
```json
{
  "id": "01928df7-8000-7000-8000-000000000001",
  "name": "Torso Hipertrofia",
  "notes": "Énfasis en empujes y retracción escapular",
  "is_active": true,
  "version": 1,
  "created_at": "2026-10-14T10:00:00Z",
  "updated_at": "2026-10-14T10:00:00Z",
  "slots_count": 2,
  "sets_count": 3
}
```

#### Detalle completo de rutina (`ZenithRoutineDetail`)
```json
{
  "id": "01928df7-8000-7000-8000-000000000001",
  "name": "Torso Hipertrofia",
  "notes": "Énfasis en empujes y retracción escapular",
  "is_active": true,
  "version": 1,
  "slots": [
    {
      "id": "01928df7-8100-7000-8000-000000000001",
      "position": 0,
      "notes": "Pausa de 1 segundo en el pecho",
      "options": [
        {
          "id": "01928df7-8200-7000-8000-000000000001",
          "position": 0,
          "exercise": {
            "id": "01928df7-7000-7000-8000-000000000001",
            "name": "PRESS DE BANCA",
            "muscle_code": "chest",
            "equipment_code": "barbell",
            "is_system": true,
            "is_active": true
          }
        },
        {
          "id": "01928df7-8200-7000-8000-000000000002",
          "position": 1,
          "exercise": {
            "id": "01928df7-7000-7000-8000-000000000002",
            "name": "PRESS INCLINADO MANCUERNAS",
            "muscle_code": "chest",
            "equipment_code": "dumbbell",
            "is_system": true,
            "is_active": true
          }
        }
      ],
      "sets": [
        {
          "id": "01928df7-8300-7000-8000-000000000001",
          "position": 0,
          "set_type": "W",
          "set_kind": "normal",
          "planned_drops": 0,
          "target_weight_kg": 50.0,
          "target_reps": 10,
          "target_rpe": 5.0,
          "rest_seconds": 90
        },
        {
          "id": "01928df7-8300-7000-8000-000000000002",
          "position": 1,
          "set_type": "R",
          "set_kind": "normal",
          "planned_drops": 0,
          "target_weight_kg": 80.0,
          "target_reps": 8,
          "target_rpe": 8.0,
          "rest_seconds": 180
        }
      ]
    }
  ],
  "created_at": "2026-10-14T10:00:00Z",
  "updated_at": "2026-10-14T10:00:00Z"
}
```

#### Entrada de peso corporal (`ZenithBodyWeightEntry`)
```json
{
  "id": "01928df7-9000-7000-8000-000000000001",
  "log_date": "2026-10-14",
  "weight_kg": 78.0,
  "note": "En ayunas tras levantarse",
  "measured_at": "2026-10-14T07:15:00Z",
  "created_at": "2026-10-14T07:15:00Z",
  "updated_at": "2026-10-14T07:15:00Z"
}
```

#### Resumen de peso corporal (`ZenithBodyWeightSummary`)
```json
{
  "latest": {
    "id": "01928df7-9000-7000-8000-000000000001",
    "log_date": "2026-10-14",
    "weight_kg": 78.0,
    "note": "En ayunas tras levantarse",
    "measured_at": "2026-10-14T07:15:00Z",
    "created_at": "2026-10-14T07:15:00Z",
    "updated_at": "2026-10-14T07:15:00Z"
  },
  "delta_kg": -0.2,
  "days_since_latest": 0,
  "average_7d_kg": 78.23,
  "month_delta_kg": -0.5,
  "min_kg": 77.8,
  "max_kg": 79.1,
  "target_weight_kg": 75.0,
  "entries_count": 14
}
```

---

### Endpoints de ajustes (`/api/v1/zenith/settings`)

- `GET /api/v1/zenith/settings`: obtiene los ajustes y perfil de entrenamiento del usuario autenticado. Si aún no existe fila en base de datos, devuelve los valores predeterminados sin crear el registro.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": {
        "weight_unit": "kg",
        "distance_unit": "km",
        "weekly_workout_goal": 4,
        "available_days": [1, 2, 4, 5],
        "height_cm": 178.5,
        "birth_date": "1995-06-15",
        "target_weight_kg": 75.0,
        "goal": "Fuerza e hipertrofia",
        "injuries": null,
        "description": null,
        "effort_scale": "rpe",
        "internal_reminders_enabled": false,
        "reminder_time": null,
        "reminder_days": null,
        "rest_push_enabled": false,
        "theme": null,
        "title": null
      }
    }
    ```
  - Errores: HTTP 401 (sin sesión), HTTP 403 (sin aplicación activada).

- `PUT /api/v1/zenith/settings`: actualización parcial o completa de los ajustes de entrenamiento. Si la fila no existía previamente, se inserta. No genera auditoría.
  - Cuerpo JSON: cualquier subconjunto no vacío de:
    - `weight_unit`: opcional, `"kg"` o `"lb"`.
    - `distance_unit`: opcional, `"km"` o `"mi"`.
    - `weekly_workout_goal`: opcional, entero entre 1 y 7.
    - `height_cm`: opcional, número decimal entre 0 y 300 (máximo 1 decimal), o `null`.
    - `birth_date`: opcional, fecha `"YYYY-MM-DD"` (posterior o igual a `1900-01-01` y anterior a la fecha local de hoy), o `null`.
    - `target_weight_kg`: opcional, número decimal entre 0 y 1000 (máximo 2 decimales), o `null`.
    - `goal`: opcional, cadena de hasta 200 caracteres, o `null`.
    - `injuries`: opcional, texto de hasta 2000 caracteres, o `null`.
    - `description`: opcional, texto de hasta 2000 caracteres, o `null`.
    - `effort_scale`: opcional, `"rpe"` o `"rir"`.
    - `internal_reminders_enabled`: opcional, booleano.
    - `rest_push_enabled`: opcional, booleano (aviso push al terminar el descanso durante un entreno; por defecto `false`).
    - `theme`: opcional, tema visual de las recompensas del árbol de logros: `"zenith"`, `"obsidiana"`, `"forja"`, `"monocromo"`, `"neon"` o `"void_gold"`, o `null`. La aplicación solo lo aplica si el nodo que lo da está desbloqueado.
    - `title`: opcional, título del árbol de logros que se muestra en el perfil (hasta 60 caracteres), o `null`.
    - `reminder_time`: opcional, hora `"HH:mm"`, o `null`.
    - `available_days`: opcional, array de enteros únicos entre 0 y 6 (0 domingo a 6 sábado), máximo 7 elementos, o `null`.
    - `reminder_days`: opcional, array de enteros únicos entre 0 y 6, máximo 7 elementos, o `null`.
  - Ejemplo de petición:
    ```json
    {
      "weight_unit": "kg",
      "distance_unit": "km",
      "weekly_workout_goal": 5,
      "available_days": [1, 2, 3, 5, 6],
      "height_cm": 178.5,
      "birth_date": "1995-06-15",
      "target_weight_kg": 75.0,
      "goal": "Ganancia de masa muscular y fuerza",
      "effort_scale": "rpe",
      "internal_reminders_enabled": false
    }
    ```
  - Respuesta HTTP 200 OK con los ajustes actualizados.
  - Errores: HTTP 401, HTTP 403, HTTP 422 (validación).

---

### Endpoints de ejercicios (`/api/v1/zenith/exercises`)

- `GET /api/v1/zenith/exercises`: catálogo de ejercicios visibles para el usuario autenticado (los 419 ejercicios del sistema: los 35 originales y los 384 de la biblioteca ilustrada de la aplicación, más los ejercicios propios no eliminados).
  - Parámetros de consulta:
    - `scope`: `"all"` (por defecto), `"system"`, `"custom"`.
    - `status`: `"active"` (por defecto), `"archived"`, `"all"`.
    - `muscle`: `"chest"`, `"back"`, `"legs"`, `"shoulders"`, `"arms"`, `"core"`, `"other"`.
    - `equipment`: `"barbell"`, `"dumbbell"`, `"cable"`, `"machine"`, `"bodyweight"`, `"other"`.
    - `search`: cadena de búsqueda de hasta 100 caracteres.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "id": "01928df7-7000-7000-8000-000000000001",
          "name": "PRESS DE BANCA",
          "muscle_code": "chest",
          "equipment_code": "barbell",
          "is_system": true,
          "is_active": true,
          "system_key": "bench-press",
          "created_at": "2026-10-14T10:00:00Z",
          "updated_at": "2026-10-14T10:00:00Z"
        }
      ]
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 422 (parámetros inválidos).

- `POST /api/v1/zenith/exercises`: crea un nuevo ejercicio propio. Límite de 500 ejercicios propios por cuenta (`max_custom_exercises`). Audita `zenith.exercise.created`.
  - Cuerpo JSON:
    - `name`: cadena obligatoria entre 1 y 100 caracteres.
    - `muscle_code`: código obligatorio (`chest`, `back`, `legs`, `shoulders`, `arms`, `core`, `other`).
    - `equipment_code`: código obligatorio (`barbell`, `dumbbell`, `cable`, `machine`, `bodyweight`, `other`).
    - `rest`: objeto opcional nullable con el descanso por tipo de serie (`W`, `R`, `F`, enteros de 15 a 600 segundos). Lo usa el temporizador de la aplicación si la rutina no define el suyo. El recurso completo lo devuelve en `rest`.
  - Ejemplo de petición:
    ```json
    {
      "name": "Press declinado con mancuernas",
      "muscle_code": "chest",
      "equipment_code": "dumbbell"
    }
    ```
  - Respuesta HTTP 201 Created con el recurso creado (`is_system: false`, `is_active: true`, `system_key: null`).
  - Errores: HTTP 401, HTTP 403, HTTP 422 (nombre duplicado para el mismo músculo y equipamiento, o límite superado).

- `GET /api/v1/zenith/exercises/{exercise}`: obtiene el detalle de un ejercicio.
  - Parámetros de ruta: `exercise` (UUIDv7).
  - Respuesta HTTP 200 OK con el recurso.
  - Errores: HTTP 401, HTTP 403, HTTP 404 (si no existe o si es un ejercicio propio de otro usuario).

- `PATCH /api/v1/zenith/exercises/{exercise}`: actualiza un ejercicio propio.
  - Parámetros de ruta: `exercise` (UUIDv7).
  - Cuerpo JSON: cualquier subconjunto no vacío de `name` (1..100), `muscle_code`, `equipment_code`, `is_active` (booleano), `rest` (como al crear; `null` lo borra).
  - Ejemplo de petición:
    ```json
    {
      "name": "Press declinado con mancuernas pesadas",
      "is_active": true
    }
    ```
  - Comportamiento de seguridad: si el ejercicio es del sistema (`owner_user_id IS NULL`), responde HTTP 403 Forbidden (`"Los ejercicios del sistema no se pueden modificar."`).
  - Respuesta HTTP 200 OK con el recurso actualizado.
  - Errores: HTTP 401, HTTP 403, HTTP 404 (si es ajeno o inexistente), HTTP 422 (duplicado).

- `DELETE /api/v1/zenith/exercises/{exercise}`: elimina o archiva un ejercicio propio.
  - Parámetros de ruta: `exercise` (UUIDv7).
  - Comportamiento:
    - Si es un ejercicio del sistema: responde HTTP 403 Forbidden (`"Los ejercicios del sistema no se pueden modificar."`).
    - Si el ejercicio está referenciado en huecos de rutinas (`zenith_routine_slot_options`): no se elimina; se archiva estableciendo `is_active = false`, audita `zenith.exercise.archived` y devuelve **HTTP 200 OK** con el recurso actualizado.
    - Si el ejercicio no está en uso: se aplica borrado lógico (`soft delete` con `deleted_at`), audita `zenith.exercise.deleted` y responde **HTTP 204 No Content**.
  - Errores: HTTP 401, HTTP 403, HTTP 404 (si es ajeno o inexistente).

---

### Endpoints de rutinas (`/api/v1/zenith/routines`)

- `GET /api/v1/zenith/routines`: lista resumida de rutinas del usuario autenticado ordenadas por nombre e id.
  - Parámetros de consulta: `status` (`"active"` [por defecto], `"archived"`, `"all"`) e `include` (opcional, solo `"slots"`: devuelve los documentos completos, iguales a `GET /routines/{id}`, sin `slots_count` ni `sets_count`; otro valor responde HTTP 422).
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "id": "01928df7-8000-7000-8000-000000000001",
          "name": "Torso Hipertrofia",
          "notes": "Énfasis en empujes y retracción escapular",
          "is_active": true,
          "version": 1,
          "created_at": "2026-10-14T10:00:00Z",
          "updated_at": "2026-10-14T10:00:00Z",
          "slots_count": 2,
          "sets_count": 3
        }
      ]
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 422.

- `POST /api/v1/zenith/routines`: crea una nueva rutina de entrenamiento. Límite de 200 rutinas por cuenta (`max_routines`). Audita `zenith.routine.created`.
  - Límites de validación: hasta 50 huecos (`max_slots_per_routine`), entre 1 y 11 opciones de ejercicios por hueco (principal y hasta 10 alternativas, `max_options_per_slot`), hasta 30 series por hueco (`max_sets_per_slot`), hasta 14 descensos en series descendentes (`max_drops_per_set`).
  - Restricciones: las opciones de ejercicio deben pertenecer a ejercicios visibles para el usuario (sistema o propios no eliminados; IDs ajenos devuelven 422). Series normales no pueden tener descensos (`planned_drops = 0`); series descendentes no pueden ser de calentamiento (`set_type <> 'W'`).
  - Campos de la aplicación: `rest` en la rutina (descanso por tipo de serie `W`/`R`/`F`, de 15 a 600 segundos). En cada serie, `entry` guarda los valores tal como se escribieron (`weight`, `reps`, `rpe`, `target_rpe`: texto de hasta 20 caracteres, por ejemplo `"8-10"`), y los campos numéricos son su interpretación. `drops` es la lista de objetivos de cada descenso (misma forma que `entry`): si se envía, fija `planned_drops` (que debe coincidir si también se envía) y solo se admite en dropset. Al reemplazar la rutina, lo que no se envía se borra, como el resto del documento.
  - Cuerpo JSON:
    ```json
    {
      "name": "Torso Fuerza e Hipertrofia",
      "notes": "Foco en empujes y tracción pesada",
      "slots": [
        {
          "notes": "Pausa controlada abajo",
          "options": [
            "01928df7-7000-7000-8000-000000000001",
            "01928df7-7000-7000-8000-000000000002"
          ],
          "sets": [
            {
              "set_type": "R",
              "set_kind": "normal",
              "planned_drops": 0,
              "target_weight_kg": 80.0,
              "target_reps": 8,
              "target_rpe": 8.0,
              "rest_seconds": 180
            }
          ]
        },
        {
          "notes": "Tracción pesada",
          "options": [
            "01928df7-7000-7000-8000-000000000011"
          ],
          "sets": [
            {
              "set_type": "F",
              "set_kind": "dropset",
              "planned_drops": 2,
              "target_weight_kg": 70.0,
              "target_reps": 10,
              "target_rpe": 10.0,
              "rest_seconds": 120
            }
          ]
        }
      ]
    }
    ```
  - Respuesta HTTP 201 Created con el detalle completo de la rutina (`version: 1`).
  - Errores: HTTP 401, HTTP 403, HTTP 422.

- `GET /api/v1/zenith/routines/{routine}`: detalle completo de una rutina con sus huecos, opciones y series.
  - Parámetros de ruta: `routine` (UUIDv7).
  - Respuesta HTTP 200 OK con el recurso `ZenithRoutineDetail`.
  - Errores: HTTP 401, HTTP 403, HTTP 404 (si es ajena o inexistente).

- `PUT /api/v1/zenith/routines/{routine}`: reemplazo integral de la rutina con control de concurrencia optimista.
  - Parámetros de ruta: `routine` (UUIDv7).
  - Requisito de versión (`version`): el cliente debe enviar el campo obligatorio `version` coincidente con la versión actual de la rutina en base de datos. Si difiere, la operación se cancela y responde HTTP 409 Conflict.
  - Conservación de identificadores:
    - En `slots.*.id` y `slots.*.sets.*.id`, el cliente puede enviar los UUIDs previamente existentes de los huecos y series.
    - El backend verifica que pertenezcan a esa rutina y los conserva actualizando sus posiciones y atributos, en lugar de destruirlos y recrearlos.
    - Si se envía un identificador ajeno, inválido o perteneciente a otra rutina, la petición se rechaza con HTTP 422 Unprocessable Entity.
    - Los huecos o series que existían previamente en base de datos pero se omiten en el payload enviado son eliminados automáticamente.
  - Incremento atómico: cada guardado exitoso incrementa `version` en 1. No genera auditoría.
  - Ejemplo de petición con versión y UUIDs existentes:
    ```json
    {
      "version": 1,
      "name": "Torso Fuerza e Hipertrofia",
      "notes": "Foco en empujes y tracción pesada (reordenado)",
      "slots": [
        {
          "id": "01928df7-8100-7000-8000-000000000002",
          "notes": "Tracción pesada en primera posición",
          "options": [
            "01928df7-7000-7000-8000-000000000011"
          ],
          "sets": [
            {
              "id": "01928df7-8300-7000-8000-000000000003",
              "set_type": "F",
              "set_kind": "dropset",
              "planned_drops": 2,
              "target_weight_kg": 70.0,
              "target_reps": 10,
              "target_rpe": 10.0,
              "rest_seconds": 120
            }
          ]
        },
        {
          "id": "01928df7-8100-7000-8000-000000000001",
          "notes": "Pausa controlada abajo",
          "options": [
            "01928df7-7000-7000-8000-000000000001"
          ],
          "sets": [
            {
              "id": "01928df7-8300-7000-8000-000000000001",
              "set_type": "R",
              "set_kind": "normal",
              "planned_drops": 0,
              "target_weight_kg": 80.0,
              "target_reps": 8,
              "target_rpe": 8.0,
              "rest_seconds": 180
            }
          ]
        }
      ]
    }
    ```
  - Respuesta HTTP 200 OK con la rutina actualizada y `version: 2`.
  - Respuesta HTTP 409 Conflict ante desincronización de versión:
    ```json
    {
      "message": "La rutina fue modificada por otra sesión. Recarga los cambios antes de guardar.",
      "data": {
        "current_version": 2
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 409, HTTP 422.

- `PATCH /api/v1/zenith/routines/{routine}`: archiva o recupera una rutina alternando `is_active`.
  - Parámetros de ruta: `routine` (UUIDv7).
  - Cuerpo JSON: `{"is_active": false}` (archivar) o `{"is_active": true}` (recuperar).
  - No altera el número de versión (`version`) ni genera auditoría.
  - Respuesta HTTP 200 OK con el recurso de la rutina.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 422.

- `POST /api/v1/zenith/routines/{routine}/duplicate`: clona una rutina existente.
  - Parámetros de ruta: `routine` (UUIDv7).
  - Comportamiento: genera una nueva rutina activa (`is_active: true`) con sufijo `" (copia)"` añadido al nombre, reinicia la versión a `version: 1`, y crea copias completas de todos los huecos, opciones y series con nuevos UUIDs independientes.
  - Valida el límite máximo de 200 rutinas. Audita `zenith.routine.created`.
  - Respuesta HTTP 201 Created con el detalle de la nueva rutina clonada.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 422 (si se supera el límite de 200 rutinas).

- `DELETE /api/v1/zenith/routines/{routine}`: eliminación lógica de una rutina.
  - Parámetros de ruta: `routine` (UUIDv7).
  - Aplica borrado lógico (`deleted_at`) sobre la rutina. Audita `zenith.routine.deleted`.
  - Respuesta HTTP 204 No Content.
  - Errores: HTTP 401, HTTP 403, HTTP 404.

---

### Endpoints de peso corporal (`/api/v1/zenith/body-weight`)

- `GET /api/v1/zenith/body-weight`: lista paginada del historial de peso por fecha descendente.
  - Parámetros de consulta:
    - `from`: fecha inicial en formato `YYYY-MM-DD`.
    - `to`: fecha final en formato `YYYY-MM-DD` (posterior o igual a `from`).
    - `per_page`: entero entre 1 y 200 (por defecto 50).
    - `page`: número de página (por defecto 1).
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "id": "01928df7-9000-7000-8000-000000000001",
          "log_date": "2026-10-14",
          "weight_kg": 78.0,
          "note": "En ayunas",
          "measured_at": "2026-10-14T07:15:00Z",
          "created_at": "2026-10-14T07:15:00Z",
          "updated_at": "2026-10-14T07:15:00Z"
        }
      ],
      "meta": {
        "current_page": 1,
        "per_page": 50,
        "total": 1,
        "last_page": 1
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 422.

- `GET /api/v1/zenith/body-weight/summary`: resumen estadístico del peso calculado por días naturales locales.
  - Calcula la última entrada (`latest`), cambio contra la anterior (`delta_kg`), días transcurridos (`days_since_latest`), media móvil de 7 días (`average_7d_kg`), cambio contra el inicio de mes natural (`month_delta_kg`), mínimo histórico (`min_kg`), máximo histórico (`max_kg`), peso objetivo configurado (`target_weight_kg`) y recuento total de registros (`entries_count`).
  - Respuesta HTTP 200 OK con el objeto `ZenithBodyWeightSummary`.
  - Errores: HTTP 401, HTTP 403.

- `PUT /api/v1/zenith/body-weight/{date}`: registra o actualiza el peso para un día concreto.
  - Parámetros de ruta: `date` (`YYYY-MM-DD`). Debe ser una fecha entre `1900-01-01` y hoy (evaluado según la zona horaria del usuario). Si es una fecha futura, devuelve HTTP 422 con `"La fecha no puede ser posterior a hoy."`.
  - Cuerpo JSON:
    - `weight_kg`: número decimal obligatorio entre 0.01 y 1000.00 (máximo 2 decimales).
    - `note`: texto opcional de hasta 1000 caracteres, o `null`.
    - `measured_at`: timestamp ISO 8601 opcional, o `null`.
  - Ejemplo de petición:
    ```json
    {
      "weight_kg": 78.0,
      "note": "En ayunas tras levantarse",
      "measured_at": "2026-10-14T07:15:00Z"
    }
    ```
  - Respuestas:
    - HTTP 201 Created si es una entrada nueva para ese día.
    - HTTP 200 OK si ya existía una entrada para ese día y se actualizó.
  - Errores: HTTP 401, HTTP 403, HTTP 422 (fecha futura, peso fuera de rango o fecha malformada).

- `DELETE /api/v1/zenith/body-weight/{date}`: elimina el pesaje de la fecha especificada.
  - Parámetros de ruta: `date` (`YYYY-MM-DD`).
  - Respuesta HTTP 204 No Content.
  - Errores: HTTP 401, HTTP 403, HTTP 404 (si no existe pesaje para ese día), HTTP 422 (fecha malformada).

### Endpoints de creatina (`/api/v1/zenith/creatine`)

Registro de los días en que se tomó. El día que no está en la lista no se tomó. Las horas del recordatorio y los periodos en que estuvo activado van en los ajustes (`creatine_enabled`, `creatine_time`, `creatine_last_time`, `creatine_periods`).

- `GET /api/v1/zenith/creatine`: lista paginada por fecha descendente, `{ date, time }`.
- `PUT /api/v1/zenith/creatine/{date}`: marca el día como tomado (`{ "time": "21:05" }`, opcional). Reenviarlo no duplica. HTTP 422 si la fecha es futura.
- `DELETE /api/v1/zenith/creatine/{date}`: el día queda como no tomado. HTTP 204 aunque no estuviera.

### Endpoints de salud diaria (`/api/v1/zenith/health/days`)

Resumen por día que la app Android de Zenith lee de Health Connect (pasos, sueño, pulso, oxígeno en sangre…). Un registro por cuenta y día local; la noche cuenta para el día en que te despiertas. Toda métrica es opcional.

- `GET /api/v1/zenith/health/days`: lista paginada por fecha descendente.
  - Parámetros: `from`, `to` (`YYYY-MM-DD`, inclusivos), `per_page` (1–400, por defecto 90), `page`.
  - Respuesta: `{ "data": [ZenithHealthDay], "meta": PaginationMeta }`.
- `PUT /api/v1/zenith/health/days`: guarda hasta 400 días de una vez (`{ "days": [...] }`). Fusiona como Firestore con merge: un campo que no viene se conserva y uno a `null` se borra (`sleep: null` borra todo el bloque de sueño).
  - Cada día: `date` (obligatoria, hasta mañana en la zona de la cuenta, sin repetir), `steps`, `distance_km`, `active_kcal`, `heart_rate {avg,min,max}`, `resting_heart_rate`, `hrv_ms`, `spo2 {avg,min}`, `respiratory_rate`, `vo2max`, `sleep {minutes, in_bed_minutes, deep_minutes, rem_minutes, light_minutes, awake_minutes, start, end}`.
  - Rangos: pasos 0–200000; distancia 0–500 km (2 decimales); calorías 0–20000; pulso 20–250; reposo 20–200; VFC 1–500 ms; SpO2 50–100 % (1 decimal); respiración 3–80 (1 decimal); VO2 máx. 5–100 (1 decimal); minutos de sueño 0–1440 (en cama hasta 2880); `start`/`end` en ISO 8601 con zona (se devuelven en UTC).
  - Respuesta HTTP 200: `{ "data": [ZenithHealthDay] }` con los días tal como quedan guardados.
  - Errores: HTTP 401, HTTP 403, HTTP 422 (clave desconocida, valor fuera de rango, día repetido o futuro).
- `DELETE /api/v1/zenith/health/days/{date}`: borra un día. HTTP 204; HTTP 404 si no existe; HTTP 422 si la fecha está mal escrita.

Tiempo real: cada escritura avisa con `resource.changed` (app `zenith`, recurso `health`).

### Series por minuto, fases del sueño y salud de cada entreno

Series de Health Connect (24/7) agrupadas por minuto en UTC, en `zenith_health_minutes`: `heart_rate`, `hrv`, `spo2`, `respiratory_rate` (media del minuto) y `steps`, `active_kcal` (suma del minuto).

- `PUT /api/v1/zenith/health/minutes`: `{ "series": [{ "metric": "heart_rate", "points": [["2026-12-18T10:31:00Z", 72, 68, 77, 6], ...] }] }`. Cada punto es `[instante, valor, mínimo?, máximo?, muestras?]`; el instante se redondea al minuto y un minuto repetido se sustituye. Hasta 20000 puntos por petición. Rangos: pulso 20–250, HRV 1–500, SpO2 50–100, respiración 3–80, pasos 0–5000 y kcal 0–500 por minuto. HTTP 200 `{ "data": { "saved": { "heart_rate": 1440 } } }`; HTTP 422 con los puntos no válidos.
- `GET /api/v1/zenith/health/minutes?metric=&from=&to=&bucket=`: tramos de `bucket` minutos (1–1440, por defecto 1) entre dos instantes ISO; como mucho 20000 tramos. Cada tramo: `{ t, value, min, max, samples }` (media ponderada; en pasos y kcal, suma y `min`/`max` nulos).
- `PUT /api/v1/zenith/health/sleep-stages`: `{ from, to, stages: [{ start, end, stage }] }` sustituye las fases que empiezan en `[from, to)`. Fases: `in_bed`, `asleep`, `awake`, `light`, `deep`, `rem`.
- `GET /api/v1/zenith/health/sleep-stages?from=&to=`: fases que se solapan con el rango.
- `GET /api/v1/zenith/health/workouts?workout_id=|from=&to=&limit=`: cada entreno terminado (del más reciente; `limit` 1–30, por defecto 5) con `heart_rate {avg,min,max,minutes_with_data,coverage_pct}`, `zones` (minutos en Z1–Z5 sobre el pulso máximo por edad, 208 − 0,7 × edad, o el máximo registrado en 180 días si es mayor), `curve` (`[minuto, lpm]`, hasta 90 puntos), `recovery` (pico de los últimos 5 minutos frente a la media 1–3 minutos después), `steps`, `active_kcal` y `day` (sueño, reposo y HRV de ese día).

---

### Formas de los recursos de entrenamientos y estadísticas

#### Sesión de entrenamiento completa (`ZenithWorkout`)
```json
{
  "id": "01928df7-a000-7000-8000-000000000001",
  "session_type": "strength",
  "name": "Torso Hipertrofia",
  "local_date": "2026-10-14",
  "started_at": "2026-10-14T10:00:00.000000Z",
  "completed_at": "2026-10-14T11:05:00.000000Z",
  "duration_seconds": 3900,
  "cardio": null,
  "status": "completed",
  "notes": "Buenas sensaciones generales",
  "effort_scale": "rpe",
  "routine_id": "01928df7-8000-7000-8000-000000000001",
  "cancelled_at": null,
  "version": 2,
  "total_volume_kg": 2450.0,
  "completed_sets_count": 3,
  "exercises": [
    {
      "id": "01928df7-a100-7000-8000-000000000001",
      "position": 0,
      "exercise_id": "01928df7-7000-7000-8000-000000000001",
      "routine_slot_id": "01928df7-8100-7000-8000-000000000001",
      "name": "PRESS DE BANCA",
      "muscle_code": "chest",
      "equipment_code": "barbell",
      "notes": "Pausa en el pecho",
      "sets": [
        {
          "id": "01928df7-a200-7000-8000-000000000001",
          "position": 0,
          "weight_kg": 80.0,
          "reps": 8,
          "rpe": 8.0,
          "target_rpe": 8.0,
          "set_type": "R",
          "set_kind": "normal",
          "completed_at": "2026-10-14T10:15:00.000000Z",
          "routine_set_id": "01928df7-8300-7000-8000-000000000001",
          "drops": []
        },
        {
          "id": "01928df7-a200-7000-8000-000000000002",
          "position": 1,
          "weight_kg": 70.0,
          "reps": 10,
          "rpe": 10.0,
          "target_rpe": 10.0,
          "set_type": "F",
          "set_kind": "dropset",
          "completed_at": "2026-10-14T10:25:00.000000Z",
          "routine_set_id": "01928df7-8300-7000-8000-000000000002",
          "drops": [
            {
              "id": "01928df7-a300-7000-8000-000000000001",
              "position": 0,
              "weight_kg": 50.0,
              "reps": 6,
              "rpe": 10.0,
              "target_rpe": null
            }
          ]
        }
      ]
    }
  ],
  "created_at": "2026-10-14T10:00:00.000000Z",
  "updated_at": "2026-10-14T11:05:00.000000Z"
}
```

#### Resumen de sesión de entrenamiento (`ZenithWorkoutSummary`)
```json
{
  "id": "01928df7-a000-7000-8000-000000000001",
  "session_type": "strength",
  "name": "Torso Hipertrofia",
  "local_date": "2026-10-14",
  "started_at": "2026-10-14T10:00:00.000000Z",
  "completed_at": "2026-10-14T11:05:00.000000Z",
  "duration_seconds": 3900,
  "cardio": null,
  "total_volume_kg": 2450.0,
  "completed_sets_count": 3,
  "exercises_count": 1
}
```

#### Historial de ejercicio (`ZenithExerciseHistory`)
```json
{
  "workout_id": "01928df7-a000-7000-8000-000000000001",
  "local_date": "2026-10-14",
  "sets": [
    {
      "id": "01928df7-a200-7000-8000-000000000001",
      "position": 0,
      "weight_kg": 80.0,
      "reps": 8,
      "rpe": 8.0,
      "target_rpe": 8.0,
      "set_type": "R",
      "set_kind": "normal",
      "completed_at": "2026-10-14T10:15:00.000000Z",
      "routine_set_id": "01928df7-8300-7000-8000-000000000001",
      "drops": []
    }
  ],
  "volume_kg": 640.0,
  "best_set": {
    "weight_kg": 80.0,
    "reps": 8,
    "estimated_1rm_kg": 99.31
  }
}
```

#### Marca personal por ejercicio (`ZenithPersonalBest`)
```json
{
  "exercise": {
    "id": "01928df7-7000-7000-8000-000000000001",
    "name": "PRESS DE BANCA",
    "muscle_code": "chest",
    "equipment_code": "barbell",
    "is_system": true,
    "is_active": true
  },
  "max_weight_kg": 100.0,
  "max_weight_reps": 5,
  "max_weight_date": "2026-10-14",
  "max_estimated_1rm_kg": 112.5,
  "max_estimated_1rm_date": "2026-10-14",
  "calculated_at": "2026-10-14T11:05:00.000000Z"
}
```

#### Resumen estadístico (`ZenithStatsSummary`)
```json
{
  "workouts_count": 12,
  "strength_count": 10,
  "cardio_count": 2,
  "training_days_count": 11,
  "total_volume_kg": 28450.0,
  "completed_sets_count": 48,
  "effective_sets_count": 36,
  "total_duration_seconds": 43200,
  "cardio_distance_meters": 10000,
  "by_muscle": [
    {
      "muscle_code": "chest",
      "effective_sets_count": 12,
      "volume_kg": 11200.0
    },
    {
      "muscle_code": "back",
      "effective_sets_count": 14,
      "volume_kg": 12400.0
    }
  ],
  "by_week": [
    {
      "week_start": "2026-10-05",
      "workouts_count": 4,
      "training_days_count": 4,
      "total_volume_kg": 9800.0
    },
    {
      "week_start": "2026-10-12",
      "workouts_count": 3,
      "training_days_count": 3,
      "total_volume_kg": 8650.0
    }
  ]
}
```

---

### Conceptos y reglas de dominio de entrenamientos

- **Una sola sesión en curso (HTTP 409)**:
  - Cada cuenta de usuario puede tener como máximo **una única sesión con estado `in_progress`** a la vez.
  - La restricción se impone a nivel transaccional bajo bloqueo pesimista (`User::query()->lockForUpdate()`) y en la base de datos mediante el índice único parcial `CREATE UNIQUE INDEX zenith_workouts_one_in_progress_index ON zenith_workouts (user_id) WHERE status = 'in_progress'`.
  - Si se intenta iniciar una nueva sesión (`POST /api/v1/zenith/workouts`) cuando ya existe una en curso, la API responde **HTTP 409 Conflict** (`WorkoutAlreadyInProgress`):
    ```json
    {
      "message": "Ya hay un entrenamiento en curso.",
      "data": {
        "workout_id": "01928df7-a000-7000-8000-000000000001"
      }
    }
    ```
  - Para abrir otra sesión, la sesión activa debe ser completada (`complete`), cancelada (`cancel`) o eliminada (`destroy` tras cancelarla).

- **Guardado del documento completo con versión (HTTP 409)**:
  - Las modificaciones de un entrenamiento (`PUT /api/v1/zenith/workouts/{workout}`) envían el documento completo de la sesión junto con el campo obligatorio `version` (entero).
  - Control de concurrencia optimista: si la versión proporcionada por el cliente no coincide con la versión persistida en la base de datos, la operación se cancela y responde **HTTP 409 Conflict** (`WorkoutVersionConflict`):
    ```json
    {
      "message": "El entrenamiento ha cambiado. Recarga la versión actual.",
      "data": {
        "current_version": 2
      }
    }
    ```
  - Cada guardado exitoso incrementa atómicamente la versión (`version + 1`).
  - Conservación de identificadores: el cliente puede enviar los UUIDs previamente existentes de ejercicios (`exercises.*.id`), series principales (`sets.*.id`) y descensos (`drops.*.id`). El backend valida su pertenencia a la jerarquía y los conserva, actualizando posiciones ordinales mediante una fase intermedia negativa (`-position - 1`) que previene colisiones con los índices únicos. Los elementos omitidos en el payload son eliminados.

- **Series completadas y marca temporal (`completed_at`)**:
  - Una serie principal se considera completada si tiene un número de repeticiones estrictamente positivo (`reps > 0`).
  - En cada serie completada:
    - Si el cliente envía `completed_at` (timestamp ISO 8601), se valida y almacena en UTC.
    - Si la serie ya estaba completada con anterioridad y no se envía un nuevo timestamp, se preserva el valor existente.
    - Si la serie se completa por primera vez y no se envía timestamp, se asigna automáticamente el instante del guardado (`now()`).
    - Si `reps` es nulo o menor o igual que cero, `completed_at` se limpia a `null`.
  - El campo `completed_sets_count` en el documento del entrenamiento y en los listados contabiliza únicamente las series principales con `reps > 0`.

- **Series descendentes (`dropset`) y descensos**:
  - Una serie con `set_kind = 'dropset'` puede contener un array `drops` de hasta 14 descensos (`max_drops_per_set`).
  - Cada descenso se almacena como una fila en `zenith_workout_sets` con `parent_set_id` apuntando a la serie principal.
  - Reglas de integridad: una serie de calentamiento (`set_type = 'W'`) no puede ser descendente; una serie normal (`set_kind = 'normal'`) no puede incluir descensos. Los descensos heredan el `set_type` de la serie principal (`'R'` o `'F'`), tienen `set_kind = 'normal'` y no poseen `completed_at` individual.

- **Limpieza al terminar la sesión (`CleanCompletedWorkout`)**:
  - Al completar un entrenamiento (`POST /api/v1/zenith/workouts/{workout}/complete`) o al registrar un entrenamiento pasado (`POST /api/v1/zenith/workouts/log`):
    1. Se eliminan todas las series principales incompletas (`reps IS NULL` o `reps <= 0`).
    2. Se eliminan los descensos completamente vacíos (sin peso, sin repeticiones y sin RPE); se conservan descensos anotados parcialmente.
    3. Se eliminan los ejercicios que se hayan quedado sin ninguna serie (`whereDoesntHave('allSets')`).
    4. Se verifica que exista al menos una serie principal completada; en caso contrario, la operación se rechaza con **HTTP 422 Unprocessable Entity** (`"No hay ninguna serie completada."`).
    5. Se compactan y renumeran contiguamente desde 0 las posiciones (`position`) de los ejercicios restantes, de sus series principales y de sus descensos.

- **Fecha local del entrenamiento (`local_date`)**:
  - Campo de fecha (`DATE`, `YYYY-MM-DD`) derivado en el inicio de la sesión a partir de `started_at` convertido a la zona horaria del usuario (`UserPreference::forUser($user->id)->timezone`).
  - Inmutable: cambiar la zona horaria de la cuenta con posterioridad no reescribe la fecha local almacenada.
  - Es el valor canónico para filtros de calendario, agrupaciones semanales de estadísticas y cálculo de rachas.

- **Cálculo de volumen (`total_volume_kg`)**:
  - En cada serie o descenso individual: `volumen = (weight_kg > 0 AND reps > 0) ? round(weight_kg * reps, 2) : 0.0`.
  - El volumen de un ejercicio es la suma de los volúmenes de todas sus series y descensos.
  - El volumen total del entrenamiento (`total_volume_kg`) es la suma de los volúmenes de todos sus ejercicios, redondeada a dos decimales.

- **Fórmula de 1RM estimada (repetición máxima)**:
  - Implementada en `EstimatedOneRepMax::calculate(float $weight, int $reps): float`.
  - Si `weight <= 0` o `reps <= 0`, devuelve `0.0`.
  - Si `reps === 1`, devuelve `weight`.
  - Si `reps > 1`, aplica la fórmula de **Brzycki** acotando las repeticiones a un máximo de 30:
    $$\text{1RM} = \text{peso} \times \frac{36}{37 - \min(\text{reps}, 30)}$$
  - El cálculo opera en centésimas enteras de kilogramo con redondeo simétrico (*half-up*):
    `$hundredths = (int) round($weight * 100, 0, PHP_ROUND_HALF_UP);`
    `$denominator = 37 - min($reps, 30);`
    `$rounded = intdiv($hundredths * 36 * 2 + $denominator, $denominator * 2);`
    `return $rounded / 100;`

- **Marcas personales como proyección materializada y reconstruible**:
  - Las mejores marcas se persisten en `zenith_personal_best_projections` (`max_weight_kg`, `max_weight_reps`, `max_estimated_1rm_kg`, etc.).
  - Son una **proyección derivada**: la verdad canónica reside en las series completadas de `zenith_workout_sets`.
  - Solo computan series efectivas: principales (`parent_set_id IS NULL`), no de calentamiento (`set_type <> 'W'`), con peso y repeticiones mayores que cero, pertenecientes a sesiones completadas (`status = 'completed'`).
  - Se recalculan automáticamente para los ejercicios afectados al completar, registrar, editar o eliminar una sesión.
  - El endpoint `POST /api/v1/zenith/personal-bests/rebuild` (con límite estricto `throttle:sensitive`) permite reconstruir de forma idempotente todas las marcas personales de la cuenta escaneando el historial completo bajo bloqueo pesimista del usuario.

---

### Endpoints de entrenamientos (`/api/v1/zenith/workouts`)

- `GET /api/v1/zenith/workouts`: lista paginada del historial de sesiones completadas del usuario autenticado ordenadas por fin e id descendentes (`completed_at DESC, id DESC`).
  - Parámetros de consulta:
    - `per_page`: entero entre 1 y 100 (por defecto 20).
    - `page`: número de página (entero >= 1).
    - `session_type`: opcional, `"strength"` o `"cardio"`.
    - `from`: opcional, fecha inicial `"YYYY-MM-DD"`.
    - `to`: opcional, fecha final `"YYYY-MM-DD"` (posterior o igual a `from`).
    - `routine_id`: opcional, UUID de rutina base.
    - `exercise_id`: opcional, UUID de ejercicio contenido en la sesión.
    - `include`: opcional, `"exercises"` devuelve documentos completos (los mismos campos que `GET /workouts/{workout}`) en vez de resúmenes. Así la aplicación carga todo el historial a 100 sesiones por petición.
    - `updated_since`: opcional, fecha-hora ISO 8601; solo sesiones cambiadas desde ese instante. No informa de borrados: para detectarlos hay que comparar con el listado completo.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "id": "01928df7-a000-7000-8000-000000000001",
          "session_type": "strength",
          "name": "Torso Hipertrofia",
          "local_date": "2026-10-14",
          "started_at": "2026-10-14T10:00:00.000000Z",
          "completed_at": "2026-10-14T11:05:00.000000Z",
          "duration_seconds": 3900,
          "cardio": null,
          "routine_id": null,
          "routine_name": "Torso",
          "client_id": "q1w2e3r4t5y6u7i8o9p0",
          "version": 2,
          "updated_at": "2026-10-14T11:06:00.000000Z",
          "total_volume_kg": 2450.0,
          "completed_sets_count": 3,
          "exercises_count": 1
        }
      ],
      "meta": {
        "current_page": 1,
        "per_page": 20,
        "total": 1,
        "last_page": 1
      }
    }
    ```
  - Errores: HTTP 401 (sin sesión), HTTP 403 (sin aplicación activada), HTTP 422 (filtros inválidos).

- `POST /api/v1/zenith/workouts`: inicia una nueva sesión de entrenamiento de fuerza en curso.
  - Bloqueo de concurrencia: bloquea la fila del usuario (`lockForUpdate`). Si ya existe una sesión con `status = 'in_progress'`, responde HTTP 409 Conflict con el ID de la sesión activa.
  - Precarga de rutina: si se envía `routine_id`, copia en orden los ejercicios principales de cada hueco, generando sus instantáneas inmutables del catálogo, las series planificadas con su peso objetivo y los descensos vacíos (`drops`).
  - Límites: máximo 50 ejercicios por entrenamiento (`max_exercises_per_workout`), 30 series por ejercicio (`max_sets_per_exercise`), 14 descensos por serie (`max_drops_per_set`) y hora de inicio no anterior a 12 horas (`max_workout_hours`).
  - Cuerpo JSON:
    - `name`: opcional, cadena de hasta 200 caracteres (se aplica trim; por defecto el nombre de la rutina o `"Entrenamiento"`).
    - `routine_id`: opcional, UUID nullable.
    - `started_at`: opcional, timestamp ISO 8601 pasado y dentro de las últimas 12 horas (por defecto `now()`).
  - Ejemplo de petición:
    ```json
    {
      "name": "Torso Fuerza e Hipertrofia",
      "routine_id": "01928df7-8000-7000-8000-000000000001",
      "started_at": "2026-10-14T10:00:00Z"
    }
    ```
  - Respuesta HTTP 201 Created con el recurso `ZenithWorkout` (`status: "in_progress"`, `version: 1`, `duration_seconds: null`).
  - Respuesta HTTP 409 Conflict si ya hay una sesión en curso:
    ```json
    {
      "message": "Ya hay un entrenamiento en curso.",
      "data": {
        "workout_id": "01928df7-a000-7000-8000-000000000001"
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 409, HTTP 422.

- `GET /api/v1/zenith/workouts/current`: obtiene la sesión de entrenamiento actualmente en curso del usuario, con todos sus ejercicios y series precargados, o `null` si no existe ninguna.
  - Respuesta HTTP 200 OK con `{ "data": ZenithWorkout }` o `{ "data": null }`.
  - Errores: HTTP 401, HTTP 403.

- `GET /api/v1/zenith/workouts/{workout}`: obtiene el documento completo de una sesión de entrenamiento por su UUID.
  - Parámetros de ruta: `workout` (UUIDv7).
  - Respuesta HTTP 200 OK con `{ "data": ZenithWorkout }`.
  - Errores: HTTP 401, HTTP 403, HTTP 404 (si no existe o pertenece a otro usuario).

- `PUT /api/v1/zenith/workouts/{workout}`: guardado y reemplazo completo del documento de un entrenamiento de fuerza con control de concurrencia optimista (`version`).
  - Parámetros de ruta: `workout` (UUIDv7).
  - Restricciones de estado: solo admisible en entrenamientos de tipo `"strength"` y con estado distinto de `"cancelled"`. En caso contrario responde HTTP 409 Conflict (`"Este entrenamiento no admite un documento de fuerza."`).
  - Sesión terminada: al corregir una sesión con estado `"completed"` debe quedar al menos una serie completada; si no, responde HTTP 422 en `exercises` y no cambia nada.
  - Control de versión: requiere enviar el campo obligatorio `version`. Si no coincide con la versión en base de datos, responde HTTP 409 Conflict (`WorkoutVersionConflict`).
  - Conservación de entidades: valida que los UUIDs enviados en `exercises.*.id`, `sets.*.id` y `drops.*.id` pertenezcan a la jerarquía de la sesión. Los conserva actualizando sus posiciones y atributos; los elementos omitidos son eliminados.
  - Reglas de validación:
    - No permite cambiar el `exercise_id` de un ejercicio ya persistido (HTTP 422).
    - Asigna `completed_at` en series con `reps > 0` (el timestamp enviado o el actual en UTC).
    - Series de calentamiento (`W`) no admiten descensos; series normales no pueden tener descensos.
  - Si la sesión ya estaba completada (`status = 'completed'`), recalcula las marcas de los ejercicios afectados.
  - Fin de una sesión terminada: `completed_at` opcional cambia la hora de fin (pasada, posterior al inicio y dentro de 12 horas de duración); se puede mover junto con `started_at`. En una sesión en curso responde HTTP 422 (se termina con `/complete`).
  - `routine_name` opcional cambia el nombre de rutina guardado en la sesión.
  - Incrementa `version` en 1. No genera auditoría.
  - Ejemplo de petición:
    ```json
    {
      "version": 1,
      "name": "Torso Hipertrofia",
      "notes": "Buen calentamiento y congestión",
      "started_at": "2026-10-14T10:00:00Z",
      "exercises": [
        {
          "id": "01928df7-a100-7000-8000-000000000001",
          "exercise_id": "01928df7-7000-7000-8000-000000000001",
          "notes": "Pausa en el pecho",
          "sets": [
            {
              "id": "01928df7-a200-7000-8000-000000000001",
              "set_type": "R",
              "set_kind": "normal",
              "weight_kg": 80.0,
              "reps": 8,
              "rpe": 8.0,
              "target_rpe": 8.0
            },
            {
              "id": "01928df7-a200-7000-8000-000000000002",
              "set_type": "F",
              "set_kind": "dropset",
              "weight_kg": 70.0,
              "reps": 10,
              "rpe": 10.0,
              "target_rpe": 10.0,
              "drops": [
                {
                  "weight_kg": 50.0,
                  "reps": 6,
                  "rpe": 10.0
                }
              ]
            }
          ]
        }
      ]
    }
    ```
  - Respuesta HTTP 200 OK con el recurso `ZenithWorkout` actualizado y `version: 2`.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 409, HTTP 422.

- `POST /api/v1/zenith/workouts/{workout}/complete`: finaliza un entrenamiento de fuerza en curso, limpiando el documento, recalculando marcas y auditando la acción.
  - Parámetros de ruta: `workout` (UUIDv7).
  - Restricciones: la sesión debe tener `status = "in_progress"` y `session_type = "strength"`. Si no, responde HTTP 409 Conflict.
  - Control de versión: valida el campo obligatorio `version`; ante desincronización responde HTTP 409 Conflict.
  - Cuerpo JSON:
    - `version`: entero obligatorio (`>= 1`).
    - `completed_at`: timestamp ISO 8601 opcional (por defecto `now()`; debe ser posterior o igual a `started_at` y respetar la duración máxima de 12 horas).
  - Proceso de finalización:
    1. Ejecuta `CleanCompletedWorkout`: purga series principales con repeticiones no anotadas o nulas, descensos vacíos y ejercicios sin series; compacta posiciones contiguamente desde 0; exige al menos una serie principal completada (si no, HTTP 422 `"No hay ninguna serie completada."`).
    2. Cambia `status = 'completed'`, fija `completed_at` e incrementa `version`.
    3. Actualiza `zenith_personal_best_projections` para los ejercicios realizados.
    4. Audita `zenith.workout.completed` con metadatos vacíos.
  - Ejemplo de petición:
    ```json
    {
      "version": 2,
      "completed_at": "2026-10-14T11:05:00Z"
    }
    ```
  - Respuesta HTTP 200 OK con el documento limpio y las marcas batidas:
    ```json
    {
      "data": {
        "id": "01928df7-a000-7000-8000-000000000001",
        "session_type": "strength",
        "status": "completed",
        "name": "Torso Hipertrofia",
        "local_date": "2026-10-14",
        "started_at": "2026-10-14T10:00:00.000000Z",
        "completed_at": "2026-10-14T11:05:00.000000Z",
        "duration_seconds": 3900,
        "version": 3,
        "total_volume_kg": 2450.0,
        "completed_sets_count": 3,
        "exercises": [ ... ]
      },
      "meta": {
        "personal_bests": [
          {
            "exercise_id": "01928df7-7000-7000-8000-000000000001",
            "name": "PRESS DE BANCA",
            "kind": "max_weight",
            "value_kg": 80.0,
            "previous_value_kg": 75.0
          }
        ]
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 409, HTTP 422.

- `POST /api/v1/zenith/workouts/{workout}/cancel`: cancela un entrenamiento que se encontraba en curso.
  - Parámetros de ruta: `workout` (UUIDv7).
  - Cuerpo JSON: Vacío.
  - Comportamiento: solo permitido si `status === 'in_progress'`. Establece `status = 'cancelled'`, asigna `cancelled_at = now()`, incrementa `version` y audita `zenith.workout.cancelled`. Si ya estaba completado o cancelado, responde HTTP 409 Conflict.
  - Respuesta HTTP 200 OK con el recurso actualizado (`status: "cancelled"`).
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 409.

- `POST /api/v1/zenith/workouts/log`: registra un entrenamiento de fuerza pasado ya finalizado en una única llamada atómica.
  - Cuerpo JSON: idéntico al de reemplazo de entrenamiento, pero:
    - `started_at`: timestamp ISO 8601 obligatorio.
    - `completed_at`: timestamp ISO 8601 obligatorio (posterior a `started_at` y duración máxima de 12 horas).
    - `routine_id`: UUID opcional nullable.
    - `routine_name`: texto opcional (hasta 200); por defecto, el nombre de la rutina de `routine_id`. Se conserva aunque la rutina cambie de nombre o se borre.
    - `client_id`: opcional, de 1 a 128 caracteres `[A-Za-z0-9_-]`. Si la cuenta ya tiene una sesión con ese valor, responde HTTP 200 con ella sin crear otra (reintentos de la cola sin conexión). La importación de Firestore lo rellena con el id del documento original.
    - `replaces`: lista opcional de hasta 10 UUID de entrenamientos que este sustituye (la fusión de la aplicación, que elige ella misma cada serie). Se borran en la misma transacción, con sus marcas y cumplimiento recalculados; si alguno no existe (HTTP 404) o está en curso (HTTP 409), no se guarda nada. Con un `client_id` repetido se devuelve la sesión ya registrada sin borrar nada.
    - No se envía `version` (se inicializa en versión 1).
  - Aplica `CleanCompletedWorkout`, exige al menos una serie principal completada (HTTP 422), recalcula marcas personales y audita `zenith.workout.logged`.
  - Ejemplo de petición:
    ```json
    {
      "name": "Sesión pasada de piernas",
      "notes": "Entrenamiento de ayer",
      "started_at": "2026-10-13T18:00:00Z",
      "completed_at": "2026-10-13T19:15:00Z",
      "exercises": [
        {
          "exercise_id": "01928df7-7000-7000-8000-000000000003",
          "sets": [
            {
              "set_type": "R",
              "set_kind": "normal",
              "weight_kg": 100.0,
              "reps": 5,
              "rpe": 8.5
            }
          ]
        }
      ]
    }
    ```
  - Respuesta HTTP 201 Created con el recurso `ZenithWorkout` (`status: "completed"`).
  - Errores: HTTP 401, HTTP 403, HTTP 422.

- `POST /api/v1/zenith/workouts/cardio`: registra una sesión de ejercicio cardiovascular.
  - Cuerpo JSON:
    - `activity_type`: obligatorio, código de actividad (`treadmill`, `running`, `cycling`, `stationary_bike`, `rowing`, `elliptical`, `walking`, `other`).
    - `started_at`: timestamp ISO 8601 obligatorio (pasado; sin límite de antigüedad, también al corregir).
    - `duration_seconds`: entero obligatorio (entre 1 y 43200 segundos [12 horas]).
    - `client_id`: opcional, igual que en `POST /workouts/log` (HTTP 200 con la sesión existente si se repite).
    - `distance_meters`: entero opcional nullable (metros recorridos, >= 0).
    - `calories`: entero opcional nullable (kcal, >= 0).
    - `average_heart_rate`: entero corto opcional nullable (ppm, entre 20 y 260).
    - `steps`: entero opcional nullable (recuento de pasos, >= 0).
    - `notes`: texto opcional nullable (hasta 5000 caracteres).
  - Comportamiento:
    - Crea la sesión con `session_type = 'cardio'`, `status = 'completed'`, nombre `"Cardio: " . etiqueta`, calcula `completed_at = started_at + duration_seconds` y persiste `zenith_cardio_details`.
    - Audita `zenith.workout.logged` con metadatos vacíos.
  - Ejemplo de petición:
    ```json
    {
      "activity_type": "running",
      "started_at": "2026-10-14T08:00:00Z",
      "duration_seconds": 2100,
      "distance_meters": 6200,
      "calories": 380,
      "average_heart_rate": 152,
      "steps": 5100,
      "notes": "Carrera matutina al aire libre"
    }
    ```
  - Respuesta HTTP 201 Created con el recurso `ZenithWorkout` con su bloque `cardio` poblado:
    ```json
    {
      "data": {
        "id": "01928df7-b000-7000-8000-000000000001",
        "session_type": "cardio",
        "name": "Cardio: Correr",
        "local_date": "2026-10-14",
        "started_at": "2026-10-14T08:00:00.000000Z",
        "completed_at": "2026-10-14T08:35:00.000000Z",
        "duration_seconds": 2100,
        "cardio": {
          "activity_type": "running",
          "duration_seconds": 2100,
          "distance_meters": 6200,
          "calories": 380,
          "average_heart_rate": 152,
          "steps": 5100
        },
        "status": "completed",
        "notes": "Carrera matutina al aire libre",
        "effort_scale": "rpe",
        "routine_id": null,
        "cancelled_at": null,
        "version": 1,
        "total_volume_kg": 0.0,
        "completed_sets_count": 0,
        "exercises": []
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 422.

- `PUT /api/v1/zenith/workouts/{workout}/cardio`: corrige o actualiza una sesión de cardio completada existente con control de concurrencia optimista (`version`).
  - Parámetros de ruta: `workout` (UUIDv7).
  - Cuerpo JSON: mismos campos que la creación de cardio, añadiendo `version` (entero obligatorio `>= 1`).
  - Comportamiento:
    - Exige que el entrenamiento sea de tipo `"cardio"` y esté `"completed"`; en otro caso responde HTTP 409 Conflict.
    - Valida `version`; ante discrepancia responde HTTP 409 Conflict (`WorkoutVersionConflict`).
    - Actualiza el inicio, fin, notas y métricas en `zenith_cardio_details` e incrementa `version`. No genera auditoría.
  - Respuesta HTTP 200 OK con el recurso actualizado.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 409, HTTP 422.

- `DELETE /api/v1/zenith/workouts/{workout}`: elimina un entrenamiento completado o cancelado.
  - Parámetros de ruta: `workout` (UUIDv7).
  - Comportamiento:
    - Si el entrenamiento se encuentra en curso (`status === 'in_progress'`), rechaza la petición con **HTTP 409 Conflict** (`"El entrenamiento en curso se debe cancelar antes de borrarlo."`).
    - Elimina la sesión en cascada de la base de datos (`zenith_workouts`, ejercicios, series y detalles de cardio).
    - Recalcula automáticamente las marcas personales de todos los ejercicios afectados (`RebuildPersonalBests`).
    - Audita `zenith.workout.deleted` con metadatos vacíos.
  - Respuesta HTTP 204 No Content.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 409.

---

### Endpoints de historial por ejercicio, marcas y estadísticas

- `GET /api/v1/zenith/exercises/{exercise}/history`: historial paginado de sesiones completadas en las que participó un ejercicio específico, ordenadas por fin e id descendentes (`completed_at DESC, id DESC`).
  - Parámetros de ruta: `exercise` (UUIDv7). Debe pertenecer a los ejercicios visibles del usuario (catálogo del sistema o propio no eliminado). Si no existe o es ajeno, responde HTTP 404.
  - Parámetros de consulta:
    - `per_page`: entero entre 1 y 50 (por defecto 10).
    - `page`: número de página (entero >= 1).
  - Comportamiento:
    - Agrupa todas las series del ejercicio dentro de cada entrenamiento en orden de documento (incluso si el ejercicio figuraba en múltiples huecos de la misma sesión).
    - Calcula el volumen total levantado en el ejercicio para esa sesión (`volume_kg`).
    - Determina la mejor serie de la sesión (`best_set`) evaluando la mayor 1RM estimada (Brzycki) entre todas las series efectivas no de calentamiento con peso y repeticiones mayores que cero.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "workout_id": "01928df7-a000-7000-8000-000000000001",
          "local_date": "2026-10-14",
          "sets": [
            {
              "id": "01928df7-a200-7000-8000-000000000001",
              "position": 0,
              "weight_kg": 80.0,
              "reps": 8,
              "rpe": 8.0,
              "target_rpe": 8.0,
              "set_type": "R",
              "set_kind": "normal",
              "completed_at": "2026-10-14T10:15:00.000000Z",
              "routine_set_id": "01928df7-8300-7000-8000-000000000001",
              "drops": []
            }
          ],
          "volume_kg": 640.0,
          "best_set": {
            "weight_kg": 80.0,
            "reps": 8,
            "estimated_1rm_kg": 99.31
          }
        }
      ],
      "meta": {
        "current_page": 1,
        "per_page": 10,
        "total": 1,
        "last_page": 1
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 404 (ejercicio no encontrado o no visible), HTTP 422 (paginación inválida).

- `GET /api/v1/zenith/exercises/{exercise}/last`: obtiene el registro de la sesión completada más reciente en la que se ejecutó el ejercicio especificado, o `null` si el usuario aún no lo ha realizado en ningún entrenamiento completado.
  - Parámetros de ruta: `exercise` (UUIDv7).
  - Respuesta HTTP 200 OK con `{ "data": ZenithExerciseHistory }` o `{ "data": null }`.
  - Errores: HTTP 401, HTTP 403, HTTP 404.

- `GET /api/v1/zenith/personal-bests`: listado de las marcas personales vigentes de la cuenta obtenidas de la proyección materializada `zenith_personal_best_projections`, ordenadas alfabéticamente por nombre de ejercicio (`exercises.name`, `exercises.id`).
  - Parámetros de consulta:
    - `muscle`: opcional, grupo muscular (`chest`, `back`, `legs`, `shoulders`, `arms`, `core`, `other`).
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": [
        {
          "exercise": {
            "id": "01928df7-7000-7000-8000-000000000001",
            "name": "PRESS DE BANCA",
            "muscle_code": "chest",
            "equipment_code": "barbell",
            "is_system": true,
            "is_active": true
          },
          "max_weight_kg": 100.0,
          "max_weight_reps": 5,
          "max_weight_date": "2026-10-14",
          "max_estimated_1rm_kg": 112.5,
          "max_estimated_1rm_date": "2026-10-14",
          "calculated_at": "2026-10-14T11:05:00.000000Z"
        }
      ]
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 422 (músculo inválido).

- `POST /api/v1/zenith/personal-bests/rebuild`: reconstrucción idempotente y atómica de todas las proyecciones de marcas personales de la cuenta a partir del historial completo de entrenamientos completados.
  - Middleware: `throttle:sensitive` (límite de 6 peticiones por minuto por cuenta).
  - Cuerpo JSON: Vacío.
  - Comportamiento:
    - Adquiere bloqueo pesimista `User::query()->lockForUpdate()`.
    - Escanea todas las series de trabajo y fallo (`set_type <> 'W'`), principales (`parent_set_id IS NULL`), con `weight_kg > 0` y `reps > 0` de todas las sesiones completadas (`status = 'completed'`).
    - Recalcula los vencedores en peso máximo levantado y en 1RM estimada (Brzycki) para cada ejercicio.
    - Preserva identificadores existentes y fecha `calculated_at` si los valores no cambian (`isDirty() = false`).
    - Elimina proyecciones de ejercicios que ya no dispongan de series válidas.
    - Devuelve la lista completa y actualizada de marcas personales (`ZenithPersonalBest`).
  - Respuesta HTTP 200 OK con `{ "data": [ZenithPersonalBest] }`.
  - Errores: HTTP 401, HTTP 403, HTTP 429 (límite sensible superado).

- `GET /api/v1/zenith/stats/summary`: resumen estadístico agregado de entrenamientos y evolución temporal para un rango de fechas locales inclusivo.
  - Parámetros de consulta:
    - `from`: opcional, fecha inicial `"YYYY-MM-DD"`. Por defecto: 27 días naturales antes de hoy en la zona horaria del usuario (cubriendo un ciclo de 28 días inclusivos).
    - `to`: opcional, fecha final `"YYYY-MM-DD"`. Por defecto: hoy en la zona horaria del usuario.
  - Restricciones: `to` debe ser posterior o igual a `from`, y el intervalo entre ambas fechas no puede superar 365 días (`from->diffInDays(to) <= 365`, es decir, máximo 366 días naturales inclusivos). Ante incumplimiento responde HTTP 422 Unprocessable Entity (`"El rango debe estar ordenado y contener como máximo 366 días."`).
  - Comportamiento:
    - Agrega todas las sesiones completadas con `local_date` dentro del rango.
    - `training_days_count`: días naturales distintos en los que hubo al menos un entrenamiento (`COUNT(DISTINCT local_date)`).
    - `total_volume_kg`: suma total de volumen de todas las series.
    - `completed_sets_count`: suma de series principales completadas (`reps > 0`).
    - `effective_sets_count`: suma de series principales completadas de trabajo o fallo (`reps > 0` y `set_type <> 'W'`).
    - `total_duration_seconds`: suma de duraciones en segundos de las sesiones en el periodo (`completed_at - started_at`).
    - `cardio_distance_meters`: distancia total acumulada en sesiones de cardio.
    - `by_muscle`: array con el desglose de series efectivas y volumen agrupado por la instantánea de grupo muscular (`muscle_code_snapshot`).
    - `by_week`: array con la evolución temporal agrupada de lunes a domingo mediante PostgreSQL `date_trunc('week', local_date::timestamp)::date`, conteniendo `week_start`, `workouts_count`, `training_days_count` y `total_volume_kg`.
  - Respuesta HTTP 200 OK con el objeto `ZenithStatsSummary`.
  - Errores: HTTP 401, HTTP 403, HTTP 422 (rango inválido o superior a 366 días).

---

### Endpoints de plan semanal y plantillas

El plan semanal organiza la asignación de rutinas en un ciclo recurrente de semanas (entre 1 y 12 semanas, configurado por `zenith.max_schedule_weeks`). El sistema soporta un único plan activo vigente por cuenta y un catálogo de hasta 50 plantillas reutilizables (`zenith.max_schedule_templates`).

#### Estructura y formato del campo `weeks`

Tanto el plan activo como las plantillas estructuran su calendario a través de la lista `weeks`:
- Es una lista de objetos JSON cuyo número de elementos debe coincidir exactamente con `weeks_count`.
- Cada objeto de la lista representa una semana y debe contener obligatoriamente las claves numéricas como cadenas `"0"` a `"6"`, donde:
  - `"0"`: Domingo
  - `"1"`: Lunes
  - `"2"`: Martes
  - `"3"`: Miércoles
  - `"4"`: Jueves
  - `"5"`: Viernes
  - `"6"`: Sábado
- En las peticiones de entrada (`ZenithPlanInput` y `ZenithPlanTemplateInput`), el valor de cada día puede ser el identificador UUID de una rutina propia del usuario (activa o archivada, pero no eliminada) o `null` para definir un día de descanso. No se permiten claves ajenas ni días fuera del rango 0–6.
- En las respuestas (`ZenithPlan` y `ZenithPlanTemplate`), cada día con rutina asignada devuelve un objeto con el identificador y nombre `{ "id": UUID, "name": string }`, y los días de descanso devuelven `null`.

#### Cálculo de la semana activa (`active_week_index`)

El índice de la semana activa (`active_week_index`) determina qué semana del ciclo aplica a una fecha dada:
- **Modo manual**: Si `manual_active_week` contiene un entero (`0 <= manual_active_week < weeks_count`), la rotación automática se desactiva y el sistema fija permanentemente la semana activa en ese valor.
- **Modo automático por calendario**: Si `manual_active_week` es `null`, la semana activa se deriva dinámicamente mediante `ActiveScheduleWeek::calculate`:
  1. Si la fecha local consultada (`date`) es anterior a la fecha de inicio del plan (`start_date`), devuelve la semana `0`.
  2. En caso contrario, se alinea la fecha de inicio al lunes de su semana (`startOfWeek(CarbonInterface::MONDAY)`) y la fecha consultada al lunes de su correspondiente semana.
  3. Se calcula la diferencia en días naturales entre ambos lunes y se divide de forma entera entre 7 (`intdiv`).
  4. Al número de semanas transcurridas se le aplica la operación módulo sobre el total de semanas del plan: `(semanas_transcurridas) % weeks_count`.

#### Rutas de planificación

- `GET /api/v1/zenith/plan`: obtiene el plan semanal vigente del usuario autenticado.
  - Comportamiento: Si el usuario aún no ha guardado ningún plan en base de datos, devuelve un plan predeterminado no persistido con `weeks_count: 1`, `start_date` fijado a hoy local, `manual_active_week: null`, una semana vacía con descansos (`null` de 0 a 6), `deload_weeks: []`, `active_week_index: 0`, `updated_at: null` y `pending: null`.
  - `deload_weeks`: semanas de descarga del ciclo. `pending`: cambio que entra en vigor un lunes futuro (mismos campos que el plan más `effective_from`) o `null`. Un cambio pendiente cuya fecha ya llegó pasa a vigente antes de responder.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": {
        "weeks_count": 2,
        "start_date": "2026-10-12",
        "manual_active_week": null,
        "weeks": [
          {
            "0": null,
            "1": {
              "id": "01928df7-8000-7000-8000-000000000001",
              "name": "Torso Hipertrofia"
            },
            "2": null,
            "3": {
              "id": "01928df7-8000-7000-8000-000000000002",
              "name": "Pierna Pesada"
            },
            "4": null,
            "5": null,
            "6": null
          },
          {
            "0": null,
            "1": {
              "id": "01928df7-8000-7000-8000-000000000001",
              "name": "Torso Hipertrofia"
            },
            "2": null,
            "3": null,
            "4": null,
            "5": null,
            "6": null
          }
        ],
        "active_week_index": 0,
        "updated_at": "2026-10-14T10:00:00.000000Z"
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403.

- `PUT /api/v1/zenith/plan`: reemplaza íntegramente de forma atómica el plan semanal vigente bajo bloqueo pesimista de cuenta.
  - Cuerpo JSON (`ZenithPlanInput`):
    - `weeks_count`: entero obligatorio entre 1 y 12.
    - `weeks`: array obligatorio de exactamente `weeks_count` objetos con claves de `"0"` a `"6"`.
    - `start_date`: fecha opcional `"YYYY-MM-DD"` (por defecto conserva la fecha previa o toma hoy local).
    - `manual_active_week`: entero opcional nullable (`0 <= manual_active_week < weeks_count`). Omitir o enviar `null` activa la rotación automática.
    - `deload_weeks`: lista opcional de índices de semana (desde 0, menores que `weeks_count`, sin repetir) que son de descarga. Omitirla conserva las que sigan dentro del ciclo.
    - `effective_from`: lunes opcional `"YYYY-MM-DD"` desde el que rige el cambio. Sin él, o si ya llegó, el cambio rige desde el lunes de esta semana. Si es futuro, queda **pendiente**: el plan vigente no cambia y la respuesta lo muestra en `pending`; al llegar ese lunes pasa a vigente (al leer o escribir el plan). Las rutinas borradas mientras espera quedan como descanso.
  - Versiones: cada cambio guarda una copia en el historial con la fecha en que entra en vigor (un segundo cambio en la misma semana la sustituye). La primera edición guarda antes el plan que había con fecha `1970-01-05`. Mover un cambio pendiente a otro lunes borra la versión del lunes anterior. Es la misma regla que la aplicación original; el cliente decide si un cambio se difiere (la aplicación lo hace cuando cambia el número de días planificados de la semana en curso).
  - Ejemplo de petición:
    ```json
    {
      "weeks_count": 1,
      "start_date": "2026-10-12",
      "manual_active_week": null,
      "weeks": [
        {
          "0": null,
          "1": "01928df7-8000-7000-8000-000000000001",
          "2": null,
          "3": "01928df7-8000-7000-8000-000000000002",
          "4": null,
          "5": null,
          "6": null
        }
      ]
    }
    ```
  - Respuesta HTTP 200 OK con el recurso `ZenithPlan` (el vigente, con `pending` si queda un cambio pendiente).
  - Errores: HTTP 401, HTTP 403, HTTP 422 (formato incorrecto, rutina ajena, inexistente o eliminada, `effective_from` que no es lunes).

- `DELETE /api/v1/zenith/plan/pending`: descarta el cambio pendiente que aún no ha entrado en vigor y su versión. Sin cambio pendiente no hace nada. Respuesta HTTP 200 OK con el `ZenithPlan` vigente.

- `GET /api/v1/zenith/plan/versions`: historial del plan por fecha de entrada en vigor ascendente (`ZenithPlanVersion`: `effective_from`, `weeks_count`, `start_date`, `manual_active_week`, `weeks`, `deload_weeks`, `created_at`). Cada versión rige desde su fecha hasta la siguiente. En `weeks`, una rutina borrada conserva su id, y la importación conserva el id de Firestore de las rutinas que no se importaron, para que el día siga contando como planificado.

- `GET /api/v1/zenith/plan/day`: consulta la rutina asignada para un día específico según el plan vigente y comprueba si ya se ha completado fuerza.
  - Parámetros de consulta:
    - `date`: fecha opcional `"YYYY-MM-DD"` (por defecto hoy en la zona horaria del usuario).
  - Comportamiento: Determina el día de la semana (0 domingo a 6 sábado) y la semana activa correspondiente a esa fecha, extrae la rutina programada y evalúa si existe al menos un entrenamiento completado en `zenith_workouts` con `session_type = 'strength'` y `local_date = date`.
  - Respuesta HTTP 200 OK:
    ```json
    {
      "data": {
        "date": "2026-10-14",
        "day_of_week": 3,
        "active_week_index": 0,
        "routine": {
          "id": "01928df7-8000-7000-8000-000000000002",
          "name": "Pierna Pesada"
        },
        "completed": true
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 422 (fecha no válida).

- `POST /api/v1/zenith/plan/save-as-template`: copia la estructura del plan semanal vigente actual a una nueva plantilla reutilizable.
  - Cuerpo JSON:
    - `name`: cadena obligatoria entre 1 y 160 caracteres (se recortan espacios en blanco automáticamente).
  - Ejemplo de petición:
    ```json
    {
      "name": "Fuerza 2 días base"
    }
    ```
  - Comportamiento: Si no existe plan persistido, crea una plantilla vacía de 1 semana. Valida no superar el límite de 50 plantillas activas.
  - Respuesta HTTP 201 Created con el recurso `ZenithPlanTemplate`:
    ```json
    {
      "data": {
        "id": "01928df7-c000-7000-8000-000000000001",
        "name": "Fuerza 2 días base",
        "weeks_count": 1,
        "assigned_days_count": 2,
        "weeks": [
          {
            "0": null,
            "1": {
              "id": "01928df7-8000-7000-8000-000000000001",
              "name": "Torso Hipertrofia"
            },
            "2": null,
            "3": {
              "id": "01928df7-8000-7000-8000-000000000002",
              "name": "Pierna Pesada"
            },
            "4": null,
            "5": null,
            "6": null
          }
        ],
        "created_at": "2026-10-14T10:00:00.000000Z",
        "updated_at": "2026-10-14T10:00:00.000000Z"
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 422 (nombre inválido o límite de 50 plantillas superado).

- `GET /api/v1/zenith/plan-templates`: lista resumida de todas las plantillas del usuario ordenadas alfabéticamente por nombre e identificador (`name ASC, id ASC`). Con `?include=weeks` devuelve las plantillas completas (con `weeks`). Todas incluyen `deload_weeks`, que también admiten la creación y el reemplazo (ausente conserva las que sigan dentro del ciclo); aplicar una plantilla copia sus semanas de descarga.
  - Respuesta HTTP 200 OK con un array de resúmenes (`ZenithPlanTemplateSummary`, sin incluir el array detallado `weeks`):
    ```json
    {
      "data": [
        {
          "id": "01928df7-c000-7000-8000-000000000001",
          "name": "Fuerza 2 días base",
          "weeks_count": 1,
          "assigned_days_count": 2,
          "created_at": "2026-10-14T10:00:00.000000Z",
          "updated_at": "2026-10-14T10:00:00.000000Z"
        }
      ]
    }
    ```
  - Errores: HTTP 401, HTTP 403.

- `POST /api/v1/zenith/plan-templates`: crea una nueva plantilla de entrenamiento directamente.
  - Cuerpo JSON (`ZenithPlanTemplateInput`):
    - `name`: cadena obligatoria entre 1 y 160 caracteres.
    - `weeks_count`: entero obligatorio entre 1 y 12.
    - `weeks`: lista obligatoria de `weeks_count` objetos con claves `"0"` a `"6"`.
  - Ejemplo de petición:
    ```json
    {
      "name": "Torso Pierna 4 días",
      "weeks_count": 1,
      "weeks": [
        {
          "0": null,
          "1": "01928df7-8000-7000-8000-000000000001",
          "2": "01928df7-8000-7000-8000-000000000002",
          "3": null,
          "4": "01928df7-8000-7000-8000-000000000001",
          "5": "01928df7-8000-7000-8000-000000000002",
          "6": null
        }
      ]
    }
    ```
  - Respuesta HTTP 201 Created con el recurso `ZenithPlanTemplate`.
  - Errores: HTTP 401, HTTP 403, HTTP 422 (límite alcanzado, nombre o rutina no válida).

- `GET /api/v1/zenith/plan-templates/{template}`: obtiene el detalle completo de una plantilla específica, incluyendo su estructura de semanas.
  - Parámetros de ruta: `template` (UUIDv7).
  - Respuesta HTTP 200 OK con el recurso `ZenithPlanTemplate`.
  - Errores: HTTP 401, HTTP 403, HTTP 404 (si no existe o pertenece a otro usuario).

- `PUT /api/v1/zenith/plan-templates/{template}`: reemplaza el nombre y la estructura completa de una plantilla existente.
  - Parámetros de ruta: `template` (UUIDv7).
  - Cuerpo JSON: `ZenithPlanTemplateInput` (`name`, `weeks_count`, `weeks`).
  - Respuesta HTTP 200 OK con el recurso `ZenithPlanTemplate` actualizado.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 422.

- `DELETE /api/v1/zenith/plan-templates/{template}`: elimina una plantilla de entrenamiento de forma lógica (`soft delete`).
  - Parámetros de ruta: `template` (UUIDv7).
  - Comportamiento: Establece `deleted_at = now()`. La plantilla eliminada lógicamente deja de computar para el límite máximo de 50 plantillas.
  - Respuesta HTTP 204 No Content.
  - Errores: HTTP 401, HTTP 403, HTTP 404.

- `POST /api/v1/zenith/plan-templates/{template}/apply`: aplica la plantilla sobre el plan semanal vigente de la cuenta.
  - Parámetros de ruta: `template` (UUIDv7).
  - Cuerpo JSON:
    - `start_date`: fecha opcional `"YYYY-MM-DD"` para el inicio del ciclo (por defecto hoy local).
  - Ejemplo de petición:
    ```json
    {
      "start_date": "2026-10-14"
    }
    ```
  - Comportamiento: Copia el número de semanas y las rutinas asignadas al plan vigente con `kind = 'active'`, resetea `manual_active_week = null` y fija `start_date`.
  - Respuesta HTTP 200 OK con el recurso `ZenithPlan` actualizado.
  - Errores: HTTP 401, HTTP 403, HTTP 404, HTTP 422 (fecha no válida).

---

### Endpoints de justificantes y racha

La racha reproduce las reglas de la aplicación actual con una diferencia deliberada: la fecha de cada entrenamiento es su día local de inicio (`local_date`), no la fecha de creación del registro.

#### Reglas de cálculo de la racha paso a paso

El cálculo se ejecuta en memoria mediante `StreakCalculator` a partir de consultas acotadas y se rige por las siguientes reglas:

1. **Días entrenados (`trained`)**: se consideran exclusivamente entrenamientos completados (`status = 'completed'`) de fuerza (`session_type = 'strength'`). Se ignoran sesiones canceladas, en curso y de tipo cardio. La fecha computada para cada entrenamiento es estrictamente su día local de inicio (`local_date`), tomando los días naturales únicos hasta la fecha local de hoy inclusive (`local_date <= today`).
2. **Días protegidos (`protected`)**: se obtienen los justificantes registrados en `zenith_streak_protections` hasta hoy inclusive (`protected_date <= today`). Si un mismo día coincide un entrenamiento completado y un justificante, el entrenamiento prevalece y el día no se computa como protegido (`protected = array_diff_key(protections, trained)`).
3. **Objetivo semanal y semanas naturales**: las semanas se agrupan de lunes a domingo mediante `startOfWeek(CarbonInterface::MONDAY)`. El objetivo base semanal es el valor de `weekly_workout_goal` configurado en los ajustes del usuario (mínimo 1, por defecto 4).
4. **Objetivo efectivo de la semana (`effective_target`)**: cada día protegido en la semana reduce el objetivo semanal en 1, hasta un mínimo de 0: `effective_target = max(0, weekly_goal - protected_days)`.
5. **Semana completada (`completed`) y semana puente (`bridge`)**: una semana se considera completada si los días entrenados alcanzan o superan el objetivo efectivo (`training_days >= effective_target`) o si constituye una semana puente.
   - Una **semana puente** (`bridge`) se produce cuando el objetivo efectivo es 0 y los días entrenados son 0 (`effective_target === 0 && training_days === 0`, por ejemplo una semana completa cubierta por justificantes de enfermedad o vacaciones).
   - La semana puente mantiene la continuidad de la racha evitando que se interrumpa, pero **no suma** como semana completada ni a la racha actual (`current_weeks`) ni al récord histórico (`best_weeks`).
6. **Semana viva (`alive`)**: para la semana actual en curso, se calculan:
   - Entrenamientos necesarios: `needed = max(0, effective_target - training_days)`.
   - Días restantes con oportunidad de entrenar: `remaining_days = 7 - día_semana_iso - (hoy entrenado o protegido ? 1 : 0) + 1`.
   - La semana está viva (`alive = true`) si `needed <= remaining_days`. Si los entrenamientos necesarios superan los días restantes, la semana no se puede salvar (`alive = false`) y la racha actual se considera rota.
7. **Racha de días y de semanas (`current_days` y `current_weeks`)**:
   - Si la semana actual no está viva (`alive = false`), la racha actual se reinicia: `current_days = 0` y `current_weeks = 0`.
   - Si la semana actual está viva (`alive = true`):
     - Comienza acumulando los días entrenados de la semana en curso (`current_days = training_days`). Si la semana actual ya está completada y no es puente, suma `current_weeks = 1`; si no, `0`.
     - Recorre retrospectivamente las semanas anteriores (hacia atrás semana a semana): mientras la semana precedente esté completada (`completed = true`), suma sus días entrenados a `current_days` y, si no fue semana puente (`!bridge`), suma 1 a `current_weeks`. El recorrido se detiene en cuanto encuentra la primera semana incompleta.
8. **Mejor racha histórica de semanas (`best_weeks`)**:
   - Evalúa cronológicamente todas las semanas desde la primera fecha con actividad registrada (`trained` o `protected`) hasta la semana actual.
   - Para cada semana: si no está completada, la racha consecutiva se pone a cero (`chain = 0`); si está completada y no es puente, se incrementa (`chain++`); si es puente, se preserva el valor acumulado sin incrementarlo.
   - `best_weeks` toma el máximo valor alcanzado por `chain` en todo el historial.

#### Rutas de justificantes y racha

- `GET /api/v1/zenith/streak`: obtiene el estado completo de la racha y el desglose de la semana en curso.
  - Respuesta HTTP 200 OK (`ZenithStreak`):
    ```json
    {
      "data": {
        "today": "2026-10-14",
        "weekly_goal": 4,
        "current_days": 5,
        "current_weeks": 2,
        "best_weeks": 3,
        "current_week": {
          "week_start": "2026-10-12",
          "training_days": 1,
          "protected_days": 1,
          "effective_target": 3,
          "needed": 2,
          "remaining_days": 5,
          "completed": false,
          "bridge": false,
          "alive": true,
          "days": [
            {
              "date": "2026-10-12",
              "trained": true,
              "protected": false,
              "future": false
            },
            {
              "date": "2026-10-13",
              "trained": false,
              "protected": true,
              "future": false
            },
            {
              "date": "2026-10-14",
              "trained": false,
              "protected": false,
              "future": false
            },
            {
              "date": "2026-10-15",
              "trained": false,
              "protected": false,
              "future": true
            },
            {
              "date": "2026-10-16",
              "trained": false,
              "protected": false,
              "future": true
            },
            {
              "date": "2026-10-17",
              "trained": false,
              "protected": false,
              "future": true
            },
            {
              "date": "2026-10-18",
              "trained": false,
              "protected": false,
              "future": true
            }
          ]
        }
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403.

- `GET /api/v1/zenith/streak-protections`: lista los justificantes del usuario en orden descendente por fecha.
  - Parámetros de consulta:
    - `from`: fecha opcional `"YYYY-MM-DD"`. Por defecto: 89 días naturales antes de `to` (cubriendo 90 días inclusivos).
    - `to`: fecha opcional `"YYYY-MM-DD"`. Por defecto: hoy en la zona horaria del usuario.
  - Restricciones: `to` debe ser mayor o igual a `from`, y la diferencia máxima permitida entre ambas fechas es de 399 días naturales (máximo 400 días inclusivos). Ante incumplimiento responde HTTP 422.
  - Respuesta HTTP 200 OK con un array de `ZenithStreakProtection`:
    ```json
    {
      "data": [
        {
          "id": "01928df7-d000-7000-8000-000000000001",
          "date": "2026-10-13",
          "reason": "sick",
          "notes": "Reposo por gripe",
          "created_at": "2026-10-13T10:00:00.000000Z",
          "updated_at": "2026-10-13T10:00:00.000000Z"
        }
      ]
    }
    ```
  - Errores: HTTP 401, HTTP 403, HTTP 422.

- `PUT /api/v1/zenith/streak-protections/{date}`: crea o actualiza un justificante para una fecha específica (máximo uno por día).
  - Parámetros de ruta: `date` (fecha `"YYYY-MM-DD"`, restringida entre `1900-01-01` y hoy local + 366 días).
  - Cuerpo JSON (`ZenithStreakProtectionInput`):
    - `reason`: obligatorio, uno de los motivos admitidos: `'sick'` (enfermedad), `'injury'` (lesión), `'vacation'` (vacaciones), `'personal'` (asuntos personales), `'other'` (otros).
    - `zone`: cadena opcional nullable (1 a 100 caracteres) con la zona de la lesión; solo con `reason: 'injury'` (si no, HTTP 422). Omitirla conserva la zona previa, `null` la borra y pasar a otro motivo también la borra. La respuesta incluye siempre `zone`.
    - `notes`: cadena opcional nullable (hasta 500 caracteres). Al actualizar un justificante existente, omitir el campo conserva la nota previa; enviar `null` la borra.
  - Ejemplo de petición:
    ```json
    {
      "reason": "sick",
      "notes": "Reposo por gripe"
    }
    ```
  - Respuesta: HTTP 201 Created si la protección no existía previamente, o HTTP 200 OK si se actualizó una existente, con el recurso `ZenithStreakProtection`.
  - Errores: HTTP 401, HTTP 403, HTTP 422 (fecha fuera de límites o motivo no válido).

- `DELETE /api/v1/zenith/streak-protections/{date}`: elimina el justificante de una fecha específica.
  - Parámetros de ruta: `date` (fecha `"YYYY-MM-DD"`).
  - Respuesta HTTP 204 No Content.
  - Errores: HTTP 401, HTTP 403, HTTP 404 (si no existe justificante para esa fecha), HTTP 422 (formato de fecha no válido).

---

### Endpoints de logros

Son los 33 logros de la nueva aplicación de Zenith (React + TypeScript, `src/stat-logic.ts`, 2026-12-17): 6 familias, 4 niveles (Bronce, Plata, Oro y Zenith) y un árbol de 10 nodos (ramas fuerza, constancia, cardio y cima). El progreso se deriva siempre del historial completo y la tabla solo guarda cuándo se guardó cada nivel, así que cambiar las definiciones no exige migrar datos. Los niveles guardados con los códigos del catálogo anterior (`trono_de_banca`…) se ignoran.

#### Catálogo y cálculo

- El catálogo (`id`, familia, umbrales, unidad, decimales, secreto, icono, etiquetas por nivel) está copiado de `stat-logic.ts` en `resources/zenith/achievements.json` (`Zenith\Achievements\Catalog`). Los temas antiguos se conservan porque los valida el ajuste `theme`.
- `Zenith\Achievements\AchievementEngine` es el port de `computeAchievements` y del árbol de la aplicación: series efectivas sin calentamiento, básicos por clave de la biblioteca o por nombre, semanas de lunes a domingo con la meta semanal (días disponibles del perfil, si no `weekly_workout_goal`, si no 4), semanas de descarga y justificantes, y la semana en curso fuera.
- `AchievementHistory` monta la entrada como la aplicación desde la API: entrenos terminados con su `local_date` y horas en la zona de la cuenta, pesajes, justificantes y plan (`0` = domingo en la API, lunes primero en la app).
- `tests/Unit/Zenith/AchievementEngineParityTest.php` pasa ocho historiales sintéticos por los dos motores y exige el mismo resultado; la fixture se regenera con `tools/zenith/achievements-parity.mjs` sobre `stat-logic.ts` empaquetado con esbuild.
- Los nodos del árbol no dan recompensas (`reward: null`), como en la aplicación nueva.

#### Niveles ya celebrados (`/achievements/seen`)

La aplicación calcula sus logros y guarda el nivel que ya ha celebrado de cada uno, para no repetir la celebración en otro dispositivo (equivale a `users/{uid}/stats/achievements.seen` de Firestore).

- `GET /api/v1/zenith/achievements/seen`: devuelve `{"data": {"seen": {"constancia": 4, "volumen": 2}}}`. `seen` es `null` si nunca se ha guardado (la aplicación da entonces por visto todo el historial) y `{}` si se guardó vacío. No crea filas.
- `PUT /api/v1/zenith/achievements/seen`: sustituye el mapa entero. Cuerpo `{"seen": {...}}`, obligatorio y objeto (puede ser `{}`), con hasta 500 entradas; cada clave cumple `^[a-z0-9_-]{1,100}$` y cada valor es un entero entre 1 y 1000. Responde HTTP 200 con el mapa guardado (claves ordenadas) o HTTP 422 con el error en `seen`.

#### Relación entre `GET /achievements` y `POST /achievements/sync`

- `GET /api/v1/zenith/achievements`: endpoint de **solo lectura**. Calcula en el momento cada logro desde el historial (`value`, `level`, `level_dates`, `current`/`target`/`ratio` del siguiente nivel) y lista los niveles ya guardados en `zenith_achievements` (`unlocked`). En `meta` van el resumen, el árbol con sus requisitos, los niveles y las familias. No escribe nada.
- `POST /api/v1/zenith/achievements/sync`: endpoint mutante de **sincronización idempotente**. Hace la misma evaluación y guarda, en una transacción bajo bloqueo de cuenta, los niveles alcanzados que aún no constaban, con `achieved_at = now()->startOfSecond()` y `context = {threshold, reached_on}` (`reached_on` es el día del historial en que se alcanzó).
  - La concesión es estrictamente aditiva: **nunca revoca ni degrada niveles concedidos** si las métricas disminuyen posteriormente en el historial (por ejemplo, si el usuario elimina sesiones de entrenamiento o su racha se interrumpe).
  - Devuelve en `data` la lista completa de logros y en `meta.newly_unlocked` el array con los niveles recién persistidos en la llamada.

#### Rutas de logros

- `GET /api/v1/zenith/achievements`: consulta el progreso y estado de todos los logros configurados.
  - Respuesta HTTP 200 OK con un array de `ZenithAchievement` y `meta` (`ZenithAchievementsMeta`):
    ```json
    {
      "data": [
        {
          "code": "bench",
          "name": "Press de banca",
          "family": "fuerza",
          "icon": "Dumbbell",
          "description": "Carga máxima en press de banca en serie efectiva.",
          "secret": false,
          "composite": false,
          "thresholds": [70, 90, 110, 130],
          "unit": "kg",
          "divisor": null,
          "level_labels": null,
          "level": 2,
          "max_level": 4,
          "value": 95,
          "level_dates": ["2026-10-05", "2026-10-05"],
          "next_threshold": 110,
          "current": 95,
          "target": 110,
          "progress_unit": "kg",
          "progress_label": null,
          "ratio": 0.8636,
          "unlocked": [{ "level": 1, "achieved_at": "2026-10-13T12:00:00.000000Z" }]
        }
      ],
      "meta": {
        "summary": { "unlocked": 1, "total": 33, "levels": 2, "max_levels": 132 },
        "tree": { "unlocked": 0, "total": 10, "branches": [], "nodes": [{ "id": "T1", "branch": "titan", "name": "Iniciado del Hierro", "reward": {}, "requirements": [{ "text": "Disciplina de Acero · nivel I", "met": false }], "unlocked": false }] },
        "levels": [{ "level": 1, "roman": "I", "name": "Bronce", "rank": "Iniciado" }],
        "families": [{ "id": "constancia", "name": "Constancia y Hábitos" }]
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403.

- `POST /api/v1/zenith/achievements/sync`: sincroniza de forma idempotente y persiste los nuevos niveles alcanzados.
  - Cuerpo JSON: Vacío.
  - Respuesta HTTP 200 OK con lo mismo que el `GET` y además `meta.newly_unlocked`, los niveles guardados en esta llamada:
    ```json
    {
      "data": [{ "code": "bench", "level": 2, "unlocked": [{ "level": 1, "achieved_at": "2026-10-13T12:00:00.000000Z" }, { "level": 2, "achieved_at": "2026-10-13T12:00:00.000000Z" }] }],
      "meta": {
        "summary": { "unlocked": 1, "total": 33, "levels": 2, "max_levels": 132 },
        "newly_unlocked": [{ "code": "bench", "level": 2, "threshold": 90, "reached_on": "2026-10-05" }]
      }
    }
    ```
  - Errores: HTTP 401, HTTP 403.

---

### Endpoints de notificaciones push (`/api/v1/zenith/push`)

Web Push estándar (cifrado `aes128gcm` y VAPID), igual que el Worker de la aplicación original. Con las mismas claves VAPID (`ZENITH_VAPID_PUBLIC_KEY`, `ZENITH_VAPID_PRIVATE_KEY`, `ZENITH_VAPID_SUBJECT`) siguen valiendo las suscripciones que ya tenían los navegadores. Sin claves, el push queda desactivado. Estas rutas no emiten `resource.changed`.

- `GET /api/v1/zenith/push/config`: `{"data": {"enabled": true, "vapid_public_key": "B…", "devices_count": 1}}`. Con el push desactivado, `enabled` es `false` y `vapid_public_key` es `null`.
- `PUT /api/v1/zenith/push/subscriptions`: da de alta o renueva el dispositivo con el resultado de `PushSubscription.toJSON()`:
  - Cuerpo: `endpoint` (https, hasta 2000 caracteres, de un servicio push admitido en `ZENITH_PUSH_ALLOWED_HOSTS`: por defecto FCM, Mozilla, Apple y Windows; sin IP, puertos distintos de 443 ni credenciales, para que el servidor no llame a hosts internos), `keys.p256dh` (punto P-256 en base64url), `keys.auth` (base64url, de 16 a 50 caracteres) y `user_agent` (opcional; se guardan los primeros 300 caracteres).
  - El endpoint identifica el dispositivo. Si estaba en otra cuenta (otro usuario en el mismo navegador), pasa a la actual.
  - Hasta 20 dispositivos por cuenta; uno más responde HTTP 422 en `endpoint`.
  - Responde HTTP 200 con `{"data": {"id", "user_agent", "created_at", "updated_at"}}`. Las claves y el endpoint nunca se devuelven.
- `DELETE /api/v1/zenith/push/subscriptions`: cuerpo `{"endpoint": "https://…"}`. Responde HTTP 204, también si no existía.
- `POST /api/v1/zenith/push/test`: envía «Prueba de Zenith» a todos los dispositivos y responde `{"data": {"sent": 1, "failed": 0, "removed": 0}}`. Los dispositivos que el servicio push da por desaparecidos (404 o 410) se borran y cuentan en `removed`. Con el push desactivado responde HTTP 503.
- `PUT /api/v1/zenith/push/rest`: programa el aviso de fin de descanso, que sustituye al pendiente.
  - Cuerpo: `fire_at` (fecha y hora entre 5 segundos y 15 minutos desde ahora), `exercise_name` (opcional, hasta 120 caracteres) y `target_seconds` (opcional, de 0 a 900).
  - Responde `{"data": {"scheduled": true, "fire_at": "…"}}`.
  - El proceso `zenith:push:rest-alarms` (servicio `push-alarms`) lo envía en cuanto vence: «Descanso terminado», con el cuerpo «Press banca · 1:30 — a por la siguiente serie» o «A por la siguiente serie».
- `DELETE /api/v1/zenith/push/rest`: cancela el aviso pendiente. Responde HTTP 204.
- Recordatorio diario: `zenith:push:reminders` se ejecuta cada 5 minutos. Envía «Hora de entrenar» si `internal_reminders_enabled` está activado y han pasado menos de 10 minutos desde la última hora programada en la zona horaria de la cuenta. Se aplican `reminder_days` (`null` permite todos los días) y el límite de un envío a la fecha local de esa hora, incluso si ya pasó la medianoche.

## Automation

Módulo de reglas y ejecuciones de automatización de la cuenta autenticada (Fase 9.2 y 9.3, ADR-0014). Todos los endpoints se encuentran bajo el prefijo `/api/v1/automation` (`routes/automation.php`).

### Requisitos de acceso y autorización

Todas las rutas bajo `/api/v1/automation` aplican los siguientes middleware del framework y de plataforma:
- `web`: gestión de cookies de sesión seguras y protección CSRF.
- `account.session`: verificación de sesión activa, cuenta activa e integridad de `session_version`.
- `auth:sanctum`: autenticación con sesión web de primera parte.
- `throttle:session`: límite de 120 peticiones por minuto por cuenta.

No exigen pertenencia al catálogo de aplicaciones ni permisos de administración: cada usuario autenticado gestiona exclusivamente su propia regla e historial de penalizaciones. Toda consulta y actualización está estrictamente aislada por el `user_id` de la cuenta autenticada.

### Formas de los recursos

#### Regla de penalización (`AutomationPenaltyRule`)

```json
{
  "enabled": false,
  "amount_minor": 1000,
  "currency": "EUR",
  "source_wallet_id": null,
  "target_wallet_id": null,
  "activated_at": null,
  "activation_week_start": null
}
```

*Nota*: `amount_minor` es el importe en unidades menores (céntimos). Por defecto `enabled = false`, `amount_minor = 1000` (10,00 EUR) y `currency = "EUR"`. `activated_at` es la marca temporal ISO 8601 en UTC de la última activación. `activation_week_start` es la fecha `YYYY-MM-DD` del lunes de la semana local en el momento de la activación.

#### Penalización (`AutomationPenalty`)

```json
{
  "id": "01928df7-e000-7000-8000-000000000001",
  "week_start": "2026-10-12",
  "unit": 1,
  "amount_minor": 1000,
  "currency": "EUR",
  "source_wallet_id": "01926b10-7000-7000-8000-000000000001",
  "target_wallet_id": "01926b10-7000-7000-8000-000000000002",
  "status": "posted",
  "rejection_reason": null,
  "transaction_id": "01928df7-f000-7000-8000-000000000001",
  "requested_at": "2026-10-14T12:00:00Z",
  "posted_at": "2026-10-14T12:00:01Z",
  "refund_requested_at": null,
  "refunded_at": null
}
```

*Nota*: `status` es una de las constantes: `'requested'`, `'posted'`, `'refund_requested'`, `'refunded'`, `'rejected'`, `'skipped'`. `unit` es el número ordinal de déficit (1 a 7) dentro de la semana `week_start`. `transaction_id` es el UUID del movimiento contable en `flowt_transactions`, presente tras ser contabilizado (`posted`).

### Endpoints de multas de Zenith (`/api/v1/automation/*`)

#### `GET /api/v1/automation/penalty-rule`
Consulta la regla propia de penalizaciones del usuario autenticado.

- **Comportamiento**: Si aún no existe registro persistido en la base de datos (`automation_penalty_rules`), devuelve los valores predeterminados (desactivada, 10,00 EUR) sin crear ninguna fila.
- **Respuesta HTTP 200 OK** (`AutomationPenaltyRuleResponse`):
  ```json
  {
    "data": {
      "enabled": false,
      "amount_minor": 1000,
      "currency": "EUR",
      "source_wallet_id": null,
      "target_wallet_id": null,
      "activated_at": null,
      "activation_week_start": null
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 429: Demasiadas solicitudes.

#### `PUT /api/v1/automation/penalty-rule`
Configura la regla propia de multas mediante actualización parcial.

- **Cuerpo JSON** (`AutomationPenaltyRuleInput`):
  - `enabled`: booleano opcional (`sometimes`, `required`, `boolean`).
  - `amount_minor`: entero opcional en unidades menores entre 1 y 100000 (`sometimes`, `required`, `integer`, `min:1`, `max:100000`).
  - `currency`: cadena opcional de 3 letras mayúsculas ISO 4217 (`sometimes`, `required`, `string`, `regex:/^[A-Z]{3}$/D`).
  - `source_wallet_id`: UUID nullable opcional (`sometimes`, `nullable`, `uuid`).
  - `target_wallet_id`: UUID nullable opcional (`sometimes`, `nullable`, `uuid`).
- **Reglas de negocio y validación**:
  - Exige indicar al menos un ajuste en el cuerpo; un cuerpo vacío responde HTTP 422 (`rule: ["Debe indicar al menos un ajuste."]`).
  - Si la regla queda activada (`enabled = true`):
    - Requiere que `source_wallet_id` y `target_wallet_id` no sean nulos y sean distintos entre sí (`target_wallet_id: ["Las carteras de origen y destino deben ser distintas."]`).
    - Valida mediante el contrato `Flowt\Contracts\WalletDirectory` que ambas carteras pertenezcan al usuario autenticado, estén activas (`is_active = true`) y su divisa coincida con la configurada en la regla (`currency`). Si no existen o están inactivas: `"La cartera no existe o no está disponible."`. Si la divisa no coincide: `"La divisa de la cartera debe coincidir con la de la regla."`.
  - Desactivar (`enabled = false`) se permite en cualquier momento, incluso si una cartera configurada previamente ha sido archivada o eliminada.
  - En la transición a activada (`enabled = true` habiendo estado previamente `false`):
    - Fija `activated_at` al instante UTC actual (`now()->utc()`).
    - Fija `activation_week_start` al lunes de la semana local de la cuenta (`CarbonImmutable::now(UserPreference::forUser($user->id)->timezone)->startOfWeek()->toDateString()`).
    - Las unidades omitidas o semanas anteriores a dicha fecha límite nunca se cobran posteriormente.
  - Tras guardar, emite un aviso de cambio en tiempo real por WebSockets (`notify->execute($userId, 'automation', 'penalty-rule', 'updated', [$rule->id])`).
- **Ejemplo de solicitud**:
  ```json
  {
    "enabled": true,
    "amount_minor": 1500,
    "currency": "EUR",
    "source_wallet_id": "01926b10-7000-7000-8000-000000000001",
    "target_wallet_id": "01926b10-7000-7000-8000-000000000002"
  }
  ```
- **Respuesta HTTP 200 OK** (`AutomationPenaltyRuleResponse`):
  ```json
  {
    "data": {
      "enabled": true,
      "amount_minor": 1500,
      "currency": "EUR",
      "source_wallet_id": "01926b10-7000-7000-8000-000000000001",
      "target_wallet_id": "01926b10-7000-7000-8000-000000000002",
      "activated_at": "2026-10-15T10:00:00Z",
      "activation_week_start": "2026-10-12"
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 422: Datos no válidos, cartera inexistente, inactiva, de distinta divisa, o carteras idénticas (`ValidationErrorResponse`).
  - HTTP 429: Demasiadas solicitudes.

#### `GET /api/v1/automation/penalties`
Lista las penalizaciones de la cuenta autenticada, paginadas y ordenadas descendentemente por `week_start DESC, unit DESC, id DESC`.

- **Parámetros de consulta (query string)**:
  - `page`: entero opcional mayor o igual a 1 (`min:1`).
  - `per_page`: entero opcional entre 1 y 100 (por defecto 25).
- **Respuesta HTTP 200 OK** (`AutomationPenaltiesResponse`):
  ```json
  {
    "data": [
      {
        "id": "01928df7-e000-7000-8000-000000000001",
        "week_start": "2026-10-12",
        "unit": 2,
        "amount_minor": 1000,
        "currency": "EUR",
        "source_wallet_id": "01926b10-7000-7000-8000-000000000001",
        "target_wallet_id": "01926b10-7000-7000-8000-000000000002",
        "status": "posted",
        "rejection_reason": null,
        "transaction_id": "01928df7-f000-7000-8000-000000000002",
        "requested_at": "2026-10-14T12:00:00Z",
        "posted_at": "2026-10-14T12:00:01Z",
        "refund_requested_at": null,
        "refunded_at": null
      },
      {
        "id": "01928df7-e000-7000-8000-000000000002",
        "week_start": "2026-10-12",
        "unit": 1,
        "amount_minor": 1000,
        "currency": "EUR",
        "source_wallet_id": "01926b10-7000-7000-8000-000000000001",
        "target_wallet_id": "01926b10-7000-7000-8000-000000000002",
        "status": "refunded",
        "rejection_reason": null,
        "transaction_id": "01928df7-f000-7000-8000-000000000001",
        "requested_at": "2026-10-14T12:00:00Z",
        "posted_at": "2026-10-14T12:00:01Z",
        "refund_requested_at": "2026-10-14T15:30:00Z",
        "refunded_at": "2026-10-14T15:30:01Z"
      }
    ],
    "meta": {
      "current_page": 1,
      "per_page": 25,
      "total": 2,
      "last_page": 1
    }
  }
  ```
- **Errores**:
  - HTTP 401: Sin sesión activa.
  - HTTP 422: Parámetros de paginación no válidos.
  - HTTP 429: Demasiadas solicitudes.

---

## Recorrido manual de la Fase 8.1 desde la consola de pruebas

Para verificar de forma interactiva en la consola de pruebas (`http://localhost:8000/console`) el funcionamiento de ajustes, catálogo de ejercicios, rutinas con alternativas y series descendentes, concurrencia y registro de peso corporal:

1. **Crear un ejercicio propio y ver el rechazo del duplicado**:
   - Iniciar sesión en la consola con un usuario que tenga concedida y activada la aplicación `zenith`.
   - Navegar a la vista **Zenith · Ejercicios**.
   - En el formulario "Nuevo ejercicio propio", introducir como nombre `Press declinado con mancuernas`, seleccionar el grupo muscular `Pecho` y el equipamiento `Mancuernas`.
   - Enviar el formulario pulsando el botón de creación.
   - **Resultado esperado**: Notificación de éxito HTTP 201 Created. El ejercicio aparece en la tabla con distintivo "Propio" y estado "Activo".
   - Sin recargar la página, volver a introducir en el formulario exactamente los mismos valores: nombre `Press declinado con mancuernas`, grupo muscular `Pecho` y equipamiento `Mancuernas`.
   - Enviar de nuevo el formulario.
   - **Resultado esperado**: La interfaz muestra el error de validación HTTP 422 Unprocessable Entity indicando que ya existe un ejercicio con ese nombre para el mismo grupo muscular y equipamiento. La inserción duplicada queda rechazada.

2. **Crear una rutina con dos huecos, una alternativa y una serie descendente**:
   - Navegar a la vista **Zenith · Rutinas**.
   - En el formulario del editor de rutina, escribir en nombre `Torso fuerza e hipertrofia` y en notas `Foco en empujes y tracción pesada`.
   - Pulsar "Añadir hueco" para crear el primer bloque. En ejercicio principal seleccionar `PRESS DE BANCA`. Pulsar "Añadir alternativa" para habilitar un ejercicio de sustitución y seleccionar `Press inclinado con mancuernas`.
   - En la sección de series de ese primer hueco, pulsar "Añadir serie" para configurar una serie de trabajo: tipo `R` (Trabajo), clase `Normal`, peso `80 kg`, 8 repeticiones, RPE 8 y descanso de 180 segundos.
   - Pulsar "Añadir hueco" para crear el segundo bloque de ejercicio. En ejercicio principal seleccionar `REMO CON BARRA`.
   - En la sección de series del segundo hueco, pulsar "Añadir serie" para configurar una serie descendente: tipo `F` (Al fallo), clase `Descendente`, 2 descensos planificados, peso `70 kg`, 10 repeticiones, RPE 10 y descanso de 120 segundos.
   - Pulsar "Guardar rutina".
   - **Resultado esperado**: Notificación de éxito HTTP 201 Created. La rutina aparece en la tabla de rutinas con 2 huecos, 2 series, estado "Activa" y versión `v1`.

3. **Editar la rutina moviendo un hueco**:
   - En la fila de la rutina `Torso fuerza e hipertrofia` recién creada, pulsar "Editar".
   - El editor se despliega cargando el documento completo con los dos huecos, opciones y series.
   - En la tarjeta del segundo hueco (`REMO CON BARRA`), usar el botón para subir el hueco, de modo que pase a colocarse en la primera posición por delante de `PRESS DE BANCA`.
   - Pulsar "Guardar rutina".
   - **Resultado esperado**: Notificación de éxito HTTP 200 OK. La llamada `PUT /api/v1/zenith/routines/{routine}` conserva los identificadores existentes de los huecos y de las series en la base de datos reordenando sus posiciones ordinales, e incrementa el contador de versión a `v2`.

4. **Duplicar la rutina**:
   - En la tabla de rutinas, localizar `Torso fuerza e hipertrofia` y pulsar "Duplicar".
   - **Resultado esperado**: Notificación de éxito HTTP 201 Created. Aparece en la tabla una nueva rutina con el nombre `Torso fuerza e hipertrofia (copia)`, versión inicial `v1`, conservando la estructura de huecos, alternativas y series con nuevos identificadores generados.

5. **Registrar tres pesos y ver el resumen**:
   - Navegar a la vista **Zenith · Peso**.
   - Registrar la primera entrada: seleccionar la fecha de hace dos días (`2026-10-12`), escribir como peso `78,5 kg` y en notas `En ayunas`. Enviar el formulario.
   - Registrar la segunda entrada: seleccionar la fecha de ayer (`2026-10-13`), escribir como peso `78,2 kg` y en notas `Tras descanso`. Enviar el formulario.
   - Registrar la tercera entrada: seleccionar la fecha de hoy (`2026-10-14`), escribir como peso `78,0 kg` y en notas `Buen descanso`. Enviar el formulario.
   - **Resultado esperado**: Cada una de las tres operaciones responde HTTP 201 Created. La tabla muestra los tres registros ordenados descendentemente por fecha. El bloque superior de resumen refleja el último peso (`78,0 kg`), la diferencia respecto a la medición anterior (`-0,2 kg`), la media móvil de 7 días y el recuento total de registros.

6. **Rechazo de una fecha futura**:
   - En el formulario de la vista **Zenith · Peso**, introducir una fecha posterior al día de hoy (por ejemplo, el día de mañana `2026-10-15`), un peso de `78,0 kg` y enviar el formulario.
   - **Resultado esperado**: Respuesta HTTP 422 Unprocessable Entity con el mensaje de error `"La fecha no puede ser posterior a hoy."`. El registro es rechazado y no se guarda en la base de datos.

7. **Guardar ajustes**:
   - Navegar a la vista **Zenith · Ajustes**.
   - Rellenar las preferencias de entrenamiento: unidad de peso `kg`, unidad de distancia `km`, escala de esfuerzo `RPE`, objetivo semanal de 4 entrenamientos, marcar los días disponibles lunes, martes, jueves y viernes, especificar una altura de `178,5 cm`, fecha de nacimiento `1995-06-15`, peso objetivo de `75,0 kg` y objetivo deportivo `Mejora de fuerza general y composición corporal`.
   - Enviar el formulario para guardar los ajustes.
   - **Resultado esperado**: Notificación de éxito HTTP 200 OK. Al recargar la página, los valores se mantienen persistidos en el formulario.

8. **Eliminar un ejercicio en uso y ver que se archiva**:
   - Volver a la vista **Zenith · Ejercicios**.
   - Localizar el ejercicio propio `Press declinado con mancuernas` creado en el paso 1 (que no forma parte de ninguna rutina) y pulsar "Eliminar".
   - Confirmar el diálogo en pantalla.
   - **Resultado esperado**: Respuesta HTTP 204 No Content. Al no estar referenciado en ninguna rutina, el ejercicio se elimina lógicamente y desaparece del catálogo activo.
   - A continuación, en la vista **Zenith · Rutinas**, pulsar "Editar" en `Torso fuerza e hipertrofia`, asociar un ejercicio propio a uno de sus huecos y pulsar "Guardar rutina".
   - Regresar a la vista **Zenith · Ejercicios**, localizar ese ejercicio propio que ahora está en uso dentro de la rutina y pulsar "Eliminar".
   - Confirmar el diálogo en pantalla.
   - **Resultado esperado**: Respuesta HTTP 200 OK. El backend detecta que el ejercicio está en uso en `zenith_routine_slot_options` e impide su eliminación, archivándolo automáticamente con `is_active = false`. La consola muestra el aviso indicando que el ejercicio está en uso en rutinas y ha sido archivado en lugar de eliminarse, pasando su distintivo a "Archivado". En esa fila el usuario puede pulsar "Recuperar" o "Archivar" para alternar su estado.

---

## Recorrido manual de la Fase 8.2 desde la consola de pruebas

Para verificar de forma interactiva en la consola de pruebas (`http://localhost:8000/console`) el funcionamiento de los entrenamientos de fuerza, series descendentes, concurrencia, finalización con marcas batidas, historial, cardio y estadísticas:

1. **Empezar una sesión desde una rutina**:
   - Iniciar sesión en la consola con un usuario que tenga concedida y activada la aplicación `zenith`.
   - Navegar a la vista **Zenith · Entrenar**.
   - En el formulario para empezar entrenamiento, seleccionar en el desplegable de rutina base la rutina `Torso fuerza e hipertrofia`.
   - Enviar el formulario para iniciar la sesión.
   - **Resultado esperado**: Notificación de éxito HTTP 201 Created. La llamada `POST /api/v1/zenith/workouts` precarga el documento completo con los ejercicios, las series planificadas y los descensos vacíos, estableciendo la versión inicial en 1 y el estado en curso. El editor de entrenamiento se despliega en pantalla mostrando los bloques de ejercicios.
   - Si se intentara iniciar otra sesión simultáneamente, la API respondería HTTP 409 Conflict con el identificador del entrenamiento en curso.

2. **Anotar series (una descendente con un descenso) y pulsar "Guardar"**:
   - En la vista **Zenith · Entrenar**, dentro del editor de la sesión en curso:
     - En el primer ejercicio (`PRESS DE BANCA`), rellenar la primera serie regular: teclear un peso de `85 kg`, `8` repeticiones y un RPE de `8,0`.
     - En el segundo ejercicio (`REMO CON BARRA`), en la serie descendente: teclear en la serie principal un peso de `75 kg`, `10` repeticiones y un RPE de `10,0`. En su descenso asociado, teclear un peso de `55 kg`, `6` repeticiones y un RPE de `10,0`.
     - Dejar el resto de series planificadas sin repeticiones anotadas.
   - Pulsar el botón **Guardar**.
   - **Resultado esperado**: Notificación de éxito HTTP 200 OK. La llamada `PUT /api/v1/zenith/workouts/{workout}` persiste el documento completo, conservando los identificadores de ejercicios, series y descensos, fijando la fecha de completado en las series con repeticiones anotadas e incrementando la versión a 2.

3. **Pulsar "Terminar" y ver las marcas batidas**:
   - En la vista **Zenith · Entrenar**, pulsar el botón **Terminar**.
   - **Resultado esperado**: Notificación de éxito HTTP 200 OK. La llamada `POST /api/v1/zenith/workouts/{workout}/complete` ejecuta la limpieza del entrenamiento: elimina las series principales que quedaron sin repeticiones, elimina los descensos vacíos, reordena de forma contigua las posiciones desde 0, cambia el estado a completado y actualiza las marcas personales en la base de datos.
   - El bloque de marcas personales batidas se despliega en la interfaz, mostrando los nuevos récords conseguidos en la sesión (peso máximo y 1RM estimada superados para `PRESS DE BANCA` y `REMO CON BARRA`).

4. **Ver la sesión en el historial con "Ver"**:
   - Navegar a la vista **Zenith · Historial**.
   - La tabla de historial muestra las sesiones completadas ordenadas descendentemente por fecha y hora de finalización, reflejando el entrenamiento de fuerza recién concluido con su duración, volumen total y series completadas.
   - En la fila correspondiente a esa sesión, pulsar el botón **Ver**.
   - **Resultado esperado**: Se abre el panel con el detalle completo de la sesión (`GET /api/v1/zenith/workouts/{workout}`), mostrando cada ejercicio realizado, sus series efectivas y el descenso completado.

5. **Registrar un cardio**:
   - En la misma vista **Zenith · Historial**, situarse en el formulario para registrar cardio.
   - Seleccionar la actividad `Correr`, fijar la fecha y hora de inicio de hoy a las `08:00`, teclear una duración de `35` minutos, una distancia de `6,20` km, `380` calorías, `152` pulsaciones medias y `5100` pasos.
   - Enviar el formulario.
   - **Resultado esperado**: Notificación de éxito HTTP 201 Created. La llamada `POST /api/v1/zenith/workouts/cardio` almacena la sesión con tipo cardio y estado completado. El listado de historial se actualiza de inmediato mostrando la nueva fila de cardio con su distancia y duración.

6. **Ver el resumen y la tabla de marcas**:
   - Navegar a la vista **Zenith · Marcas y estadísticas**.
   - En la parte superior, la llamada `GET /api/v1/zenith/stats/summary` presenta el resumen estadístico con el total de sesiones de fuerza y cardio, los días entrenados, el volumen total acumulado en kilogramos, las series efectivas, la duración total y la distancia de cardio (`6,20 km`), junto con los desgloses por grupo muscular y evolución semanal.
   - En la sección inferior, la tabla de marcas muestra los récords vigentes por ejercicio (`GET /api/v1/zenith/personal-bests`), detallando para cada uno el peso máximo alcanzado (con sus repeticiones y fecha) y la 1RM estimada (calculada mediante la fórmula de Brzycki) con su fecha respectiva.

7. **Pulsar "Reconstruir marcas"**:
   - En la vista **Zenith · Marcas y estadísticas**, pulsar el botón **Reconstruir marcas**.
   - **Resultado esperado**: Notificación de éxito HTTP 200 OK. La llamada `POST /api/v1/zenith/personal-bests/rebuild` adquiere bloqueo exclusivo sobre la cuenta, analiza íntegramente todas las series de todos los entrenamientos completados, recalcula de forma idempotente las marcas de cada ejercicio y actualiza la proyección en base de datos. La tabla de marcas en pantalla se recarga confirmando que todos los récords coinciden con el historial de sesiones.

---

## Recorrido manual de la Fase 8.3 desde la consola de pruebas

Para verificar de forma interactiva en la consola de pruebas (`http://localhost:8000/console`) el funcionamiento del plan semanal, plantillas reutilizables, justificantes de racha y logros:

1. **Asignar rutinas a dos días y "Guardar plan"**:
   - Iniciar sesión en la consola con un usuario que disponga de la aplicación `zenith` concedida y activada.
   - Navegar a la vista **Zenith · Plan semanal**.
   - En el formulario del plan de entrenamiento, escribir en número de semanas `1`.
   - En la tabla de planificación, seleccionar en el desplegable del martes la rutina `Torso Hipertrofia` y en el desplegable del jueves la rutina `Torso Fuerza e Hipertrofia`. Dejar el resto de días sin rutina seleccionada (días de descanso).
   - Pulsar el botón **Guardar plan**.
   - **Resultado esperado**: Notificación de éxito HTTP 200 OK. La llamada `PUT /api/v1/zenith/plan` almacena el plan vigente asignando las rutinas a los dos días indicados y estableciendo el resto como descanso.

2. **Ver "Hoy"**:
   - En la misma vista **Zenith · Plan semanal**, observar la tarjeta **Hoy**.
   - **Resultado esperado**: Notificación de éxito HTTP 200 OK. La llamada `GET /api/v1/zenith/plan/day` muestra la fecha de hoy, la rutina programada para el día actual según la rotación activa y el estado indicando si ya se ha completado algún entrenamiento de fuerza en la fecha local.

3. **"Guardar como plantilla" y "Aplicar"**:
   - En la vista **Zenith · Plan semanal**, en el campo de texto para plantilla junto al guardado, teclear `Ciclo de 2 días de fuerza`.
   - Pulsar el botón **Guardar como plantilla**.
   - **Resultado esperado**: Notificación de éxito HTTP 201 Created. La llamada `POST /api/v1/zenith/plan/save-as-template` genera una copia independiente del plan vigente. La nueva plantilla figura en la tabla "Plantillas de plan" con 1 semana y 2 días asignados.
   - A continuación, en la fila correspondiente a esa plantilla en la tabla, pulsar el botón **Aplicar**.
   - **Resultado esperado**: Notificación de éxito HTTP 200 OK. La llamada `POST /api/v1/zenith/plan-templates/{template}/apply` aplica la plantilla sobre el plan activo, fija la semana manual en automática y toma como fecha de inicio el día de hoy.

4. **Registrar un justificante y ver cómo cambia el objetivo de la semana**:
   - Navegar a la vista **Zenith · Racha**.
   - En el bloque superior, comprobar el objetivo semanal configurado (por ejemplo `4` días) y el panel de la semana actual con las casillas de lunes a domingo y los indicadores de entrenamientos hechos, pendientes y días restantes.
   - En el formulario para registrar un justificante, seleccionar la fecha de ayer (o de hoy si no se ha entrenado), seleccionar en motivo `Enfermedad (sick)` y en nota escribir `Gripe estacional`.
   - Enviar el formulario para registrar el justificante.
   - **Resultado esperado**: Notificación de éxito HTTP 201 Created. La llamada `PUT /api/v1/zenith/streak-protections/{date}` guarda la protección. En el bloque de la semana actual, la casilla del día pasa a estar marcada como protegida, el objetivo efectivo semanal disminuye de 4 a 3 días y la cifra de entrenamientos que faltan se reduce en 1, manteniendo viva la racha.

5. **"Comprobar logros"**:
   - Navegar a la vista **Zenith · Logros**.
   - La tabla muestra los 33 logros con su descripción, el valor actual calculado desde el historial, el nivel, lo que falta para el siguiente y los niveles guardados.
   - Pulsar el botón **Comprobar logros**.
   - **Resultado esperado**: Notificación de éxito HTTP 200 OK. La llamada `POST /api/v1/zenith/achievements/sync` guarda de forma idempotente en la base de datos los niveles alcanzados que aún no estuvieran concedidos a la cuenta y muestra el aviso con los nuevos niveles desbloqueados.

# Contrato de API

## Disponible en el código

### Servicios y salud
- `GET /api/v1/health`: registrado en `PlatformServiceProvider`. Devuelve estado general (`ok`), timestamp y estado de conectividad con `database`, `redis` y `rabbitmq` (HTTP 200 o 503). No equivale a una prueba completa de consumo del broker.
- `GET /up`: comprobación de salud nativa de Laravel.
- `/api/documentation`: Swagger UI interactivo generado por L5 Swagger. Expone la documentación interactiva y permite probar los endpoints de salud y autenticación.
- `/`: vista inicial del framework.
- `GET /sanctum/csrf-cookie`: cookie CSRF para clientes de primera parte; no autentica por sí sola.

### Flujo de autenticación de primera parte (`routes/api.php`)
- `POST /api/v1/auth/register`: recibe `name`, `email`, `password` e `invitation_token`. Exige invitación válida no expirada, crea la cuenta con estado `active` y rol `user` (ignorando roles enviados por cliente), consume la invitación de forma atómica y establece sesión de primera parte (HTTP 201).
- `POST /api/v1/auth/login`: recibe `email` y `password`. Autentica cuentas en estado `active`, rota la sesión, actualiza `last_login_at` y devuelve la identidad mínima (HTTP 200). Rechaza credenciales inválidas y cuentas inactivas con error genérico (HTTP 422).
- `GET /api/v1/auth/me`: requiere sesión activa de Sanctum (`auth:sanctum`). Devuelve el usuario autenticado (`id`, `name`, `email`, `status`, `role`). Solicitudes anónimas o con cuenta inactiva devuelven HTTP 401.
- `POST /api/v1/auth/logout`: requiere sesión autenticada. Cierra la sesión web, la invalida y regenera el token CSRF (HTTP 204).

Las rutas de autenticación aplican middleware `web` y validación estricta. `register` y `login` comparten un límite de 10 peticiones por minuto por IP (`throttle:auth`); `me` y `logout` usan un límite aparte de 120 por minuto por cuenta (`throttle:session`).

### Endpoints de administración (`/api/v1/admin`)

Rutas administrativas agrupadas bajo el prefijo `/api/v1/admin`. Aplican los middleware `web`, `account.session`, `auth:sanctum`, `can:platform.admin` y `throttle:session` (120 peticiones por minuto por cuenta). Requieren autenticación válida con cuenta activa y rol `admin`; las solicitudes de usuarios sin dicho permiso responden HTTP 403 Forbidden.

#### Estructura común de listados paginados (`data` + `meta`)

Todos los listados administrativos (`/api/v1/admin/users`, `/api/v1/admin/invitations`, `/api/v1/admin/audit`) devuelven un objeto JSON estructurado con:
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

No existen todavía endpoints para aplicaciones, Flowt o Zenith.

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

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

No existen todavía endpoints para aplicaciones, administración, Flowt o Zenith.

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

## Recorrido manual desde Swagger UI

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

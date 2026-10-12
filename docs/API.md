# Contrato de API

## Disponible en el código

### Servicios y salud
- `GET /api/v1/health`: registrado en `PlatformServiceProvider`. Devuelve estado general (`ok`), timestamp y estado de conectividad con `database`, `redis` y `rabbitmq` (HTTP 200 o 503). No equivale a una prueba completa de consumo del broker.
- `GET /up`: comprobación de salud nativa de Laravel.
- `/api/documentation`: Swagger UI interactivo generado por L5 Swagger. Actualmente solo expone `/api/v1/health`.
- `/`: vista inicial del framework.
- `GET /sanctum/csrf-cookie`: cookie CSRF para clientes de primera parte; no autentica por sí sola.

### Flujo de autenticación de primera parte (`routes/api.php`)
- `POST /api/v1/auth/register`: recibe `name`, `email`, `password` e `invitation_token`. Exige invitación válida no expirada, crea la cuenta con estado `active` y rol `user` (ignorando roles enviados por cliente), consume la invitación de forma atómica y establece sesión de primera parte (HTTP 201).
- `POST /api/v1/auth/login`: recibe `email` y `password`. Autentica cuentas en estado `active`, rota la sesión, actualiza `last_login_at` y devuelve la identidad mínima (HTTP 200). Rechaza credenciales inválidas y cuentas inactivas con error genérico (HTTP 422).
- `GET /api/v1/auth/me`: requiere sesión activa de Sanctum (`auth:sanctum`). Devuelve el usuario autenticado (`id`, `name`, `email`, `avatar_url`, `status`, `role`). Solicitudes anónimas devuelven HTTP 401.
- `POST /api/v1/auth/logout`: requiere sesión autenticada. Cierra la sesión web, la invalida y regenera el token CSRF (HTTP 204).

Las rutas de autenticación aplican middleware `web`, rate limiting (`throttle:auth`, 10 peticiones por minuto por IP) y validación estricta.

> [!NOTE]
> Estos endpoints de autenticación están implementados y probados en código, pero **aún no están descritos en OpenAPI ni en Swagger UI**. Su documentación en el contrato OpenAPI y su recorrido ejecutable desde Swagger corresponden a la Fase 1.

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

Actualmente coexisten tres representaciones:
- `docs/openapi/openapi.yaml`: especificación YAML manual.
- Atributos PHP en controladores (L5 Swagger).
- `storage/api-docs/api-docs.json`: especificación JSON consumida por Swagger UI.

Swagger está configurado para servir el JSON de `storage`. En la Fase 1 se formalizará la especificación de los endpoints de autenticación y se cerrará la política de generación reproducible (decisión D-06). Cualquier nueva ruta debe entregarse con pruebas de respuesta, permisos y contrato sincronizado.

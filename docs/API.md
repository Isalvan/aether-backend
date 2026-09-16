# Contrato de API

## Disponible en el código

- `GET /api/v1/health`: registrado en PlatformServiceProvider. Devuelve estado, timestamp y servicios database/redis/rabbitmq. HTTP 200 o 503. No equivale a una prueba completa de publicación/consumo del broker.
- `GET /up`: salud proporcionada por Laravel.
- `/api/documentation`: Swagger UI configurada por L5 Swagger.
- `/`: página inicial del framework.
- `GET /sanctum/csrf-cookie`: cookie CSRF para clientes de primera parte; no autentica por sí sola.

No hay endpoints de usuarios, invitaciones, login, aplicaciones, Flowt o Zenith. `routes/api.php` está vacío. La disponibilidad en ejecución se verifica con `route:list` y peticiones, no solo leyendo estos archivos.

## Contrato objetivo

REST JSON versionado bajo `/api/v1`. El cliente envía `Accept: application/json`. Validación en servidor, autorización antes de exponer datos y paginación de listados grandes. Campos de propietario y privilegios no se confían al cliente.

Los códigos deben expresar el resultado: 200/201/204 para éxito; 401 sin sesión válida; 403 sin permiso; 404 recurso inexistente o no visible según política; 409 conflicto; 422 validación; 429 límite de peticiones; 503 indisponibilidad. Definir por endpoint el uso concreto y cubrirlo en pruebas.

El formato común de errores, paginación y correlación se cierra en I1 antes del primer endpoint de negocio. No existe todavía un envelope implementado y no debe inventarse uno distinto en cada módulo. Nunca devolver excepciones SQL, tokens ni trazas en respuestas públicas.

## Contratos a definir en I1

Registro con invitación, inicio/cierre de sesión e identidad actual. Por operación fijar método, URL, datos, respuestas, requisitos de sesión/CSRF, validación, rate limiting y ejemplos sin datos reales. Esta lista no asigna rutas definitivas ni declara operaciones disponibles.

La sesión de primera parte usa Sanctum con cookies; no sustituirla por tokens persistentes en localStorage. La cookie de sesión es HttpOnly; la cookie CSRF que lea el cliente sigue el mecanismo del framework y no es una credencial de sesión.

## I1 — contrato de sesión

- Sanctum está instalado y el middleware `statefulApi` está activo para rutas API.
- `SANCTUM_STATEFUL_DOMAINS` define los hosts de frontends de primera parte.
- `CORS_ALLOWED_ORIGINS` define orígenes explícitos; se envían credenciales y nunca se usa `*`.
- Registro, login, logout e identidad actual se implementan en I2–I3; esta tarea solo deja preparado y probado el contrato de cookies/CSRF/CORS.

## Flujo de acceso disponible (I2–I3)

- `POST /api/v1/auth/register`: `name`, `email`, `password` e `invitation_token`; requiere cookie CSRF y crea una cuenta `active`.
- `POST /api/v1/auth/login`: `email` y `password`; requiere cookie CSRF y establece sesión.
- `GET /api/v1/auth/me`: requiere sesión Sanctum.
- `POST /api/v1/auth/logout`: requiere sesión Sanctum y cookie CSRF; invalida la sesión.

Las respuestas de validación son `422`, credenciales anónimas reciben `401` y el límite de autenticación es de 10 solicitudes por minuto y dirección IP. Verificación y recuperación por correo siguen fuera del MVP.

## OpenAPI

Hay tres representaciones actuales: `docs/openapi/openapi.yaml`, atributos PHP y `storage/api-docs/api-docs.json`. Swagger está configurado para leer JSON de storage; editar el YAML no garantiza actualizar la UI.

Hasta resolver D-06, contrastar los tres al cambiar una ruta. No editar únicamente el JSON generado. La política elegida debe indicar fuente, generación y comprobación reproducible; `php artisan l5-swagger:generate` es el comando disponible del paquete, cuya salida debe verificarse en el entorno antes de declararla actualizada.

Una ruta se entrega con pruebas de respuestas y permisos, documentación coincidente y ejemplos sin secretos. Las rutas propuestas se describen como futuras hasta implementarse.

# Estado del proyecto

Revisión: 2026-10-12. Alcance: copia local, inspección estática y resultados de verificación en Docker.

## Resumen

Cierre de la Fase 1 (entrar y salir). La Fase 0 está integrada en `main` (PR #11). La Fase 1 está implementada y verificada en la rama `feat/12/fase-1-entrar-y-salir` (issue #12), pendiente de integrar mediante Pull Request.

El flujo de acceso de primera parte (`POST /api/v1/auth/register`, `POST /api/v1/auth/login`, `GET /api/v1/auth/me`, `POST /api/v1/auth/logout`) está descrito en OpenAPI y se puede recorrer desde Swagger UI. Las cuentas `disabled` o `deleted` pierden también las sesiones abiertas. Flowt y Zenith continúan con `.gitkeep`.

## Inventario

| Área | Evidencia | Estado |
| --- | --- | --- |
| Stack | PHP 8.5 (`php:8.5-fpm-alpine`) y Laravel 13 en contenedor `app` | Verificado en Docker |
| Infraestructura | Compose: app, Nginx 1.26, PostgreSQL 15.10, Redis 7.4, RabbitMQ 3.13 | Verificado en Docker |
| Modularidad | Autoload Platform/Flowt/Zenith y PlatformServiceProvider | Estructura inicial |
| Salud | HealthCheckController (`/api/v1/health`), `/up` y Swagger UI (`/api/documentation`) | Responden 200; PostgreSQL, Redis y RabbitMQ en ok |
| Usuarios | User y migración users | UUIDv7, correo normalizado, rol, estados, soft delete e índice único parcial para cuentas no eliminadas |
| Invitaciones | 5 acciones, modelo, migración y comando `aether:invite` | Integrado con registro HTTP |
| Calidad | Pest, Larastan nivel 5 y Pint | 68 pruebas y 285 aserciones pasan; Larastan sin errores; Pint correcto en 72 archivos |
| Datos | 7 migraciones aplicadas en la base de desarrollo | Núcleo técnico, usuarios, invitaciones, unicidad parcial, tokens de Sanctum y `session_version` |
| Pruebas | 10 archivos de pruebas en `tests/` contra base aislada `aether_backend_testing` | 68 pruebas, 285 aserciones; aislamiento verificado por guardia |
| Sanctum | Sanctum v4, `statefulApi`, cookies de sesión y CSRF, CORS restrictivo | Verificado en pruebas y configuración |
| API | Health, /up, Swagger UI y endpoints de acceso (`/register`, `/login`, `/me`, `/logout`) | Implementados y descritos en OpenAPI desde atributos PHP |
| Sesiones | `session_version`, middleware `account.session`, acciones y comandos `aether:user:disable` / `aether:user:enable` | Verificado en pruebas y en navegador |

## Pendiente

- **Fase 2 (Administración)**: Bootstrap de admin por comando, API administrativa de usuarios, invitaciones, estados y roles, protección del último admin y auditoría básica.
- **Fases 3 a 9**: Catálogo y acceso a apps (Fase 3), Google OAuth y contraseñas (Fase 4), outbox y eventos RabbitMQ (Fase 5), despliegue en casa (Fase 6), Flowt (Fase 7), Zenith (Fase 8), Ecosistema (Fase 9).

## Diferencias y riesgos vigentes

1. **Exposición en endpoint de salud**: `GET /api/v1/health` expone mensajes de excepción en el payload JSON ante fallos y únicamente comprueba conexión TCP en RabbitMQ. Endurecer antes de exposición pública.
2. **Puertos publicados en desarrollo**: Docker Compose publica puertos de los servicios de datos al host (PostgreSQL 5432, Redis 6379, RabbitMQ 5672/15672). Configuración local para depuración, no apta para despliegue público.
3. **Colas y broker**: `.env.example` usa Redis para colas técnicas; la integración de negocio relevante requerirá RabbitMQ, transactional outbox y workers dedicados (Fase 5).
4. **Restauración de cuentas**: restaurar una cuenta eliminada la devuelve a `active` con su contraseña anterior; las sesiones antiguas no reviven. Revisar esta política al diseñar la API de administración (Fase 2).
5. **Trampa de `REDIS_HOST` en entorno local**: Si `.env` define `REDIS_HOST` dos veces (por ejemplo, manteniendo el bloque por defecto de Laravel con `127.0.0.1` al final), el health devuelve 503 y las sesiones fallan en el contenedor. Debe mantenerse un único `REDIS_HOST=redis`.

## Verificaciones

### Fase 1 (verificación local 2026-10-12)

Verificación en Docker (PHP 8.5.11, Laravel 13.35.0) desde la rama `feat/12/fase-1-entrar-y-salir` (issue #12):
- **Pest**: 68 pruebas, 285 aserciones, todas pasan contra la base aislada.
- **Larastan nivel 5**: sin errores (`--memory-limit=512M`). **Pint `--test`**: correcto en 72 archivos.
- **OpenAPI**: `php artisan l5-swagger:generate` produce `/api/v1/health` y las cuatro rutas de acceso con cuerpos, respuestas y esquemas. Los atributos PHP son la fuente única (D-06); se eliminó el YAML manual y el JSON generado ya no se versiona.
- **Recorrido en navegador** desde el origen de Swagger UI, sin cabecera CSRF manual: registro 201, identidad 200, logout 204, identidad 401, login 200. Tras `aether:user:disable` con la sesión abierta: identidad 401 y login 422.
- **Hallazgo corregido**: Laravel adelanta `Authenticate` por prioridad de middleware y el control de sesión de cuenta no se ejecutaba para cuentas eliminadas; se antepone en la lista de prioridad (`bootstrap/app.php`).
- **Hallazgo corregido (prueba del propietario)**: sin `Accept: application/json`, un anónimo recibía 500 (`Route [login] not defined`). La API responde ahora siempre en JSON y no redirige a anónimos (`bootstrap/app.php`).
- **Rendimiento local**: `vendor` pasa a un volumen Docker; las peticiones bajan de 2–5 s a menos de 100 ms y Pest de 34 s a 11 s.
- **Estado de entrega**: verificada localmente; pendiente de integración en `main` mediante Pull Request.

### Fase 0 (verificación local 2026-10-12)

Verificación completa en entorno Docker Desktop arrancado desde la rama `chore/10/fase-0-poner-orden` (issue #10):
- **Pest**: 34 pruebas, 99 aserciones, todas pasan contra la base aislada `aether_backend_testing`.
- **Larastan nivel 5**: sin errores (ejecutado con `--memory-limit=512M`).
- **Pint `--test`**: correcto en 56 archivos sin discrepancias de formato.
- **Migraciones**: 6 migraciones aplicadas correctamente en la base de desarrollo.
- **Servicios HTTP**: `GET /api/v1/health` responde 200 con PostgreSQL, Redis y RabbitMQ en `ok`; `/up` y `/api/documentation` (Swagger UI) responden 200.
- **Aislamiento de persistencia**: La guardia de `tests/bootstrap.php` valida la base exclusiva y rechaza cualquier conexión no autorizada; la base de desarrollo permanece intacta durante la ejecución de la suite.
- **Endpoints de negocio**: Implementados en `routes/api.php` y verificados funcionalmente (`POST /api/v1/auth/register`, `POST /api/v1/auth/login`, `GET /api/v1/auth/me`, `POST /api/v1/auth/logout`), pendientes de contrato OpenAPI en Fase 1.
- **Recorrido manual**: invitación con `aether:invite`, registro 201, identidad 200, logout 204, identidad 401 y login 200 contra `http://localhost:8000`; sin cabecera CSRF el registro devuelve 419.
- **Entorno de pruebas**: el contenedor define `APP_ENV=local` como variable real y anulaba el entorno `testing`; se fuerza desde `phpunit.xml` y `tests/bootstrap.php`. `composer audit` sin avisos.
- **Estado de entrega**: integrada en `main` mediante el PR #11.

---

### Histórico de verificaciones previas

#### Trabajo de aislamiento de pruebas (verificación local 2026-09-16)

En la rama `chore/aislar-base-pruebas` se añadió la configuración de PHPUnit para `aether_backend_testing`/`aether_testing_user`, una guardia previa en `tests/bootstrap.php`, la inicialización Docker de la base aislada y el procedimiento documentado. El 2026-09-16, con Docker Desktop activo, `./vendor/bin/pest --list-tests` pasó la guardia y `./vendor/bin/pest tests/Feature/UserTest.php` pasó 9 pruebas; la base de desarrollo conservó sus migraciones y el usuario de pruebas fue rechazado al intentar conectarse a ella. `git diff --check` no reportó errores.

#### Verificación de fundamentos (verificación local 2026-09-16)

El 2026-09-16, en Docker Desktop y contra `aether_backend_testing`, Pest completo pasó con 15 pruebas y 38 aserciones. Larastan pasó con `--memory-limit=512M`; el límite predeterminado de 128M provocaba un crash sin diagnóstico de código. Pint detectó un único problema en `tests/Feature/UserTest.php`, se corrigió con Pint sobre ese archivo y la comprobación final pasó en 38 archivos.

#### Cierre de diferencias de Identity (verificación local 2026-09-16)

D-01, D-02 y D-03 quedaron aceptadas en ADR-0001. Se añadió la unicidad parcial del correo para cuentas no eliminadas, la exigencia de cuenta activa al aceptar y el consumo con `lockForUpdate()` dentro de una transacción. La prueba `ZZInvitationConcurrencyTest` ejerce el bloqueo con dos conexiones PostgreSQL reales. Verificación: Pest 27 pruebas y 67 aserciones, Larastan sin errores con `--memory-limit=512M` y Pint correcto en 50 archivos.

#### Contrato Sanctum y sesión (verificación local 2026-09-16)

Sanctum v4 quedó instalado y publicado, con `statefulApi`, cookie CSRF, CORS con credenciales y orígenes explícitos. `SanctumContractTest` pasó 3 pruebas y 8 aserciones.

#### Flujo de autenticación primera parte (verificación local 2026-09-16)

Implementado el flujo HTTP de primera parte: `POST /api/v1/auth/register` exige invitación válida y crea la cuenta activa; `POST /api/v1/auth/login` rota la sesión y rechaza credenciales inválidas o cuentas no activas; `GET /api/v1/auth/me` devuelve identidad mínima; `POST /api/v1/auth/logout` invalida sesión y token CSRF. Se aplican validación, rate limiting y rechazo de roles enviados por cliente. Verificación realizada en Docker contra la base aislada.

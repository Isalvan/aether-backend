# Estado del proyecto

Revisión: 2026-10-12. Alcance: copia local, inspección estática y resultados de verificación en Docker.

## Resumen

Cierre de la Fase 5 (Eventos y notificaciones). Las fases 0 a 4 están integradas en `main` (PR #11, #13, #15, #17 y #19). La Fase 5 está implementada y verificada en la rama `feat/20/fase-5-eventos-y-notificaciones` (issue #20), pendiente de integrar mediante Pull Request.

Se incorporan los eventos de integración sobre RabbitMQ (sobre versionado, bandeja de salida transaccional, publicación recuperable, consumo idempotente, reintentos limitados, cola de fallos y reproceso auditado) y las notificaciones internas con bandeja por usuario. Tres procesos nuevos en Docker Compose: `outbox`, `consumers` y `scheduler`. La consola de pruebas gana las vistas "Notificaciones" y "Admin · Eventos" y un modo oscuro. El flujo de Google de la Fase 4 quedó verificado contra Google real el 2026-10-12. Flowt y Zenith continúan con `.gitkeep`.

## Inventario

| Área | Evidencia | Estado |
| --- | --- | --- |
| Stack | PHP 8.5 (`php:8.5-fpm-alpine`) y Laravel 13 en contenedor `app` | Verificado en Docker |
| Infraestructura | Compose: app, Nginx 1.26, PostgreSQL 15.10, Redis 7.4, RabbitMQ 3.13 | Verificado en Docker |
| Modularidad | Autoload Platform/Flowt/Zenith y PlatformServiceProvider | Estructura inicial |
| Salud | HealthCheckController (`/api/v1/health`), `/up` y Swagger UI (`/api/documentation`) | Responden 200; PostgreSQL, Redis y RabbitMQ en ok |
| Usuarios | User y migración users | UUIDv7, correo normalizado, rol, estados, soft delete, índice único parcial para cuentas no eliminadas; restauración en disabled e invalidación por session_version |
| Invitaciones | 5 acciones, modelo, migración, comando `aether:invite` y API admin | Integrado con registro HTTP y administración |
| Administración | Endpoints `/api/v1/admin/*`, gate `platform.admin`, protección del último admin y comandos Artisan | Verificado en Docker y descrito en OpenAPI |
| Auditoría | Tabla `audit_entries` y acciones de auditoría en `Platform\Audit` | Inmutable, transaccional, metadatos sanitizados, actor nulo para consola |
| Aplicaciones | Módulo `Platform/Applications`, 11 endpoints, regla de acceso única (`ApplicationAccess`) y middleware `app.access` | Verificado en pruebas y en navegador |
| Consola de pruebas | `/console` (`resources/console/`), solo con `AETHER_DEV_CONSOLE=true` y entorno local | Verificada en navegador; no es el CRM definitivo |
| Google e identidades | Socialite, `user_identities`, redirect y callback, vincular y desvincular | Verificado en pruebas con proveedor simulado y contra Google real (registro con invitación, vinculación e inicio de sesión) |
| Credenciales | Cambio de contraseña, cierre de otras sesiones, restablecimiento por administrador | Verificado en pruebas y en navegador |
| Eventos | `Platform\Events`: sobre, bandeja de salida, publicador, consumo con reintentos y cola de fallos, 6 endpoints de administración, 4 comandos | Verificado en pruebas contra RabbitMQ real y accionando la consola, incluida la caída del broker |
| Notificaciones | `Platform\Notifications`: contrato `SendNotification`, 5 endpoints, consumidor de eventos y limpieza | Verificado en pruebas y en navegador |
| Calidad | Pest, Larastan nivel 5 y Pint | 817 pruebas y 4344 aserciones pasan; Larastan sin errores; Pint correcto en 266 archivos |
| Datos | 15 migraciones aplicadas en la base de desarrollo | Añade `outbox_messages`, `consumed_messages` y `notifications` |
| Pruebas | Pruebas en `tests/` contra base aislada `aether_backend_testing` | 263 pruebas, 1393 aserciones; aislamiento verificado por guardia |
| Sanctum | Sanctum v4, `statefulApi`, cookies de sesión y CSRF, CORS restrictivo | Verificado en pruebas y configuración |
| API | Health, /up, Swagger UI, acceso (`/register`, `/login`, `/me`, `/logout`) y administración (`/api/v1/admin/*`) | Implementados y descritos en OpenAPI desde atributos PHP |
| Sesiones | `session_version`, middleware `account.session`, acciones y comandos `aether:user:disable` / `aether:user:enable` / `aether:admin:grant` / `aether:admin:revoke` | Verificado en pruebas y en navegador |

## Pendiente

- **Fase 5 (Eventos y notificaciones)**: Implementada y verificada localmente; pendiente de integración en `main` mediante Pull Request.
- **Fases 6 a 9**: Despliegue en casa (Fase 6), Flowt (Fase 7), Zenith (Fase 8), Ecosistema (Fase 9).
- El middleware `app.access` todavía no protege rutas reales (llegará con Flowt). No hay CI: la verificación es local (Fase 6).

## Diferencias y riesgos vigentes

1. **Exposición en endpoint de salud**: `GET /api/v1/health` expone mensajes de excepción en el payload JSON ante fallos y únicamente comprueba conexión TCP en RabbitMQ. Endurecer antes de exposición pública.
2. **Puertos publicados en desarrollo**: Docker Compose publica puertos de los servicios de datos al host (PostgreSQL 5432, Redis 6379, RabbitMQ 5672/15672). Configuración local para depuración, no apta para despliegue público.
3. **Colas y broker**: Los eventos de integración usan RabbitMQ con `php-amqplib` directo (ADR-0005); las colas técnicas de Laravel siguen en Redis. Límites aceptados del diseño de eventos en `docs/SECURITY.md`. Los procesos `outbox` y `consumers` no escriben logs por mensaje; su estado se consulta en "Admin · Eventos".
4. **Trampa de `REDIS_HOST` en entorno local**: Si `.env` define `REDIS_HOST` dos veces (por ejemplo, manteniendo el bloque por defecto de Laravel con `127.0.0.1` al final), el health devuelve 503 y las sesiones fallan en el contenedor. Debe mantenerse un único `REDIS_HOST=redis`.

## Verificaciones

### Fase 5 (verificación local 2026-10-12)

Verificación en Docker (PHP 8.5.11, Laravel 13.35.0, RabbitMQ 3.13) desde la rama `feat/20/fase-5-eventos-y-notificaciones` (issue #20):
- **Pest**: 817 pruebas y 4344 aserciones, todas pasan. **Larastan nivel 5**: sin errores. **Pint `--test`**: correcto en 266 archivos. Las pruebas de eventos hablan con el RabbitMQ real usando el prefijo `aether_testing` y cubren rollback, duplicados, reintentos limitados, cola de fallos, caída del broker y reproceso sin duplicar efectos.
- **Accionando la consola con los procesos `outbox` y `consumers` en marcha**: un evento de prueba pasa a `published` en menos de un segundo y genera su notificación; con fallo simulado de 170 segundos, el mensaje recorre las colas de espera (5, 30 y 120 segundos), llega a la cola de fallos tras 4 entregas, y al reprocesarlo se aplica una sola vez y queda auditado (`events.message.reprocessed`). Conceder acceso a una aplicación genera la notificación del usuario; concederlo dos veces genera un solo evento. Marcar como leída, filtro de no leídas y contador del menú funcionan. Un usuario sin rol admin no ve "Admin · Eventos".
- **Caída real del broker** (`docker compose stop rabbitmq`): la consola muestra el broker sin conexión, el evento queda `retrying` con el error de conexión y, al volver RabbitMQ, se publica solo y llega su notificación, sin reiniciar `outbox` ni `consumers`.
- **Modo oscuro de la consola**: revisado por captura en las vistas de acceso y de eventos.
- **Revisión independiente de fiabilidad y seguridad**: nueve hallazgos. Corregidos y con prueba cinco: la limpieza podía borrar la deduplicación de un evento aún reentregable; una caducidad heredada podía borrar un mensaje ya aparcado; un mensaje sin identificador válido no podía gestionarse desde administración; reprocesar o descartar podía quedar sin auditoría si fallaba la confirmación (ahora la auditoría se confirma antes); el publicador no atendía la parada entre mensajes de un lote. Los otros cuatro se documentan como límites aceptados en `docs/SECURITY.md`.
- **No verificado**: parada con SIGTERM de los procesos bajo carga real, comportamiento con varios procesos `outbox` o `consumers` simultáneos fuera de las pruebas, y la ejecución efectiva de las tareas programadas de limpieza (solo comprobado que quedan registradas con `schedule:list` y que los comandos funcionan en pruebas).
- **Estado de entrega**: verificada localmente; pendiente de integración en `main` mediante Pull Request.

### Fase 4 (verificación local 2026-10-12; integrada en `main` mediante el PR #19)

Verificación en Docker (PHP 8.5.11, Laravel 13.35.0) desde la rama `feat/18/fase-4-google-y-contrasena` (issue #18):
- **Pest**: 615 pruebas, 3508 aserciones, todas pasan. **Larastan nivel 5**: sin errores. **Pint `--test`**: correcto en 200 archivos.
- **Contraseña y sesiones, accionando la consola**: contraseña actual incorrecta rechazada con error en el campo; cambio correcto; la sesión actual sigue viva y otra sesión abierta antes responde 401; la contraseña antigua deja de valer; cerrar las demás sesiones conserva la actual.
- **Restablecimiento**: el administrador emite un token de 64 caracteres visible una vez; token inventado y token reutilizado reciben el mismo error genérico; el restablecimiento no inicia sesión y cierra las sesiones abiertas.
- **Google**: sin credenciales, todas las rutas vuelven con `code=not_configured` y la consola lo explica. Con un identificador de cliente ficticio, la redirección a Google incluye `state` y los scopes `openid profile email`; un `state` falso y una cancelación vuelven con `code=provider_error`. El intercambio real con Google solo está cubierto con el proveedor simulado en pruebas.
- **Revisión de seguridad independiente**: cuatro hallazgos, todos corregidos y con prueba: una sesión revocada podía conservarse mediante una petición simultánea (la versión de sesión se comprueba ahora bajo bloqueo); cambiar la contraseña no anulaba un restablecimiento pendiente; el token de invitación viajaba en la URL al registrarse con Google (ahora se envía por POST y se guarda en la sesión); una contraseña con byte nulo provocaba un 500.
- **Google real (2026-10-12)**: con credenciales OAuth del propietario, registro con invitación mediante Google, identidad vinculada e inicio de sesión comprobados contra Google.
- **Estado de entrega**: integrada en `main` mediante el PR #19.

### Fase 3 (verificación local 2026-10-12; integrada en `main` mediante el PR #17)

Verificación en Docker (PHP 8.5.11, Laravel 13.35.0) desde la rama `feat/16/fase-3-aplicaciones` (issue #16):
- **Pest**: 453 pruebas, 2253 aserciones, todas pasan. **Larastan nivel 5**: sin errores. **Pint `--test`**: correcto en 163 archivos.
- **OpenAPI**: 27 operaciones y 37 esquemas generados desde atributos.
- **Recorrido en navegador con dos cuentas**: alta de la aplicación `flowt` 201; clave repetida, clave inválida, secreto en `public_config` y `key` en PATCH 422; usuario sin concesión no la ve y recibe 404 al activarla, igual que con una inexistente; usuario sin rol 403 en administración; concesión 200; el usuario la ve, la activa, la desactiva y la reactiva; aplicación deshabilitada deja de estar disponible conservando la activación; auditoría con alta, cambios y concesión.
- **Consola de pruebas**: pantallas de cuenta, usuarios, invitaciones, aplicaciones, mis aplicaciones, auditoría y estado cargan datos reales sin errores de JavaScript. Revisión independiente de seguridad sin hallazgos altos; se aplicaron dos medios (cabeceras CSP y `nosniff`, confirmación al deshabilitar una aplicación).
- **Idioma**: los mensajes de validación del framework salen en español (`lang/es`), con el locale fijado en pruebas.
- **Estado de entrega**: verificada localmente; pendiente de integración en `main` mediante Pull Request.

### Fase 2 (verificación local 2026-10-12; integrada en `main` mediante el PR #15)

Verificación en Docker (PHP 8.5.11, Laravel 13.35.0) desde la rama `feat/14/fase-2-administracion` (issue #14):
- **Pest**: 263 pruebas, 1393 aserciones, todas pasan contra la base aislada `aether_backend_testing`.
- **Larastan nivel 5**: sin errores (`--memory-limit=512M`).
- **Pint `--test`**: correcto en 112 archivos.
- **Migraciones**: 8 migraciones aplicadas en la base de desarrollo (incluida `audit_entries`).
- **OpenAPI**: generada especificación para todos los endpoints administrativos (`/api/v1/admin/users`, `/api/v1/admin/invitations`, `/api/v1/admin/audit`).
- **Bootstrap y consola**: Bootstrap sin identidades ni contraseñas en el repositorio mediante `aether:invite` + registro + `aether:admin:grant`. Comandos adicionales `aether:admin:revoke`, `aether:user:disable` y `aether:user:enable` con salida sanitizada.
- **Protección del último administrador**: Impedida la deshabilitación, degradación de rol y borrado del último administrador activo mediante bloqueo pesimista `lockForUpdate()`, respondiendo HTTP 409 Conflict.
- **Restauración de cuentas**: Restaurar una cuenta eliminada la devuelve en estado `disabled`, sustituyendo el retorno automático a `active` previo y requiriendo activación explícita posterior.
- **Auditoría inmutable y transaccional**: Registro en `audit_entries` escrito dentro de la misma transacción de base de datos que el cambio; metadatos sanitizados sin secretos ni datos personales; `actor_type: system` cuando la acción proviene de consola. Las consultas a la auditoría son de solo lectura y no generan entradas.
- **Aislamiento de privilegios**: El permiso `platform.admin` protege exclusivamente el prefijo `/api/v1/admin` y no concede acceso a datos de otros módulos.
- **Estado de entrega**: verificada localmente en `feat/14/fase-2-administracion` (issue #14); pendiente de integración en `main` mediante Pull Request.

### Fase 1 (verificación local 2026-10-12)

Verificación en Docker (PHP 8.5.11, Laravel 13.35.0) desde la rama `feat/12/fase-1-entrar-y-salir` (issue #12):
- **Pest**: 68 pruebas, 285 aserciones, todas pasan contra la base aislada.
- **Larastan nivel 5**: sin errores (`--memory-limit=512M`). **Pint `--test`**: correcto en 72 archivos.
- **OpenAPI**: `php artisan l5-swagger:generate` produce `/api/v1/health` y las cuatro rutas de acceso con cuerpos, respuestas y esquemas. Los atributos PHP son la fuente única (D-06); se eliminó el YAML manual y el JSON generado ya no se versiona.
- **Recorrido en navegador** desde el origen de Swagger UI, sin cabecera CSRF manual: registro 201, identidad 200, logout 204, identidad 401, login 200. Tras `aether:user:disable` con la sesión abierta: identidad 401 y login 422.
- **Hallazgo corregido**: Laravel adelanta `Authenticate` por prioridad de middleware y el control de sesión de cuenta no se ejecutaba para cuentas eliminadas; se antepone en la lista de prioridad (`bootstrap/app.php`).
- **Hallazgo corregido (prueba del propietario)**: sin `Accept: application/json`, un anónimo recibía 500 (`Route [login] not defined`). La API responde ahora siempre en JSON y no redirige a anónimos (`bootstrap/app.php`).
- **Rendimiento local**: `vendor` pasa a un volumen Docker; las peticiones bajan de 2–5 s a menos de 100 ms y Pest de 34 s a 11 s.
- **Estado de entrega**: integrada en `main` mediante el PR #13.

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

# Estado del proyecto

Revisión: 2026-09-16. Alcance: copia local, inspección estática, sin consultar GitHub en vivo ni entornos desplegados.

## Resumen

Fundamentos implementados y comienzo de Platform/Identity. Sin flujo de autenticación usable por los frontends. Flowt y Zenith solo contienen `.gitkeep`.

La revisión partió de `fb05a1c`, rama `feat/8/implementar-sistema-invitaciones`. `main` local apuntaba a `04fce79`: invitaciones aún no integradas en ese main. `origin/*` son referencias locales, no una comprobación actual del remoto. Árbol limpio al comenzar; esta entrega modifica documentación.

## Inventario

| Área | Evidencia | Estado |
| --- | --- | --- |
| Laravel | Lock 12.64.0; Dockerfile PHP 8.4 | Configurado; ejecución no verificada |
| Infraestructura | Compose: app, Nginx, PostgreSQL 15.10, Redis 7.4, RabbitMQ 3.13 | Definida |
| Modularidad | Autoload Platform/Flowt/Zenith y PlatformServiceProvider | Estructura inicial |
| Salud | HealthCheckController | Ruta implementada; RabbitMQ se comprueba por TCP |
| Usuarios | User y migración users | UUIDv7, correo normalizado, rol, estados, soft delete |
| Invitaciones | 5 acciones, modelo, migración y aether:invite | Lógica interna sin endpoints HTTP |
| Calidad | Pest, Larastan nivel 5 y Pint | Configurados; resultados actuales desconocidos |
| Datos | 4 migraciones, 9 tablas | Núcleo técnico, usuarios e invitaciones |
| Pruebas | 6 archivos de casos + Pest.php y TestCase.php | 23 casos declarados; no ejecutados en esta revisión |
| Sentry | Dependencia Composer | Integración y filtrado no certificados |
| API | Health, /up, Swagger y rutas del framework | Sin API de negocio ni autenticación |

`AcceptInvitation` recibe un usuario ya existente; no crea la cuenta. Los enums no constituyen autorización HTTP. Las tablas de sesiones y recuperación no implementan esos flujos.

## Pendiente

Sanctum, Socialite/Google, registro, login/logout, sesión actual, revocación, administración, catálogo de aplicaciones, acceso por usuario, auditoría, notificaciones, outbox, consumidores, CRM, Flowt, Zenith e importadores. No se observa CI ni configuración de producción en el repositorio inspeccionado.

## Diferencias y riesgos

1. `phpunit.xml` usa `aether_backend`, igual que desarrollo por defecto; existen pruebas `RefreshDatabase`. Aislar antes de ejecutar.
2. Objetivo con `pending`; código con `active`, `disabled`, `deleted`. Falta su ciclo de vida.
3. Diseño con `password_hash`/`display_name`; código con `password`/`name`. La unicidad actual también incluye cuentas borradas; el diseño propone índice parcial.
4. Objetivo PHP 8.5/Laravel 13 frente a Docker PHP 8.4 y lock Laravel 12.64.0. Actualización separada, no implícita.
5. `.env.example` usa Redis para colas; objetivo RabbitMQ para eventos relevantes. Sin outbox ni servicios worker/scheduler en Compose.
6. Health expone mensajes de excepciones y solo prueba un puerto RabbitMQ. Endurecer antes de exposición pública.
7. Compose publica puertos de los servicios de datos. Configuración local, no de producción.
8. OpenAPI tiene YAML manual, atributos PHP y JSON de Swagger; falta cerrar política de generación.

## Verificaciones

Revisados código, migraciones, tests, configuración, historial y diff. No se ejecutaron Pest, Larastan o Pint. PHP no estaba en PATH y Docker no ofrecía motor accesible durante la auditoría previa de esta sesión. No demuestra fallo del código ni ausencia de despliegue externo.

No hay un porcentaje de avance medible. Actualizar esta fotografía con fecha, commit, comandos y resultados cuando se verifique el entorno.

## Trabajo F0.1 (verificación local)

En la rama `chore/aislar-base-pruebas` se añadió la configuración de PHPUnit para `aether_backend_testing`/`aether_testing_user`, una guardia previa en `tests/bootstrap.php`, la inicialización Docker de la base aislada y el procedimiento documentado. El 2026-09-16, con Docker Desktop activo, `./vendor/bin/pest --list-tests` pasó la guardia y `./vendor/bin/pest tests/Feature/UserTest.php` pasó 9 pruebas; la base de desarrollo conservó sus 4 migraciones y el usuario de pruebas fue rechazado al intentar conectarse a ella. `git diff --check` no reportó errores. La suite completa, Larastan y Pint quedan para F0.2; F0.1 queda verificada localmente.

## Trabajo F0.2 (verificación local)

El 2026-09-16, en Docker Desktop y contra `aether_backend_testing`, Pest completo pasó con 15 pruebas y 38 aserciones. Larastan pasó con `--memory-limit=512M`; el límite predeterminado de 128M provocó un crash sin diagnóstico de código. Pint detectó un único problema en `tests/Feature/UserTest.php`, se corrigió con Pint sobre ese archivo y la comprobación final pasó en 38 archivos. F0.2 queda verificada localmente.

## Trabajo F0.3 (verificación local)

D-01, D-02 y D-03 quedaron aceptadas en ADR-0001. Se añadió la unicidad parcial del correo para cuentas no eliminadas, la exigencia de cuenta activa al aceptar y el consumo con `lockForUpdate()` dentro de una transacción. La prueba `ZZInvitationConcurrencyTest` ejerce el bloqueo con dos conexiones PostgreSQL reales. Verificación final: Pest 27 pruebas y 67 aserciones, Larastan sin errores con `--memory-limit=512M` y Pint correcto en 50 archivos. F0.3 queda verificada localmente.

## Trabajo F1.I1 (implementación en progreso)

Sanctum v4 quedó instalado y publicado, con `statefulApi`, cookie CSRF, CORS con credenciales y orígenes explícitos. `SanctumContractTest` pasa 3 pruebas y 8 aserciones. Registro, login, logout e identidad siguen fuera de esta unidad y no se presentan como endpoints disponibles.

## Flujo F1.I2–I3 (verificación local)

Implementado el flujo HTTP de primera parte: `POST /api/v1/auth/register` exige invitación válida y crea la cuenta activa; `POST /api/v1/auth/login` rota la sesión y rechaza credenciales inválidas o cuentas no activas; `GET /api/v1/auth/me` devuelve identidad mínima; `POST /api/v1/auth/logout` invalida sesión y token CSRF. Se aplican validación, rate limiting y rechazo de roles enviados por cliente. La suite completa pasa con 34 pruebas y 99 aserciones; Larastan y Pint también pasan. Verificación realizada en Docker contra la base aislada.

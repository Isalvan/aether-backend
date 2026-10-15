# Estado del proyecto

Revisión: 2026-10-12. Alcance: copia local, inspección estática y resultados de verificación en Docker.

## Resumen

Entrega 7.0, previa a Flowt. Las fases 0 a 6 están integradas en `main` (PR #11, #13, #15, #17, #19, #21 y #23). La entrega 7.0 está implementada y verificada en la rama `feat/24/fase-7-0-preferencias-e-inventario` (issue #24), pendiente de integrar mediante Pull Request.

Se incorporan las preferencias comunes de la cuenta (idioma, zona horaria y tema), la edición del nombre de perfil y un inventario de solo lectura de la aplicación Flowt actual con sus diferencias respecto al diseño. El backend no está desplegado públicamente: el propietario decidió ejecutarlo de momento en su equipo y contratar un VPS más adelante. La aplicación Flowt sobre Firebase sigue en uso y convivirá con este backend. Flowt y Zenith continúan con `.gitkeep`.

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
| Producción | `compose.prod.yml`, `docker/prod/` (aplicación, Caddy, copias), `.env.production.example` | Ensayado en local con HTTPS de la autoridad interna de Caddy; sin desplegar |
| Copias | `pg_dump` cifrado con `age`, retención, `restore.sh` | Copia y restauración ensayadas, también sobre la base del entorno de ensayo |
| Observabilidad | `SentryScrubber`, `X-Correlation-Id`, salud con versión | Verificado en pruebas; sin envío real a Sentry (no hay DSN) |
| Cuenta | `Platform\Accounts`: perfil y preferencias (4 endpoints), `UserPreference::forUser()` | Verificado en pruebas y en navegador |
| Calidad | Pest, Larastan nivel 5 y Pint; CI en GitHub Actions | 844 pruebas y 4455 aserciones pasan en local; Larastan sin errores; Pint correcto en 281 archivos |
| Datos | 16 migraciones aplicadas en la base de desarrollo | Añade `user_preferences` |
| Pruebas | Pruebas en `tests/` contra base aislada `aether_backend_testing` | 263 pruebas, 1393 aserciones; aislamiento verificado por guardia |
| Sanctum | Sanctum v4, `statefulApi`, cookies de sesión y CSRF, CORS restrictivo | Verificado en pruebas y configuración |
| API | Health, /up, Swagger UI, acceso (`/register`, `/login`, `/me`, `/logout`) y administración (`/api/v1/admin/*`) | Implementados y descritos en OpenAPI desde atributos PHP |
| Sesiones | `session_version`, middleware `account.session`, acciones y comandos `aether:user:disable` / `aether:user:enable` / `aether:admin:grant` / `aether:admin:revoke` | Verificado en pruebas y en navegador |

## Pendiente

- **Entrega 7.0**: verificada localmente; pendiente de integración en `main`.
- **Fase 6**: integrada; el despliegue público queda para cuando el propietario contrate un VPS.
- **Fase 7 (Flowt)**: entregas 7.1 a 7.5 según `PLAN.md`. Decisiones pendientes del propietario en `docs/flowt/inventario-legacy.md`.
- **Fase 8 (Zenith)**: en un stack de ramas separado del de Flowt, desde `main`. 8.1 verificada (issue #33, PR #35); 8.2 entrenamientos, marcas y estadísticas verificada (issue #34), apilada sobre la 8.1; 8.3 plan semanal, racha y logros verificada (issue #38, PR #40); 8.4 importador verificada con datos sintéticos (issue #41), apilada sobre la 8.3. Con ella queda completa la fase 8; la importación de los datos reales la decide el propietario.
- **Fase 9**: Ecosistema. 9.1 cumplimiento semanal de Zenith verificada (issue #48), apilada sobre la 8.4; plan y decisiones del propietario en [docs/ecosistema/plan-fase-9.md](docs/ecosistema/plan-fase-9.md). Las multas en Flowt (9.2 y 9.3) necesitan la fusión de los dos stacks.
- El middleware `app.access` todavía no protege rutas reales (llegará con la 7.1).

## Diferencias y riesgos vigentes

1. **Swagger UI público en producción**: `/api/documentation` queda accesible sin sesión. Describe solo el contrato; decidir si se oculta antes del despliegue real.
2. **Puertos publicados en desarrollo**: Docker Compose publica puertos de los servicios de datos al host (PostgreSQL 5432, Redis 6379, RabbitMQ 5672/15672). Configuración local para depuración, no apta para despliegue público. En producción (`compose.prod.yml`) solo Caddy publica puertos.
5. **Copias dentro del servidor**: las copias cifradas quedan en un volumen del propio servidor; falta enviarlas a un destino externo y confirmar los objetivos de recuperación.
3. **Colas y broker**: Los eventos de integración usan RabbitMQ con `php-amqplib` directo (ADR-0005); las colas técnicas de Laravel siguen en Redis. Límites aceptados del diseño de eventos en `docs/SECURITY.md`. Los procesos `outbox` y `consumers` no escriben logs por mensaje; su estado se consulta en "Admin · Eventos".
4. **Trampa de `REDIS_HOST` en entorno local**: Si `.env` define `REDIS_HOST` dos veces (por ejemplo, manteniendo el bloque por defecto de Laravel con `127.0.0.1` al final), el health devuelve 503 y las sesiones fallan en el contenedor. Debe mantenerse un único `REDIS_HOST=redis`.

## Verificaciones

### Entrega 9.1 de cumplimiento semanal (verificación local 2026-10-14)

Verificación en Docker desde la rama `feat/48/fase-9-1-cumplimiento-semanal` (issue #48), apilada sobre la 8.4 de Zenith:
- **Pest**: 1481 pruebas y 8557 aserciones, todas pasan. **Larastan nivel 5**: sin errores. **Pint**: correcto.
- **Reglas del propietario cubiertas por pruebas**: objetivo = días del plan activo de esa semana (sin plan, 0) y solo cuentan los entrenamientos de fuerza, también en la racha; el ajuste `weekly_workout_goal` se elimina por duplicado; objetivo fijado el lunes y cambios desde la semana siguiente; justificantes; déficit por imposibilidad y al vencer (lunes siguiente, 23:59:59); resolución retroactiva sin límite; idempotencia de los eventos; aislamiento entre cuentas; zona horaria y cambio de hora.
- **Corregido al integrar**: una prueba comparaba el modelo en memoria con el releído de la base.
- **No verificado**: en el navegador (la base de desarrollo está en el stack de Flowt).
- **Estado de entrega**: verificada localmente; rama apilada pendiente de revisión.

### Entrega 8.4 de Zenith (verificación local 2026-10-14)

Verificación en Docker desde la rama `feat/41/fase-8-4-zenith-importador` (issue #41), apilada sobre la 8.3:
- **Pest**: 560 pruebas de Zenith y la suite completa de la rama, todas pasan. **Larastan nivel 5**: sin errores. **Pint**: correcto.
- **Ejecutando el comando con una exportación sintética** (ajustes, ejercicio propio, rutina con alternativa y serie descendente, plan, plantilla, una sesión de fuerza con una serie incompleta, una de cardio, peso y justificante) contra una cuenta de pruebas nueva: simulación sin cambios; importación real; repetición con todo "sin cambios"; marcas reconstruidas; salida 2 porque se omitió la serie incompleta, como debe.
- **Claves de cardio** contrastadas con la aplicación original (`type`, `duration`, `distance`, `calories`, `heartRate`, `steps`).
- **Revisión independiente de seguridad**: no consiguió romper el aislamiento, la reversión, la simulación ni el cierre de los caminos de importación frente a HTTP. Dos hallazgos de gravedad alta corregidos con prueba (la poda podía borrar pesajes, justificantes o ejercicios creados desde la aplicación que el importador solo había reutilizado; dos ejercicios de origen que compartían destino se pisaban al cambiar uno), uno bajo corregido (identificadores manipulados llegaban literales al informe) y uno medio aceptado y documentado, igual que en Flowt (claves JSON duplicadas).
- **Tablas comunes con Flowt**: `migration_runs` y `migration_id_mappings` se crean en las dos ramas solo si no existen; ensayada la fusión de los dos stacks (ver más abajo).
- **No verificado**: el script de exportación no se ha ejecutado contra Firebase; ninguna prueba con datos reales; la unidad de peso real de la aplicación actual (por eso existe `--weight-unit`).
- **Estado de entrega**: verificada localmente; rama apilada pendiente de revisión.

### Entrega 8.3 de Zenith (verificación local 2026-10-14)

Verificación en Docker desde la rama `feat/38/fase-8-3-zenith-plan-racha-y-logros` (issue #38), apilada sobre la 8.2:
- **Pest**: 1353 pruebas y 7523 aserciones, todas pasan (509 de Zenith). **Larastan nivel 5**: sin errores. **Pint**: correcto.
- **Accionando la consola contra el backend**: plan de una semana con lunes y jueves; "Hoy" muestra el día local y si ya está hecho; guardar el plan como plantilla, vaciarlo y aplicar la plantilla lo devuelve igual; la racha cuenta 1 día entrenado de un objetivo de 5 (faltan 4, quedan 5 días); un justificante de hoy baja el objetivo a 4 y los días restantes a 4, y al borrarlo vuelve a 5; "Comprobar logros" concede los niveles alcanzados (2 sesiones, 1 récord, peso máximo de 82,5 kg en nivel 2).
- **Revisión independiente de seguridad**: no consiguió romper el aislamiento, la concurrencia de los tres escritores, el cálculo de la racha ni la semana activa. Un hallazgo de gravedad baja corregido con prueba (una fecha del año 0000 llegaba a la base y daba error 500; ahora se rechazan las anteriores a 1900).
- **Diferencia deliberada con la aplicación actual**: la fecha de cada entrenamiento para la racha es su día local de inicio, no la fecha de creación del registro.
- **Logros provisionales**: el propietario quiere rediseñarlos; se dejan como los de la aplicación actual, sin más ajuste.
- **No verificado**: concurrencia con conexiones simultáneas reales; ciclos de varias semanas accionados a mano (cubiertos por pruebas automáticas).
- **Estado de entrega**: verificada localmente; rama apilada pendiente de revisión.

### Entrega 8.2 de Zenith (verificación local 2026-10-13)

Verificación en Docker desde la rama `feat/34/fase-8-2-zenith-entrenamientos-y-marcas` (issue #34), apilada sobre la 8.1:
- **Pest**: 1205 pruebas y 6689 aserciones, todas pasan (361 de Zenith). **Larastan nivel 5**: sin errores. **Pint**: correcto en 418 archivos.
- **Accionando la consola contra el backend**: sesión empezada desde una rutina con sus ejercicios y series precargados; cinco series anotadas (una de calentamiento y una descendente de 82,5 kg × 6 con un descenso de 60 kg × 5), guardado (versión 2) y terminado; volumen 2.035 kg, comprobado a mano; marcas batidas mostradas al terminar (peso máximo 82,5 kg y 1RM estimada 99,31 kg, que sale de la serie de 80 kg × 8); las dominadas sin peso no generan marca; la sesión aparece en el historial con su detalle; cardio de 32 minutos y 5,2 km registrado; el resumen cuenta 2 sesiones, 1 día entrenado, 4 series efectivas y el desglose por músculo y semana.
- **Corregido al integrar**: una prueba esperaba microsegundos que la base no guarda; dos avisos de análisis estático.
- **Revisión independiente de seguridad** (acotada a unos 15 minutos): no consiguió romper el aislamiento, la sesión única en curso, el control de versión, la exclusión de calentamientos y descensos de las marcas ni las instantáneas del catálogo. Tres hallazgos: dos de gravedad media corregidos (una sesión terminada podía quedarse sin series al editarla; el documento podía leerse a medias durante un guardado simultáneo) y uno de gravedad baja aceptado (la hora de una serie no se valida contra el intervalo de la sesión, y al registrar una sesión pasada sin horas de serie se les pone la hora actual).
- **No verificado**: concurrencia con conexiones simultáneas reales; edición de una sesión ya terminada, registro de una sesión pasada completa y "Reconstruir marcas" desde la consola (cubiertos por pruebas automáticas, no accionados a mano); la consola no tiene pantalla para editar una sesión terminada.
- **Estado de entrega**: verificada localmente; rama apilada pendiente de revisión.

### Entrega 8.1 de Zenith (verificación local 2026-10-13)

Verificación en Docker desde la rama `feat/33/fase-8-1-zenith-catalogo-rutinas-y-peso` (issue #33), que parte de `main` y no contiene Flowt (stack separado):
- **Pest**: 1054 pruebas y 5845 aserciones, todas pasan (210 de Zenith). **Larastan nivel 5**: sin errores. **Pint**: correcto.
- **Accionando la consola contra el backend**: catálogo del sistema con 35 ejercicios; alta de un ejercicio propio y rechazo de su duplicado aunque cambien mayúsculas y espacios; rutina con dos huecos, una alternativa y una serie descendente de dos descensos, guardada y releída igual; mover un hueco conserva los identificadores y sube la versión; un guardado con versión antigua responde 409 y la consola no pierde lo escrito; duplicar; tres pesos (80,40, 79,90 y 79,55 kg) con resumen correcto (diferencia −0,35, media de 7 días 79,95, diferencia del mes −0,85); una fecha futura se rechaza en el campo; ajustes guardados; eliminar un ejercicio en uso lo archiva.
- **Corregido al integrar**: una serie enviada como objeto vacío provocaba un error 500; un argumento de OpenAPI inexistente; el editor de rutinas de la consola usaba como catálogo la lista filtrada de otra vista; el tope de descensos de la consola era 10 en lugar de 14.
- **Revisión independiente de seguridad**: no consiguió romper el aislamiento, la protección del catálogo del sistema, la atomicidad ni el control de versión. Tres hallazgos: uno de gravedad media corregido (el detalle de una rutina podía leerse a medias durante un guardado simultáneo; ahora se lee bajo bloqueo compartido) y dos de gravedad baja aceptados: un número en notación científica (`7e1`) se acepta como su valor exacto, y duplicar una rutina no vuelve a comprobar los límites de tamaño si la configuración se redujo después de crearla.
- **No verificado**: concurrencia con conexiones simultáneas reales; el campo de altura de la consola es numérico del navegador y no acepta coma decimal.
- **Datos de prueba**: en la base de desarrollo se creó la aplicación `zenith` en el catálogo y se concedió a la cuenta de pruebas y a la del propietario.
- **Estado de entrega**: verificada localmente; rama pendiente de revisión.

### Entrega 7.0 (verificación local 2026-10-12)

Verificación en Docker desde la rama `feat/24/fase-7-0-preferencias-e-inventario` (issue #24):
- **Pest**: 844 pruebas y 4455 aserciones, todas pasan. **Larastan nivel 5**: sin errores. **Pint `--test`**: correcto en 281 archivos.
- **Accionando la consola** (vista "Mi cuenta"): el nombre se guarda recortado y se refleja en la cabecera; idioma, zona horaria y tema se guardan y aparecen en `/api/v1/auth/me`; la hora mostrada cambia con la zona elegida; una zona horaria inexistente recibe 422 en su campo; el tema preferido no altera el tema de la consola.
- **Inventario del Flowt actual**: hecho leyendo solo tipos, reglas de Firestore y listados del repositorio vecino. **No se han leído datos reales ni la lógica de cálculo**; volumen, calidad de datos y reglas de cálculo siguen sin verificar.
- **Estado de entrega**: verificada localmente; pendiente de integración en `main` mediante Pull Request.

### Fase 6 (ensayo local 2026-10-12; integrada en `main` mediante el PR #23)

Ensayo en Docker Desktop sobre este equipo, proyecto Compose `aether-ensayo`, dominio `localhost`, puertos 8080 y 8443, desde la rama `feat/22/fase-6-despliegue-en-casa` (issue #22):
- **Pest**: 826 pruebas y 4381 aserciones, todas pasan. **Larastan nivel 5**: sin errores. **Pint `--test`**: correcto en 270 archivos. **CI en GitHub Actions**: el trabajo de calidad y pruebas pasa con los mismos resultados; el de imágenes construye las tres imágenes y valida el Compose.
- **Imágenes**: la de la aplicación (unos 340 MB) corre como usuario sin privilegios y no contiene pruebas, documentación, `.env` ni la consola. Solo Caddy publica puertos.
- **HTTPS y cabeceras**: HTTP redirige a HTTPS; HSTS, `nosniff`, `X-Frame-Options` y `Referrer-Policy` presentes; `/.env`, `/.git/config`, `/console` y cualquier `*.php` distinto de `index.php` responden 404. El log de acceso no contiene cookies ni cadenas de consulta.
- **Recorrido sobre HTTPS**: registro con invitación, inicio de sesión con cookies `Secure`, evento de prueba publicado y notificado por los procesos `outbox` y `consumers`, salud con la versión desplegada y `X-Correlation-Id`.
- **Copias**: copia cifrada automática al arrancar; se niega a escribir sin clave pública. Restauración en base separada con recuentos idénticos al origen; rechazo de una copia con suma incorrecta y de pisar producción sin el argumento explícito. **El ensayo de restaurar sobre la base en uso falló la primera vez** (las tablas ya existían) y se corrigió: ahora la restauración es una sola transacción que sustituye el contenido; repetida con éxito, recuperando filas borradas a propósito.
- **Publicación y vuelta atrás**: versión nueva desplegada en unos 20 segundos y vuelta a la anterior cambiando la etiqueta. `outbox` y `consumers` paran en 1 segundo con código 0 al recibir SIGTERM.
- **Revisión de seguridad independiente**: tres hallazgos, corregidos y comprobados en el ensayo: la contraseña de Redis se interpolaba en un comando de shell, el nombre de la base de destino de la restauración no se validaba, y las copias no fijaban permisos restrictivos.
- **No verificado**: certificado público real con un dominio propio, exposición a Internet desde una red doméstica, envío real a Sentry, copia a un destino externo, y el comportamiento en el servidor definitivo (Linux), que no es este equipo.
- **Estado de entrega**: preparada y ensayada en local; pendiente de integración en `main` y del despliegue real.

### Fase 5 (verificación local 2026-10-12; integrada en `main` mediante el PR #21)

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

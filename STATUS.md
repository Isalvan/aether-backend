# Estado del proyecto

Revisión: 2026-11-28. Alcance: estado de `main` y del repositorio en GitHub; los resultados de verificación de cada entrega son los de su fecha.

## Resumen

En `main` están integradas las fases 0 a 8 (Platform, Flowt y Zenith), la 7.5 de correos bancarios (PR #54), las entregas 9.1 a 9.3 del ecosistema (cumplimiento semanal y multas) y la actualización a PHP 8.5.12 (PR #56). No hay PR abiertos. Lo que queda está en "Pendiente". No hay datos reales: las aplicaciones Flowt y ZenithFit sobre Firebase siguen siendo las que usa el propietario, y el backend se ejecuta de momento en su equipo.

## Inventario

| Área | Evidencia | Estado |
| --- | --- | --- |
| Stack | PHP 8.5 (`php:8.5-fpm-alpine`) y Laravel 13 en contenedor `app` | Verificado en Docker |
| Infraestructura | Compose: app, Nginx 1.26, PostgreSQL 15.10, Redis 7.4, RabbitMQ 3.13 | Verificado en Docker |
| Modularidad | Autoload Platform/Flowt/Zenith y PlatformServiceProvider | Estructura inicial |
| Salud | HealthCheckController (`/api/v1/health`), `/up` y Swagger UI (`/api/documentation`) | Responden 200; PostgreSQL, Redis y RabbitMQ en ok |
| Usuarios | User y migración users | UUIDv7, correo normalizado, rol, estados, soft delete, índice único parcial para cuentas no eliminadas; restauración en disabled e invalidación por session_version |
| Invitaciones | 5 acciones, modelo, migración, comando `aether:invite` (`--app`) y API admin; desde 2026-12-22 una invitación pendiente basta para entrar con Google (sin token) y concede sus aplicaciones; `POST /admin/users` crea cuentas con contraseña | Integrado con registro HTTP y administración; `tests/Feature/Admin/DirectAccessTest.php` |
| Administración | Endpoints `/api/v1/admin/*`, gate `platform.admin`, protección del último admin y comandos Artisan | Verificado en Docker y descrito en OpenAPI |
| Auditoría | Tabla `audit_entries` y acciones de auditoría en `Platform\Audit` | Inmutable, transaccional, metadatos sanitizados, actor nulo para consola |
| Aplicaciones | Módulo `Platform/Applications`, 11 endpoints, regla de acceso única (`ApplicationAccess`) y middleware `app.access` | Verificado en pruebas y en navegador |
| Consola de pruebas | `/console` (`resources/console/`), solo con `AETHER_DEV_CONSOLE=true` y entorno local | Verificada en navegador; no es el CRM definitivo |
| Google e identidades | Socialite, `user_identities`, redirect y callback, vincular y desvincular, reautenticación (`intent=reauth`, restablecer el PIN de Flowt), retorno por frontend (`AETHER_GOOGLE_RETURN_URLS`) y acceso nativo con ID token (`/auth/google/id-token`) | Verificado en pruebas con proveedor simulado y contra Google real (registro con invitación, vinculación e inicio de sesión) |
| Credenciales | Cambio de contraseña, cierre de otras sesiones, restablecimiento por administrador | Verificado en pruebas y en navegador |
| Eventos | `Platform\Events`: sobre, bandeja de salida, publicador, consumo con reintentos y cola de fallos, 6 endpoints de administración, 4 comandos | Verificado en pruebas contra RabbitMQ real y accionando la consola, incluida la caída del broker |
| Notificaciones | `Platform\Notifications`: contrato `SendNotification`, 5 endpoints, consumidor de eventos y limpieza; avisos push por FCM (`push-devices`, `SendPush`) | Verificado en pruebas y en navegador |
| Producción | `compose.prod.yml`, `docker/prod/` (aplicación, Caddy, copias), `.env.production.example` | Ensayado en local con HTTPS de la autoridad interna de Caddy; sin desplegar |
| Copias | `pg_dump` cifrado con `age`, retención, `restore.sh` | Copia y restauración ensayadas, también sobre la base del entorno de ensayo |
| Observabilidad | `SentryScrubber`, `X-Correlation-Id`, salud con versión | Verificado en pruebas; sin envío real a Sentry (no hay DSN) |
| Cuenta | `Platform\Accounts`: perfil y preferencias (4 endpoints), `UserPreference::forUser()` | Verificado en pruebas y en navegador |
| Flowt | `src/Flowt`: carteras (6 endpoints), categorías (4), movimientos (5), `WalletBalances`, `PostTransaction` | Verificado en pruebas y accionando la consola contra el backend |
| Calidad | Pest, Larastan nivel 5 y Pint; CI en GitHub Actions | 1288 pruebas y 7094 aserciones pasan en local; Larastan sin errores; Pint correcto en 379 archivos |
| Datos | 21 migraciones aplicadas en la base de desarrollo | Añade columnas de subsanar y extra en `flowt_wallets`, `flowt_wallet_debt_entries`, `flowt_wallet_extra_applications` y `flowt_transaction_compensations` |
| Pruebas | Pruebas en `tests/` contra base aislada `aether_backend_testing` | 263 pruebas, 1393 aserciones; aislamiento verificado por guardia |
| Sanctum | Sanctum v4, grupo `web` en las rutas con sesión (sin `statefulApi` desde 2026-12-19), cookies de sesión y CSRF, CORS restrictivo | Verificado en pruebas y configuración |
| API | Health, /up, Swagger UI, acceso (`/register`, `/login`, `/me`, `/logout`) y administración (`/api/v1/admin/*`) | Implementados y descritos en OpenAPI desde atributos PHP |
| Sesiones | `session_version`, middleware `account.session`, acciones y comandos `aether:user:disable` / `aether:user:enable` / `aether:admin:grant` / `aether:admin:revoke` | Verificado en pruebas y en navegador |

2026-12-23: [cuadro del Hub](docs/ecosistema/cuadro-del-hub.md) implementado para Flowt y Zenith (`hub_card_url` en `GET /api/v1/applications` y `GET /api/v1/{flowt,zenith}/hub-card`, con el dibujo en `public/hub/`). Verificado con Pest en local (`HubCard*Test.php`); sin desplegar ni probar contra el Hub.

2026-12-24: los movimientos leídos de un aviso se apuntan en su banco y la retirada en cajero resta del saldo estimado (FLOWT-BANCOS-1 a 3; `MailBankTest`, `BankCashWithdrawalTest`). Verificado en pruebas, sin desplegar.

2026-12-24: los ingresos que llegan por correo se reparten entre las carteras, como en la app antigua; antes entraban enteros en la principal (FLOWT-REPARTO-1; `MailIncomeSplitTest`). Verificado en pruebas, sin desplegar.

## Pendiente

- **Integración (2026-10-15)**: los stacks de Flowt (7.1 a 7.4, 7.2, API del frontend y tiempo real), Zenith (8.1 a 8.4) y la 9.1, y las pruebas en paralelo, están fusionados en `main`. Las entregas de abajo marcadas como "pendiente de revisión" quedan integradas.
- **Fase 6**: integrada; el backend se ejecuta de momento en el equipo del propietario y el despliegue público queda para cuando todo funcione en local. `reverb` (detrás de Caddy en `/app/*`) y `mail-listener` ya están en `compose.prod.yml`; sin desplegar.
- **Fase 7 (Flowt)**: 7.5 correos bancarios integrada (PR #54): Gmail de solo lectura, IA con la clave de cada usuario, aviso instantáneo por Pub/Sub y sondeo de respaldo. Para usarla con un Gmail real faltan los pasos del propietario en Google Cloud (guía en [docs/flowt/correos-bancarios.md](docs/flowt/correos-bancarios.md)). La importación de los datos reales se hace completa y al final, cuando todo esté preparado.
- **Tickets y reparto (2026-11-28)**: paridad con la app Flowt en `src/Flowt/Receipts` (PRs #65, #66 y la de pagos): ticket por gasto, reparto exacto, escaneo con Gemini con la clave de la cuenta, gasto ya registrado y Bizum de vuelta. Verificado por la CI; sin probar con una foto real. Guía en [docs/flowt/tickets.md](docs/flowt/tickets.md).
- **Carpeta de la Renta (2026-11-29)**: paridad con la casilla «Renta» de la app Flowt. Cada ingreso o gasto tiene una marca de Renta: la IA la propone al leer el correo y `flowt:tax:review` (cada hora) revisa el histórico de este año y el anterior con la clave Gemini de la cuenta; el usuario la marca, cambia o descarta con `PATCH /transactions/{id}` (`tax_kind`) y su marca siempre manda. `GET /api/v1/flowt/tax-report?year=` junta el año por apartado de la declaración. Verificado por la CI; sin probar con Gemini real.
- **Revisión asistida de Flowt**: integrada (PR #80). Los movimientos que procesa el lector de correo abren una revisión; la API y el MCP permiten revisarlos como el `ReviewService` del Worker. El cambio de cartera de un gasto se anota con asientos compensatorios y `entries` del recurso es el neto por cartera.
- **Servidores MCP de Flowt y Zenith**: integrados (PR #59): `/mcp/flowt` y `/mcp/zenith` con tokens personales por aplicación; [docs/mcp.md](docs/mcp.md), ADR-0016. OAuth para conectores remotos queda para cuando haya VPS. El 2026-11-29 se añaden herramientas sobre endpoints que ya existían: bancos, tickets, traspasos y préstamos entre carteras, ajustes y renombrar categorías en Flowt; plan semanal y plantillas, rutinas, ejercicios propios y edición de entrenamientos en Zenith. El mismo día el MCP de Flowt alcanza al Worker (PR #79-#81): revisión asistida completa (cola, contexto con versión, propuestas, historial y reversión, preguntas, reglas categoría → cartera, edición manual protegida), cierre y recuperación de carteras, retirada de efectivo, bajas programadas de suscripciones, avisos descartados y resumen histórico.
- **API para el frontend de Zenith (2026-11-29)**: huecos que encontró la migración del frontend (rama de zenith-fit, `docs/MIGRACION_API.md`). Entrenos: `GET /workouts?include=exercises` y `updated_since`, `version`/`updated_at`/`routine_name`/`client_id` en el resumen, `client_id` idempotente en `/workouts/log` y `/workouts/cardio` (la importación usa el id de Firestore), `completed_at` y `routine_name` en `PUT /workouts/{id}`. Justificantes con motivo `injury` y `zone`. Plan: semanas de descarga (`deload_weeks`, también en plantillas), cambio diferido a un lunes futuro (`effective_from`, `pending`, `DELETE /plan/pending`), historial `GET /plan/versions` y plantillas completas con `?include=weeks`; la exportación y la importación traen `pendingPlan`, las descargas y `weekly_plans/{uid}/versions`. Rutinas: `rest` por tipo de serie (también en ejercicios propios), `entry` con los valores tal como se escribieron, objetivos por descenso (`drops`) y hasta 10 alternativas por hueco.
- **Zenith: logros vistos, avisos y tiempo real (2026-11-30)**: `GET`/`PUT /zenith/achievements/seen` (nivel ya celebrado de cada logro, también importado de `users/{uid}/stats/achievements`), ajuste `rest_push_enabled`, rutinas completas en el listado con `?include=slots` y avisos `resource.changed` de Zenith tras cada escritura correcta y tras cada importación real.
- **Zenith: notificaciones push (2026-11-30)**: Web Push propio (RFC 8291 y VAPID, sin dependencias) con `/zenith/push/*`: alta y baja de dispositivos, notificación de prueba y aviso de fin de descanso (servicio `push-alarms`), más el recordatorio diario `zenith:push:reminders` cada 5 minutos con las reglas del Worker. La importación trae `push_subscriptions/{uid}/devices`. Hacen falta las mismas claves `ZENITH_VAPID_*` del Worker para que sigan valiendo las suscripciones.
- **Zenith: logros de la aplicación (2026-11-30)**: los 6 logros provisionales se sustituyen por el catálogo que la aplicación usa desde el 2026-10-21 (33 logros en 4 niveles, 6 familias y árbol de habilidades), copiado en `resources/zenith/achievements.json`, y por un port del motor de la app (`Zenith\Achievements\AchievementEngine`). `GET /zenith/achievements`, la sincronización, la consola y `get_achievements` del MCP dan ya lo mismo que la pantalla de logros. Una prueba pasa siete historiales sintéticos por los dos motores y exige el mismo resultado. Los niveles guardados de los logros antiguos se ignoran.
- **Zenith: recompensas del árbol (2026-12-02)**: ajustes `theme` (tema del árbol: `zenith`, `obsidiana`, `forja`, `monocromo`, `neon`, `void_gold`) y `title` (título elegido, hasta 60 caracteres), también importados de `user_settings`; el `theme: 'dark'` antiguo de Firestore se sigue ignorando. El catálogo incluye los temas y, en cada nodo, el `theme`/`perk` que activa en la app.
- **Zenith: nueva aplicación (2026-12-17)**: el backend se adapta a la nueva app de Zenith (React + TypeScript). Biblioteca ilustrada: 384 ejercicios del sistema más (`resources/zenith/exercise-library.json`, 419 en total). Ids generados en la app: `id` opcional (UUID) al crear entrenos, cardio, rutinas, ejercicios propios y plantillas; repetir el mismo id devuelve lo ya creado y un id ajeno, borrado o de otro tipo da 409 (`Zenith\Shared\Support\ClientKey`). Ajustes `favorite_exercises` e `report_configs`. Logros: el catálogo y el motor pasan a los de la app nueva (`stat-logic.ts`, misma prueba de paridad). La rama incluye además las de salud diaria, sincronización sin conexión, plan efectivo, logros y multas, y fusiones seguras.
- **Zenith: fusión atómica de entrenos (2026-11-30)**: `POST /zenith/workouts/log` acepta `replaces` (hasta 10 ids): la sesión fusionada en la aplicación se crea y los sustituidos se borran en la misma transacción; si alguno no existe o está en curso no se guarda nada.
- **Widget de escritorio de Flowt (2026-12-13)**: `GET /widget/flowt/summary` con un token MCP de Flowt de solo lectura y CORS abierto sin credenciales, para la barra de Seelen UI del propietario: carteras activas con saldo, totales por divisa y totales del mes. Verificado con pruebas de función; ver [docs/mcp.md](docs/mcp.md#widgets-de-escritorio).
- **MCP: herramientas propias del backend (2026-12-19)**: además de los contratos de los Workers, `/mcp/flowt` publica `list_upcoming_charges` (próximos cobros y si cada hucha llega), `list_banks` y `set_bank_balance` (saldo estimado de los bancos y su ancla), `get_receipt` (ticket con la parte exacta de cada persona), `lend_between_huchas` y `reconcile_hucha`; `/mcp/zenith` publica `get_today_plan`, `get_weekly_compliance`, `get_training_summary`, `get_exercise_progress` y `get_current_workout`. Recuperan capacidades de la API que se habían quedado fuera del MCP al pasar a los contratos de los Workers (PR #93). Verificado con pruebas de función (`tests/Feature/Mcp/*ExtraToolsTest.php`).
- **Fase 9**: 9.1 a 9.4 integradas en `main` (PR #52 y #58): multas de Zenith en Flowt, aviso previo semanal, recordatorios de entrenamiento e importación del historial de multas del worker. Queda la puesta en marcha: importar el historial y retirar el worker antiguo cuando el propietario lo decida. Plan en [docs/ecosistema/plan-fase-9.md](docs/ecosistema/plan-fase-9.md).

## Diferencias y riesgos vigentes

1. **Swagger UI**: desde la auditoría de seguridad del 2026-12-19, `/api/documentation` y `/docs` responden 404 en producción salvo con `AETHER_API_DOCS=true`.
2. **Puertos publicados en desarrollo**: Docker Compose publica puertos de los servicios de datos al host (PostgreSQL 5432, Redis 6379, RabbitMQ 5672/15672). Configuración local para depuración, no apta para despliegue público. En producción (`compose.prod.yml`) solo Caddy publica puertos.
5. **Copias dentro del servidor**: las copias cifradas quedan en un volumen del propio servidor; falta enviarlas a un destino externo y confirmar los objetivos de recuperación.
3. **Colas y broker**: Los eventos de integración usan RabbitMQ con `php-amqplib` directo (ADR-0005); las colas técnicas de Laravel siguen en Redis. Límites aceptados del diseño de eventos en `docs/SECURITY.md`. Los procesos `outbox` y `consumers` no escriben logs por mensaje; su estado se consulta en "Admin · Eventos".
4. **Trampa de `REDIS_HOST` en entorno local**: Si `.env` define `REDIS_HOST` dos veces (por ejemplo, manteniendo el bloque por defecto de Laravel con `127.0.0.1` al final), el health devuelve 503 y las sesiones fallan en el contenedor. Debe mantenerse un único `REDIS_HOST=redis`.

## Verificaciones

### Una cuenta entra en todas las apps salvo en las que se le quiten (2026-12-23)

Quitar el acceso a una persona no hacía nada si la aplicación estaba abierta a todas. Ahora `DELETE /admin/applications/{app}/users/{user}` la bloquea (`user_applications.blocked_at`) y `PUT` la devuelve; las abiertas no necesitan activarse y las nuevas nacen abiertas. El bloqueo se comprueba en cada petición (sesión, MCP y widget), avisa por WebSocket (`access`) y para correos, suscripciones, cumplimiento, recordatorios y multas nuevas sin borrar nada. Los reembolsos de multas ya cobradas sí se procesan. Pruebas: `tests/Feature/Applications/AccountAccessTest.php` (reglas AETHER-ACCESO-1 a 5).

### Frontends del catálogo en Google y CORS (2026-12-22)

Al publicar Percha, el login con Google volvía a Flowt porque su URL no estaba en `AETHER_GOOGLE_RETURN_URLS`. Ahora la `frontend_url` de cada aplicación del catálogo no desactivada vale como URL de vuelta (salvo la barra final) y su origen entra en CORS (`Platform\Applications\CatalogFrontends`, middleware `AllowCatalogFrontendsCors`). Las listas del `.env` siguen funcionando. Pruebas: `tests/Feature/Auth/GoogleAuthTest.php` y `tests/Feature/Applications/CatalogFrontendsCorsTest.php`, pasadas en CI.

### Auditoría de seguridad tras hacer público el repositorio (2026-12-19)

- Revisado: aislamiento entre cuentas (rutas con `whereUuid`, consultas por `user_id`, ids del cuerpo validados contra la cuenta), OAuth de los MCP (PKCE S256, rotación y reutilización de códigos y tokens de renovación, retorno validado), `EnsureMcpAccess` y permisos de escritura de las herramientas, CORS, CSRF de Sanctum, PIN de Flowt con bloqueo, conexión de Gmail con `state` ligado a la sesión, ID token de Google con audiencia, SQL sin interpolar, sin asignación masiva abierta.
- Corregido: SSRF por el `endpoint` de las suscripciones Web Push (solo servicios push admitidos), límite de contraseñas fallidas por cuenta además de por IP, Swagger oculto en producción y Reverb 1.15 (avisos de `composer audit`, uno alto).
- 2026-12-26: registro de creatina de Zenith (`/api/v1/zenith/creatine` y cuatro ajustes `creatine_*`, reglas ZENITH-CREATINA-1 a 5 del vault). `tests/Feature/Zenith/CreatineTest.php`.
- 2026-12-24: la app ve la IP real del cliente (PR #104): solo se confía en `X-Forwarded-For` de las redes privadas, donde está Caddy; el límite de login por IP deja de compartirse entre todos. `tests/Feature/TrustedProxyTest.php`.
- Sin verificar contra producción: la nube de trabajo no llega a `aetherhub.es`.

### Lector de correos: puntos débiles heredados de Flowt (verificación local 2026-12-19)

- **Importe**: se exige el valor exacto en céntimos escrito como número en el aviso (`ValidateMailMovements::bodyAmounts`), no la subcadena de dígitos de Flowt; un saldo, otra cifra con los mismos dígitos o una fecha con puntos ya no validan un importe inventado.
- **Trade Republic**: sigue forzado a gasto salvo un ingreso claro (Renta de intereses, dividendos o venta, o concepto de intereses, devolución, abono...).
- **Duplicados entre correos**: un movimiento del mismo tipo e importe que otro correo recibido a 30 minutos o menos ya apuntó va a revisión («Posible duplicado»), comprobado con la conexión bloqueada.
- **Fechas**: la hora sin desfase es la del usuario (antes UTC) y los 7 días se cuentan por días naturales locales.
- **Avisos reales de Unicaja** (revisados en el Gmail del propietario): el prompt extrae la anulación de una autorización como ingreso y el «traspaso de dinero» como gasto a confirmar, y `UnicajaNoticeParser` lee sin IA sus 8 plantillas cuando Gemini falla.
- Pruebas: `tests/Feature/Flowt/Mail` 241 aprobadas tras añadir las plantillas; antes, 225 (15 de ellas fallan con el código anterior); suite completa en el contenedor de Claude con PostgreSQL y sin RabbitMQ, Redis ni GD: 2.792 aprobadas, 70 fallos todos de Events, salud, observabilidad y recibos por esos servicios ausentes. Larastan sin errores en `src/Flowt/Mail`; Pint correcto.

### Entrega 9.4: avisos, recordatorios e historial de multas (verificación local 2026-11-28)

- Entorno: PHP 8.5.13 en el equipo de trabajo con PostgreSQL 15.10, Redis 7.4 y RabbitMQ 3.13 en Docker (la imagen `app` no se pudo construir sin acceso a los paquetes de Alpine).
- Pruebas nuevas: `tests/Feature/Zenith/RemindersTest.php` (aviso previo y recordatorios) y `tests/Feature/Automation/PenaltyHistoryImportTest.php` (importación del historial y que no se vuelva a cobrar ni reembolsar).
- Suite completa en paralelo, Pint y Larastan: ver el PR de la entrega.
- Sin verificar: la lectura real de `penalty_status` desde Firebase.

### Entrega 7.5: correos bancarios (verificación local 2026-10-19)

- **Pest**: 2474 pruebas y 14235 aserciones, todas pasan (149 de correos); las descubiertas coinciden con las ejecutadas. **Larastan nivel 5**: sin errores. **Pint**: correcto.
- **Qué hace**: conectar Gmail con permiso de solo lectura (token cifrado; el buzón no se modifica), clave de Gemini por usuario cifrada, datos sensibles tapados antes de la IA, movimientos claros contabilizados solos y dudosos a revisión, retención del cuerpo configurable, aviso instantáneo de Gmail por Pub/Sub con un lector de larga duración (`mail-listener`) y sondeo cada 5 minutos de respaldo.
- **Revisión independiente de seguridad** (Codex): dos hallazgos altos y dos medios, corregidos con prueba (por Gemini 4 Argon): movimientos duplicados en una misma extracción; remitente ambiguo que pasaba la autenticación con un dominio y la lista permitida con otro; importe comprobado por subcadena; texto del correo que sobrevivía a la retención. No consiguió romper el aislamiento entre cuentas, la exposición de tokens o claves ni la idempotencia entre ejecuciones.
- **No verificado**: con un Gmail, un Gemini y un Pub/Sub reales (todo con dobles); los permisos de Google Cloud.

### Entregas 9.2 y 9.3: multas de Zenith en Flowt (verificación local 2026-10-15; integradas en `main` mediante el PR #52)

- **Pest**: 2325 pruebas y 13582 aserciones, todas pasan; las pruebas descubiertas coinciden con las ejecutadas. **Larastan nivel 5**: sin errores. **Pint**: correcto.
- **De punta a punta con RabbitMQ real en el entorno de desarrollo** (cuenta local de pruebas, regla activada con 10,00 EUR y objetivo de 7 entrenamientos fijado el lunes): Zenith declaró un déficit de 2; Automation pidió dos multas; Flowt hizo los dos traspasos y respondió; las dos multas quedaron cobradas con su notificación. Al justificar dos días el déficit bajó a 0, las dos multas se devolvieron y los dos traspasos quedaron anulados, con otras dos notificaciones. La regla de la cuenta de pruebas se dejó desactivada.
- **Revisión independiente de seguridad y corrección financiera**: un hallazgo alto (reembolso perdido con la cuenta eliminada lógicamente) y dos medios (devolución por un mensaje antiguo; corregir el movimiento de una multa rompía su reembolso), corregidos con 11 pruebas de regresión. No consiguió romper el aislamiento entre cuentas, el cuadre del libro ni la validación de carteras e importes.
- **Limitación aceptada**: una multa ya devuelta no se vuelve a cobrar si el déficit regresa.
- **Guarda nueva en las pruebas**: la carpeta compartida de Docker Desktop en Windows truncaba la lectura de directorios de PHP a partir de cierto tamaño y PHPUnit dejaba de descubrir pruebas en silencio (1525 de 2313). `tests/bootstrap.php` aborta ahora si alguna carpeta se lee incompleta.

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
- **Logros provisionales**: sustituidos el 2026-11-30 por los 33 logros de la aplicación (ver «Zenith: logros de la aplicación»).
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

### Tiempo real (verificación local 2026-10-14)

Verificación en Docker desde la rama `feat/46/tiempo-real` (issue #46), apilada sobre la API del frontend de Flowt:
- **Pest**: 1600 pruebas y 9073 aserciones, todas pasan (31 de tiempo real). **Larastan nivel 5**: sin errores. **Pint**: correcto.
- **En el navegador contra el backend con Reverb** (cuenta de pruebas local): una notificación creada desde el servidor, el alta de una cartera, un movimiento creado y anulado y un gasto llegan al instante por el canal privado, solo con identificadores; `GET /broadcasting/auth` responde 405.
- **Corregido al integrar y probar**: los comandos solo enviaban sus avisos con `CommandFinished`; los orígenes permitidos estaban en formato host:puerto (Reverb compara solo el host); el puerto 8080 estaba ocupado por el ensayo de producción (Reverb se publica en el 6001).
- **Revisión independiente de seguridad**: dos hallazgos medios y uno bajo. Corregidos con prueba: un Reverb lento retenía la respuesta (ahora se publica tras enviarla y con 2 s como máximo) y la autorización del canal admitía GET, sin CSRF y canales de presencia (ahora ruta propia, solo POST y prefijo privado exacto). Aceptado y documentado: un socket ya suscrito sigue recibiendo avisos tras revocar su sesión (solo identificadores; la API rechaza la sesión). No consiguió romper el aislamiento entre cuentas, la carga mínima ni la supresión tras rollback.
- **Dependencias**: Guzzle baja de la 8 a la 7 porque Reverb 1.12 exige `guzzlehttp/psr7` 2.x.
- **No verificado**: ningún frontend real conectado; `compose.prod.yml` sin el contenedor `reverb`.
- **Estado de entrega**: verificada localmente; rama apilada pendiente de revisión.

### API para migrar el frontend de Flowt (verificación local 2026-10-14)

Verificación en Docker desde la rama `feat/39/preparar-api-frontend-flowt` (issue #39), apilada sobre la 7.2:
- **Pest**: 1569 pruebas y 8864 aserciones, todas pasan. **Larastan nivel 5**: sin errores. **Pint**: correcto.
- **Origen del frontend** (`http://localhost:5173`) autorizado en CORS y en la sesión de Sanctum. Comprobado con peticiones desde ese origen: preflight, cookie CSRF, inicio de sesión, lectura, escritura, y 419 sin token.
- **Piezas nuevas que el frontend actual necesita**: bancos con saldo de referencia y saldo estimado, asignar un movimiento a un banco, corregir un movimiento (importe, tipo o cartera) en una sola operación, cuadrar el saldo de una cartera con un ajuste y listados de hasta 500 movimientos. Comprobado contra el backend: un banco anclado en 1.000,00 € con un gasto posterior de 25,50 € estima 974,50 €; corregir ese gasto a 30,00 € anula el original y deja 970,00 €; el ajuste de cuadre y su anulación devuelven el saldo exacto.
- **Revisión independiente de seguridad**: cuatro hallazgos de gravedad media. Tres corregidos con prueba (el estimado sumaba movimientos de otra divisa; una lectura simultánea podía mezclar dos anclas; el importador no reconocía un banco existente con distinto acento). Uno aceptado y documentado: corregir un movimiento mientras corre una importación puede abortar una de las dos por interbloqueo, sin dejar datos a medias.
- **Traspaso** para la sesión del frontend, contrastado contra el código por un subagente (cinco afirmaciones corregidas).
- **No verificado**: ningún frontend real contra la API todavía; concurrencia con conexiones simultáneas reales.

### Entrega 7.2 (verificación local 2026-10-13)

Verificación en Docker desde la rama `feat/31/fase-7-2-flowt-importador` (issue #31), apilada sobre la 7.4:
- **Pest**: 1471 pruebas y 8285 aserciones, todas pasan (69 del importador). **Larastan nivel 5**: sin errores. **Pint**: correcto.
- **Ejecutando el comando contra el backend local, con una exportación sintética** (3 huchas, 9 movimientos con reparto, transferencia, compensación, un movimiento de otro propietario y otro con hucha inexistente, una suscripción y ajustes): simulación sin cambios; importación real en una cuenta de pruebas nueva con saldos reconstruidos comprobados a mano (1.850,50, 250,00 y 50,00 €) y su diferencia con el saldo declarado; segunda ejecución del mismo fichero con todo "sin cambios".
- **Corregido al integrar**: una deuda ausente en origen se trataba como desconocida y hacía fallar la conciliación de todas las carteras (la aplicación actual la lee como cero); un color en mayúsculas se descartaba; el informe incluía notas internas.
- **Revisión independiente de seguridad y corrección financiera**: no consiguió romper el aislamiento entre cuentas, la activación por HTTP de los parámetros de importación histórica, la reversión completa ni la simulación. Cinco hallazgos: dos corregidos con prueba (un movimiento omitido podía quedar tapado por `--adjust` con salida correcta: ahora la salida es 2 y se avisa; depurar una compensación desaparecida necesitaba dos ejecuciones) y tres aceptados y documentados en la guía (transferencias incoherentes en origen importadas por separado, claves JSON duplicadas, redondeo en dos pasos de importes con muchos decimales).
- **No verificado**: el script de exportación (`tools/flowt-export/export.mjs`) no se ha ejecutado contra Firebase; ninguna prueba con datos reales; volumen real (miles de movimientos) y su tiempo de ejecución.
- **Datos de prueba**: queda en la base de desarrollo la cuenta `import.prueba@aether.local` con la importación sintética.
- **Estado de entrega**: verificada localmente; rama apilada pendiente de revisión.

### Entrega 7.4 (verificación local 2026-10-13)

Verificación en Docker desde la rama `feat/30/fase-7-4-flowt-suscripciones-y-ajustes` (issue #30), apilada sobre la 7.3:
- **Pest**: 1402 pruebas y 7678 aserciones, todas pasan. **Larastan nivel 5**: sin errores. **Pint**: correcto.
- **Accionando la consola contra el backend**: alta de una suscripción anual compartida de 100,00 € (parte propia 50,00 €) y otra mensual de 9,99 €; total mensual 14,16 € y anual 169,88 €; la cartera "Suscripciones" se crea sola con aportación fija y objetivo de 14,16 €; próximos cobros correctos; programar una baja la muestra en la fila y retira sus cobros de la lista, y quitarla los devuelve; guardar ajustes (inicio de periodo por nómina, 40 horas, umbral de 15,50 €); establecer el PIN, probarlo, bloquearlo con cinco fallos (el sexto intento ya responde bloqueado) y quitarlo. El PIN no aparece en ningún punto de la página.
- **Revisión independiente de seguridad y corrección**: seis hallazgos de gravedad media, ninguno alto. Cinco corregidos con prueba: los totales mezclaban divisas; solo se sincronizaba una cartera de suscripciones aunque hubiera varias divisas; el próximo cobro podía ser anterior a la fecha de inicio (igual que en la aplicación actual; aquí se corrige a propósito); la sincronización diaria en UTC dejaba la cartera desfasada hasta veinte horas en otros husos (ahora corre cada 15 minutos); una cuenta eliminada interrumpía la sincronización de las demás. Uno aceptado y documentado: un administrador ve en la auditoría que hubo actividad de suscripciones o de PIN (sin importes, nombres ni el PIN), igual que con carteras y movimientos.
- **Corregido al probar**: una suscripción con baja programada seguía anunciando un próximo cobro posterior a la baja.
- **No verificado**: concurrencia con conexiones simultáneas reales sobre el PIN y la cartera de suscripciones; el mensaje de límite de peticiones (429) sale en inglés, como en el resto de la plataforma.
- **Estado de entrega**: verificada localmente; rama apilada pendiente de revisión.

### Entrega 7.3 (verificación local 2026-10-13)

Verificación en Docker desde la rama `feat/28/fase-7-3-flowt-deudas-y-compensaciones` (issue #28), apilada sobre la 7.1:
- **Pest**: 1288 pruebas y 7094 aserciones, todas pasan (444 de Flowt). **Larastan nivel 5**: sin errores. **Pint `--test`**: correcto en 379 archivos.
- **Accionando la consola contra el backend**: cartera con mínimo de 300,00 € y extra de 50,00 € en el mes actual; subsanar traspasa 300,00 € desde la principal y deja la deuda en 300,00 €; una nómina automática de 1.000,00 € aplica la extra, que va a la prestamista y baja la deuda a 250,00 €, llena la cartera con tope y manda el resto a la principal; una segunda nómina el mismo mes no repite la extra; anular la primera nómina restaura la deuda a 300,00 € sin tocar nada más; saldar la deuda la deja a cero; compensar un gasto de 10,50 € con un ingreso deja el gasto en neto 0 sin mover saldos. La suma de saldos se conserva en cada paso.
- **Revisión independiente de seguridad y corrección financiera**: tres hallazgos de gravedad media. Dos corregidos con prueba (reparto automático con más de veinte carteras; tope de compensaciones por movimiento). Uno aceptado por paridad con la aplicación actual (el resto no respeta el tope del objetivo).
- **No verificado**: concurrencia con conexiones simultáneas reales; comparación del reparto completo (con deudas y extras) contra el código original, más allá del redondeo de porcentajes ya comparado en la 7.1.
- **Estado de entrega**: verificada localmente; rama apilada pendiente de revisión.

### Entrega 7.1 (verificación local 2026-10-13)

Verificación en Docker desde la rama `feat/26/fase-7-1-flowt-carteras-y-movimientos` (issue #26):
- **Pest**: 1113 pruebas y 5798 aserciones, todas pasan (269 de ellas de Flowt). **Larastan nivel 5**: sin errores. **Pint `--test`**: correcto en 347 archivos.
- **Accionando la consola contra el backend**: dos carteras (una con aportación del 12,5 % y objetivo de 1.000,00 €), rechazo de una segunda principal, categoría propia, ingreso de 1.500,00 € repartido en dos carteras (la consola no deja enviar un reparto que no cuadra), gasto de 42,35 € y transferencia de 200,00 €; saldos resultantes 757,65 € y 700,00 € y total 1.457,65 €; al anular el gasto el saldo vuelve a 800,00 € y el movimiento sigue visible como anulado, con su entrada de auditoría sin importes; eliminar una cartera con movimientos responde 409 y archivarla la retira de los selectores conservando su saldo; reordenar carteras.
- **Asignación automática** (añadida el mismo día a petición del propietario): un ingreso sin cartera se reparte por las reglas de aportación y un gasto sin cartera va a la principal, igual que en la aplicación actual. Comprobado en la consola (1.500,00 € → 187,50 € a la cartera del 12,5 % y 1.312,50 € a la principal) y con el redondeo de porcentajes comparado contra el código original en 200.000 casos sin diferencias. No incluye todavía devolución de deudas ni aportaciones extra.
- **Consola por la red local**: se puede abrir desde otro dispositivo por la IP del equipo; requirió enviar el token CSRF. Probado desde el propio equipo por su IP local, no desde otro dispositivo.
- **Defecto encontrado al probar**: el campo de importe de la consola rechazaba el separador de miles (`1.000,00`); corregido y comprobado con una batería de formatos.
- **Revisión independiente de seguridad y corrección financiera**: no consiguió romper por la API el aislamiento, la exactitud del dinero, el invariante del libro ni la inmutabilidad. Tres hallazgos de defensa interna, corregidos y con prueba: el modelo permitía cambiar datos contables por código ajeno a las acciones (ahora lo impiden el modelo y un disparador de PostgreSQL); un saldo fuera de rango se habría truncado (ahora falla); crear una cartera tras archivar otra dejaba un hueco en el orden.
- **No verificado**: concurrencia con conexiones simultáneas reales (el orden de bloqueo se comprueba por el orden de las consultas); rendimiento con históricos grandes; el cálculo frente a los datos reales de la aplicación actual, que llegará con el importador.
- **Estado de entrega**: verificada localmente; pendiente de integración en `main` mediante Pull Request.

### Entrega 7.0 (verificación local 2026-10-12; integrada en `main` mediante el PR #25)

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

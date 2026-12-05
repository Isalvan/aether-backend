# Plan de desarrollo

Revisado: 2026-10-12. Define las fases 0 a 9 del proyecto, sustituyendo la numeración anterior. Cada fase termina en un resultado concreto que el propietario puede abrir y probar. El plan no autoriza ejecutar todas las fases en una sesión.

## Método de trabajo acordado (2026-10-12)

- Se avanza una fase cada vez; no se inicia la siguiente sin el visto bueno del propietario.
- Cada fase tiene su issue asociada, su rama `<tipo>/<issue>/<descripcion>` y termina en un Pull Request hacia `main`.
- El PR de una fase se fusiona al empezar la siguiente; la nueva rama de trabajo parte de `main` actualizado (`git pull`).
- Cada fase incorpora su pantalla a la consola de pruebas local (`http://localhost:8000/console`) y la entrega da esa URL como forma principal de probar.
- Cada entrega se comunica con un formato fijo:
  1. Qué se ha añadido.
  2. URL para probarlo.
  3. Pasos para probarlo.
  4. Qué queda fuera o sin verificar.

## Resumen de fases

| Fase | Resultado | Dónde se prueba | Equivale en el plan anterior |
| --- | --- | --- | --- |
| 0. Poner orden | Trabajo pendiente integrado en `main`, docs al día, Docker y calidad verificados, stack alineado | `http://localhost:8000/api/documentation`, `/api/v1/health` | F0 completa + F1.I1–I3 ya implementados |
| 1. Entrar y salir | Invitado crea cuenta, entra, consulta identidad y sale; cuentas disabled/deleted pierden también sesiones previas; contrato OpenAPI y recorrido probable desde Swagger | Swagger UI | F1.I4, I6 y la parte OpenAPI de I1 |
| 2. Administración | Bootstrap del primer admin por comando; API admin de usuarios, invitaciones, estados y roles; último admin protegido; auditoría básica | Consola de pruebas (`/console`) y Swagger UI como admin | F1.I5 + F2.P4 |
| 3. Aplicaciones | Catálogo de aplicaciones y acceso por usuario | Consola de pruebas (`/console`) y Swagger UI | F2.P3 |
| 4. Google y contraseña | Login con Google vinculado a cuenta local; establecer/cambiar contraseña | Navegador (redirect de Google) y Swagger | F2.P1 + F2.P2 |
| 5. Eventos y notificaciones | Envelope, outbox, reintentos, idempotencia, fallos visibles, notificaciones internas | Swagger y `http://localhost:15672` | F3 |
| 6. Despliegue en casa | Caddy + HTTPS, servicios privados, backups restaurados, Sentry filtrado, CI | Dominio real | Puerta de `docs/OPERATIONS.md` |
| 7. Flowt | Carteras, movimientos, suscripciones, importación desde Firebase | Swagger y frontend de Flowt | F4 |
| 8. Zenith | Ejercicios, rutinas, entrenamientos, importación | Swagger y frontend de Zenith | F5 |
| 9. Ecosistema | Automatizaciones por código entre Flowt y Zenith | Por definir | F6 |

---

## Fase 0 — Poner orden

- **Resultado**: Trabajo pendiente integrado en `main`, documentación al día, Docker y herramientas de calidad verificados, stack alineado (PHP 8.5 en `php:8.5-fpm-alpine`, Laravel 13, PostgreSQL 15.10, Redis 7.4, RabbitMQ 3.13, Nginx 1.26 en local).
- **Dónde se prueba**: `http://localhost:8000/api/documentation`, `http://localhost:8000/api/v1/health`, `http://localhost:8000/up`.
- **Estado**: Verificada localmente el 2026-10-12 e integrada en `main` (issue #10, PR #11).

### Criterios y alcance verificado

1. **Aislamiento de pruebas**: Base exclusiva `aether_backend_testing` y usuario `aether_testing_user`; guardia de `tests/bootstrap.php` valida conexión efectiva y rechaza conexiones que toquen desarrollo; `init-testing.sql` operativo.
2. **Fundamentos y calidad**: Docker inicia con los 5 servicios; 34 pruebas y 99 aserciones pasan en Pest; Larastan nivel 5 sin errores (con `--memory-limit=512M`); Pint `--test` correcto en 56 archivos.
3. **Decisiones de Identity**: D-01, D-02 y D-03 cerradas (ADR-0001): unicidad parcial de correo para cuentas no eliminadas, exigencia de cuenta activa y bloqueo `FOR UPDATE` en transacción para evitar doble consumo y condiciones de carrera.
4. **Sanctum y contrato de sesión**: Sanctum v4 instalado y configurado con `statefulApi`, cookies de sesión y CSRF, CORS restrictivo con credenciales.
5. **Flujo de acceso de primera parte**: Implementados `POST /api/v1/auth/register` (requiere invitación válida, atómico, sin enumeración), `POST /api/v1/auth/login` (rotación de sesión, rechaza cuentas inactivas o credenciales erróneas), `GET /api/v1/auth/me` (identidad mínima) y `POST /api/v1/auth/logout` (invalida sesión y CSRF), con rate limiting y rechazo de roles enviados por cliente.

---

## Fase 1 — Entrar y salir

- **Resultado**: Invitado crea cuenta, entra, consulta identidad y sale; cuentas disabled/deleted pierden también sesiones previas; contrato OpenAPI y recorrido probable desde Swagger.
- **Dónde se prueba**: Swagger UI (`http://localhost:8000/api/documentation`).
- **Depende de**: Fase 0 integrada en `main`.
- **Estado**: Verificada localmente el 2026-10-12 e integrada en `main` (issue #12, PR #13).

### Criterios de aceptación

1. **Contrato OpenAPI**: Especificación OpenAPI completa para `/register`, `/login`, `/me` y `/logout`; esquemas de solicitud, validación (422), autenticación (401), rate limiting (429) y respuestas de éxito; recorrido ejecutable y verificable desde Swagger UI.
2. **Estados y sesiones**: Cuentas en estado `disabled` o `deleted` bloquean e invalidan también sesiones previas ya abiertas; ciclo de vida de `pending` según D-01; restauración sin reactivar credenciales antiguas.
3. **Cierre de módulo**: Pruebas de API completas, negativas y de aislamiento; contrato y recorrido manual documentados; calidad verificada (Pest, Larastan, Pint).

---

## Fase 2 — Administración

- **Resultado**: Bootstrap del primer admin por comando; API admin de usuarios, invitaciones, estados y roles; último admin protegido; auditoría básica.
- **Dónde se prueba**: Consola de pruebas (`http://localhost:8000/console`) y Swagger UI como admin (`http://localhost:8000/api/documentation`).
- **Depende de**: Fase 1 integrada en `main`.
- **Estado**: Verificada localmente el 2026-10-12 e integrada en `main` (issue #14, PR #15).
- **Nota**: El CRM mínimo es un frontend separado fuera de este repositorio; aquí reside su API.

### Criterios de aceptación

1. **Bootstrap y protección**: Primer admin configurado mediante proceso explícito, seguro y repetible (comandos Artisan `aether:invite` y `aether:admin:grant`), sin identidades personales codificadas en el repositorio. Último administrador protegido frente a borrado, degradación de rol o deshabilitación accidental (HTTP 409).
2. **API administrativa**: Endpoints de gestión de usuarios (`/api/v1/admin/users`), invitaciones (`/api/v1/admin/invitations`), estados y roles autorizados bajo el permiso `platform.admin` y auditados. Restauración de cuentas en estado `disabled` sin activación automática.
3. **Auditoría básica**: Registro inmutable de acciones administrativas sensibles en `audit_entries` (escrito dentro de la misma transacción, sin secretos ni datos personales, actor de sistema para comandos de consola).
4. **Límites de acceso**: Ser administrador no concede acceso general ni implícito a finanzas, correos o datos privados de otros usuarios; el permiso `platform.admin` cubre exclusivamente `/api/v1/admin`.

---

## Fase 3 — Aplicaciones

- **Resultado**: Catálogo de aplicaciones y acceso por usuario.
- **Dónde se prueba**: Consola de pruebas (`http://localhost:8000/console`) y Swagger UI (`http://localhost:8000/api/documentation`).
- **Depende de**: Fase 2 integrada en `main`.
- **Estado**: Verificada localmente el 2026-10-12 e integrada en `main` (issue #16, PR #17).

### Criterios de aceptación

1. **Catálogo y estados**: Distinción entre disponibilidad global, asignación por usuario y activación personal.
2. **Control de acceso**: Deshabilitar una aplicación bloquea el acceso a sus endpoints de API; desinstalar una aplicación no elimina sus datos (la eliminación de datos es una acción separada y explícita).
3. **Aislamiento**: Pruebas de permisos y aislamiento entre usuarios.

---

## Fase 4 — Google y contraseña

- **Resultado**: Login con Google vinculado a cuenta local; establecer/cambiar contraseña.
- **Dónde se prueba**: Navegador (redirección y retorno de Google OAuth) y Swagger UI.
- **Depende de**: Fase 3.
- **Estado**: Verificada localmente el 2026-10-12, también contra Google real (registro con invitación, vinculación e inicio de sesión), e integrada en `main` (issue #18, PR #19).

### Criterios de aceptación

1. **Google OAuth**: Mapeo `provider`/`subject`, admisión cerrada (Google no elude la invitación ni la autorización administrativa), validación de `state`/`callback`, vinculación explícita con cuenta local existente y gestión de conflictos probada.
2. **Seguridad de cuenta**: Establecer y cambiar contraseña, recuperación y verificación de correo según D-03; caducidad, uso único de tokens y revocación probados.

**Correcciones de autenticación del 2026-12-05**. Implementadas en el worktree local, con verificación pendiente en el contenedor. Cubren la confirmación de Google ligada a la cuenta, el límite de antigüedad y uso único del ID token nativo al reautenticar, los conflictos de registro y el límite por correo. Véase [STATUS.md](STATUS.md).

---

## Fase 5 — Eventos y notificaciones

- **Resultado**: Envelope, outbox, reintentos, idempotencia, fallos visibles, notificaciones internas.
- **Dónde se prueba**: Consola de pruebas (`http://localhost:8000/console`, vistas "Notificaciones" y "Admin · Eventos"), Swagger UI y panel de gestión de RabbitMQ (`http://localhost:15672`).
- **Depende de**: Platform estabilizado (Fases 1–4). El contenedor RabbitMQ existente no completa la fase por sí solo.
- **Estado**: Verificada localmente el 2026-10-12 e integrada en `main` (issue #20, PR #21).

### Criterios de aceptación

1. **Envelope versionado**: ID, productor, tipo, fecha, correlación y payload mínimo.
2. **Transactional Outbox**: Cambio de negocio y registro en outbox dentro de la misma transacción de base de datos; publicación recuperable por worker.
3. **Consumo fiable**: Consumo idempotente, reintentos limitados y cola de fallos (dead-letter queue).
4. **Operación**: Fallos visibles y reproceso autorizado y auditado.
5. **Notificaciones internas**: Contrato común de notificaciones, aislamiento entre usuarios y marcado de lectura.
6. **Pruebas y documentación**: Pruebas de rollback, duplicados, caída del broker y reproceso sin duplicar efectos secundarios; configuración de workers y scheduler documentada.

---

## Fase 6 — Despliegue en casa

- **Resultado**: Caddy + HTTPS, servicios privados, backups restaurados, Sentry filtrado, CI.
- **Dónde se prueba**: Ensayo local en `https://localhost:8443` (ver `docs/DEVELOPMENT.md`); después, dominio real en producción.
- **Depende de**: Requisitos de [OPERATIONS.md](docs/OPERATIONS.md). Esta puerta aplica antes de exponer el backend o tratar datos reales.
- **Estado**: Preparada y ensayada en local el 2026-10-12 e integrada en `main` (issue #22, PR #23): imágenes, Compose de producción, HTTPS con la autoridad interna de Caddy, copias y restauración, publicación de versión y vuelta atrás, y CI en GitHub. **No está desplegada públicamente**: el propietario decidió ejecutar de momento en su equipo y contratar un VPS más adelante; dominio y destino externo de las copias se deciden entonces.

### Criterios de aceptación

1. **Infraestructura segura**: Caddy como proxy inverso para HTTPS público; servicios de datos (PostgreSQL, Redis, RabbitMQ) y workers estrictamente privados en la red interna.
2. **Configuración de producción**: Secretos por entorno, `APP_DEBUG=false`, imágenes y dependencias cerradas.
3. **Copia de seguridad y recuperación**: Backups cifrados con retención definida; procedimiento de restauración ensayado y demostrado con datos de prueba.
4. **Observabilidad**: Sentry filtrado sin PII ni datos de negocio; logs y correlación sin secretos.
5. **CI y releases**: Pipeline de integración continua y procedimiento de release con plan de reversión (rollback) o avance ensayado.

---

## Fase 7 — Flowt

- **Resultado**: Carteras, movimientos, suscripciones, importación desde Firebase.
- **Dónde se prueba**: Consola de pruebas (`http://localhost:8000/console`) y Swagger UI. El frontend de Flowt se adapta en una tarea aparte, en su repositorio.
- **Depende de**: Platform estabilizado, auditoría, pruebas aisladas y copias de seguridad restaurables. Verificar legacy antes de fijar el diseño final.
- **Convivencia con Firebase**: la aplicación Flowt actual sigue en uso sobre Firebase y no se apaga; Firebase es de solo lectura para este proyecto y la importación debe poder repetirse. El criterio 6 (corte) queda aplazado hasta que el propietario lo decida.
- **Entregas**: 7.0 preferencias de usuario e inventario (integrada en `main`, issue #24, PR #25); 7.1 carteras, categorías y movimientos manuales (verificada el 2026-10-13 en rama `feat/26/fase-7-1-flowt-carteras-y-movimientos`, issue #26; quedan fuera la revisión asistida y el servidor MCP, por decisión del propietario); 7.3 deudas entre carteras, subsanar, aportaciones extra y compensaciones (verificada el 2026-10-13 en rama `feat/28/fase-7-3-flowt-deudas-y-compensaciones`, issue #28, apilada sobre la 7.1); 7.4 suscripciones, ajustes y PIN de privacidad (verificada el 2026-10-13 en rama `feat/30/fase-7-4-flowt-suscripciones-y-ajustes`, issue #30, apilada sobre la 7.3); 7.2 importador repetible desde una exportación (verificada el 2026-10-13 con datos sintéticos en rama `feat/31/fase-7-2-flowt-importador`, issue #31, apilada sobre la 7.4; guía en [docs/flowt/importacion.md](docs/flowt/importacion.md)); 7.5 correos bancarios. Detalle y diferencias con el diseño en [docs/flowt/inventario-legacy.md](docs/flowt/inventario-legacy.md).

### Criterios de aceptación

1. **Modelo financiero**: Inventario de carteras, movimientos, transferencias, compensaciones, suscripciones y correos bancarios.
2. **Libro de movimientos**: Importes exactos en enteros mínimos con divisa (nunca coma flotante), saldos reconstruibles, aislamiento estricto y control de concurrencia.
3. **Módulos dependientes**: Deuda, compensaciones y suscripciones en entregas separadas.
4. **Correos**: Credenciales protegidas, procesamiento idempotente y revisión previa cuando corresponda.
5. **Importador desde Firebase**: Proceso dry-run, reiniciable e idempotente; informe de diferencias y conciliación exacta de saldos y recuentos sin borrado automático del origen.
6. **Corte y entrega**: Conciliación aceptada explícitamente, pruebas financieras y de aislamiento, contrato frontend verificado y ventana de corte ensayada.

---

## Fase 8 — Zenith

- **Resultado**: Ejercicios, rutinas, entrenamientos, importación.
- **Dónde se prueba**: Swagger UI y frontend de Zenith.
- **Depende de**: Platform y Flowt estabilizados según el orden del producto.
- **Entregas**: 8.1 ajustes, catálogo de ejercicios, rutinas y peso corporal (verificada el 2026-10-13 en rama `feat/33/fase-8-1-zenith-catalogo-rutinas-y-peso`, issue #33); 8.2 entrenamientos, series descendentes, marcas personales y estadísticas (verificada el 2026-10-13 en rama `feat/34/fase-8-2-zenith-entrenamientos-y-marcas`, issue #34, apilada sobre la 8.1); 8.3 planificación semanal y plantillas, racha y justificantes, logros (verificada el 2026-10-14 en rama `feat/38/fase-8-3-zenith-plan-racha-y-logros`, issue #38, apilada sobre la 8.2; logros provisionales); 8.4 importador repetible (verificada el 2026-10-14 con datos sintéticos en rama `feat/41/fase-8-4-zenith-importador`, issue #41, apilada sobre la 8.3; guía en [docs/zenith/importacion.md](docs/zenith/importacion.md)). Las penalizaciones entre Zenith y Flowt pasan a la fase 9. Stack de ramas separado del de Flowt. Detalle en [docs/zenith/inventario-legacy.md](docs/zenith/inventario-legacy.md) y ADR-0010.

### Criterios de aceptación

1. **Catálogo**: Catálogo de ejercicios verificado sin fusiones automáticas ambiguas.
2. **Planificación**: Ejercicios, rutinas y planificación.
3. **Entrenamientos**: Entrenamientos, series, cardio y peso; snapshots históricos del rendimiento realizado y concurrencia del borrador en curso.
4. **Métricas**: Estadísticas, marcas personales y logros reconstruibles desde canonical records.
5. **Importación**: Proceso dry-run, informe de conciliación de historia y recuentos, reversión y recorrido frontend comprobado.

---

## Fase 9 — Ecosistema

- **Resultado**: Automatizaciones por código entre Flowt y Zenith.
- **Entregas**: 9.1 cumplimiento semanal de Zenith (verificada el 2026-10-14 en rama `feat/48/fase-9-1-cumplimiento-semanal`, issue #48, apilada sobre la 8.4); 9.2 reglas de multa por usuario; 9.3 multa y reembolso en Flowt; 9.4 avisos, recordatorios y puesta en marcha. Plan en [docs/ecosistema/plan-fase-9.md](docs/ecosistema/plan-fase-9.md).
- **Dónde se prueba**: Por definir según las reglas de integración.
- **Depende de**: Flowt y Zenith estabilizados en producción.

### Criterios de aceptación

1. **Automatizaciones por código**: Reglas de negocio explícitas entre módulos, con idempotencia y trazabilidad.
2. **Contratos desacoplados**: Comunicación mediante eventos asíncronos; sin consultas ni tablas cruzadas entre bases de datos de módulos.
3. **Hub y operación**: Hub central y administración operativa en funcionamiento.

---

## Reanudar

**Siguiente: probar el backend en el equipo del propietario con Gmail, Gemini y Pub/Sub reales; después, pasar los frontends de Flowt y Zenith al backend e importar los datos de Firebase.**

Las fases 0 a 9 están integradas en `main` (hasta la PR #93): Flowt y Zenith en paridad con las apps actuales, revisión asistida, tickets, Renta, multas, notificaciones push y servidores MCP con los contratos de los Workers y OAuth. El VPS se contrata cuando todo funcione en local. La importación de los datos reales se hace completa y al final, y después se retira el worker antiguo de multas.

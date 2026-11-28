# Decisiones y preguntas abiertas

Revisión: 2026-10-12. Las decisiones de producto vigentes están en [PROJECT.md](../../PROJECT.md). Aquí se registran discrepancias y decisiones arquitectónicas; no son permiso para modificar el código sin tarea autorizada ni requisitos nuevos aceptados.

## Orden confirmado

El propietario confirmó el orden de desarrollo reflejado en [PLAN.md](../../PLAN.md): fases 0 a 9, avanzando una fase cada vez con visto bueno previo. La arquitectura existente mantiene monolito modular (`src/Platform`, `src/Flowt`, `src/Zenith`), sesión de primera parte y migración de Flowt antes de Zenith.

## Registro de decisiones

| ID | Pregunta | Estado y resolución | Cuándo resolver |
| --- | --- | --- | --- |
| D-01 | ¿Qué representa pending y cuándo se activa? | Resuelta en ADR-0001: no se usa para invitaciones; queda reservada para activaciones futuras de aplicaciones o cuentas. | Resuelta (2026-09-16) |
| D-02 | ¿Nombres de campos y reutilización de correo tras borrado? | Resuelta en ADR-0001: se mantienen `name`/`password` y se aplica índice único parcial entre cuentas no eliminadas (`WHERE deleted_at IS NULL`). | Resuelta (2026-09-16) |
| D-03 | ¿Verificación y recuperación de correo en el MVP? | Resuelta en ADR-0001: flujos de correo fuera de la autenticación inicial; gestión administrativa en Fase 2 y recuperación en Fase 4. | Resuelta (2026-09-16) |
| D-04 | ¿Cuándo actualizar PHP/Laravel? | Resuelta en Fase 0 (issue #10): runtime actualizado a PHP 8.5 (`php:8.5-fpm-alpine`) y framework a Laravel 13; verificado en Docker. | Resuelta (2026-10-12) |
| D-05 | ¿Qué trabajos van a Redis o RabbitMQ? | Resuelta en ADR-0005: RabbitMQ reservado exclusivamente para eventos de integración con topología propia mediante php-amqplib y Transactional Outbox; Redis para caché y sesiones. | Resuelta (2026-10-12) |
| D-06 | ¿Cuál es la fuente OpenAPI? | Resuelta: atributos PHP como fuente única del contrato OpenAPI; la especificación JSON se genera con L5 Swagger (`php artisan l5-swagger:generate`). | Resuelta (2026-10-12) |
| D-07 | ¿Dónde y con qué objetivos se despliega? | Resuelta parcialmente en ADR-0006: resuelto el cómo (Caddy, redes separadas, imagen inmutable, backups age, CI, Sentry filtrado); sobre el dónde, el propietario decidió el 2026-10-12 ejecutarlo de momento en su propio equipo y pasar a un VPS más adelante; dominio, destino externo de copias y RPO/RTO definitivos se deciden con el VPS. | Fase 6 (resuelta parcialmente, 2026-10-12) |
| D-08 | ¿Modelo de catálogo, ciclo de vida de aplicaciones y control de acceso? | Resuelta en ADR-0003: catálogo con estados y disponibilidad, activación implícita para obligatorias, preservación de datos, 404 para lo no disponible, middleware `app.access` y consola de pruebas local. | Resuelta (2026-10-12) |
| D-09 | ¿Modelo de libro de movimientos, carteras y categorías para Flowt? | Resuelta en ADR-0007: saldo reconstruido desde asientos, movimientos y asientos inmutables con anulación, categorías del sistema y propias por cuenta, importes en unidades mínimas, saldos negativos provisionales permitidos, contabilización centralizada en `PostTransaction` y convivencia de solo lectura con Firebase. | Fase 7.1 (resuelta, 2026-10-13) |
| D-10 | ¿Modelo de deudas entre carteras, subsanar, aportaciones extra y compensaciones para Flowt? | Resuelta en ADR-0008: deuda como libro de apuntes derivado (`flowt_wallet_debt_entries`), prestamista única activa por cartera, reglas de subsanar como columnas de cartera, registro de extras aplicadas por nómina (`flowt_wallet_extra_applications`), compensaciones como enlaces normalizados sin movimiento de fondos (`flowt_transaction_compensations`) y paridad con el dominio de la aplicación actual. | Fase 7.3 (resuelta, 2026-10-13) |
| D-11 | ¿Modelo de suscripciones recurrentes, preferencias financieras y PIN de privacidad para Flowt? | Resuelta en ADR-0009: cálculo en doceavos enteros con redondeo final único, cartera de suscripciones por divisa sin alterar saldo, totales sin mezclar divisas, `next_charge_date` nunca anterior al inicio y nulo tras baja, sincronización desatendida cada 15 min (`flowt:subscriptions:sync`), PIN numérico de 4-8 dígitos con hash Bcrypt y bloqueo tras 5 intentos (HTTP 423). | Fase 7.4 (resuelta, 2026-10-13) |
| D-12 | ¿Modelo de importación repetible desde Firebase para Flowt? | Resuelta en ADR-0011: extracción desacoplada mediante export.mjs en local sin acceso a red del backend, correspondencia e idempotencia mediante migration_id_mappings con hash SHA-256 normalizado, reconstrucción contable de saldos y conciliación con informe y opción --adjust, aperturas de deuda sin saldo, depuración controlada con --prune y exclusión del PIN. | Fase 7.2 (resuelta, 2026-10-13) |

| D-13 | ¿Cómo se exponen Flowt y Zenith a asistentes por MCP? | Resuelta en ADR-0016: `laravel/mcp` con herramientas que reutilizan los controladores de la API y tokens personales por aplicación (lectura o escritura, hasta 90 días) válidos solo en `/mcp/*`; OAuth cuando haya VPS. | Resuelta (2026-11-28) |

No anticipar decisiones de fases lejanas como requisito bloqueante para las tareas inmediatas.

## Registro ADR

Un ADR registra contexto, alternativas, decisión y consecuencias. Usar [TEMPLATE.md](TEMPLATE.md), nombre `NNNN-descripcion.md` y estado `propuesta`, `aceptada`, `rechazada` o `sustituida`.

- [ADR-0001: Decisiones de identidad para el MVP](0001-identity-mvp-decisions.md) (aceptada, 2026-09-16).
- [ADR-0002: Decisiones de administración, autorización y auditoría](0002-administracion-y-auditoria.md) (aceptada, 2026-10-12).
- [ADR-0003: Catálogo de aplicaciones, acceso por usuario y consola de pruebas](0003-catalogo-de-aplicaciones-y-acceso.md) (aceptada, 2026-10-12).
- [ADR-0004: Google OAuth, credenciales y sesiones](0004-google-y-credenciales.md) (aceptada, 2026-10-12).
- [ADR-0005: Eventos de integración y notificaciones internas](0005-eventos-y-notificaciones.md) (aceptada, 2026-10-12).
- [ADR-0006: Despliegue en servidor doméstico](0006-despliegue-en-casa.md) (aceptada, 2026-10-12).
- [ADR-0007: Libro de movimientos, carteras y categorías de Flowt](0007-flowt-libro-de-movimientos.md) (aceptada, 2026-10-13).
- [ADR-0008: Deudas entre carteras, subsanar, aportaciones extra y compensaciones de Flowt](0008-flowt-deudas-y-compensaciones.md) (aceptada, 2026-10-13).
- [ADR-0009: Suscripciones, ajustes y PIN de privacidad de Flowt](0009-flowt-suscripciones-y-ajustes.md) (aceptada, 2026-10-13).
- [ADR-0010: Catálogo, rutinas y unidades de Zenith](0010-zenith-catalogo-rutinas-y-unidades.md) (aceptada, 2026-10-13).
- [ADR-0011: Importador repetible de Flowt desde exportación de Firestore](0011-flowt-importador-repetible.md) (aceptada, 2026-10-13).
- [ADR-0012: Importador repetible de Zenith desde exportación de Firebase](0012-zenith-importador-repetible.md) (aceptada, 2026-10-14).
- [ADR-0013: Tiempo real con Laravel Reverb](0013-tiempo-real-con-reverb.md) (aceptada, 2026-10-14).
- [ADR-0014: Multas automáticas por eventos entre Zenith y Flowt](0014-multas-automaticas-por-eventos.md) (aceptada, 2026-10-15).
- [ADR-0015: Lectura de correos bancarios con Gmail de solo lectura, clave Gemini por usuario y revisión por umbral](0015-correos-bancarios-gmail-e-ia.md) (aceptada, 2026-10-15).

Una propuesta solo pasa a aceptada con evidencia de la decisión del propietario o dentro de una elección técnica rutinaria autorizada y coherente con PROJECT. Citar fecha y motivo; actualizar la especificación afectada. No crear ADR aceptados retroactivamente inventando conversaciones.

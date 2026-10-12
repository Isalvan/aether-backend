# ADR-0005: Eventos de integración y notificaciones internas

- Estado: aceptada
- Fecha: 2026-10-12
- Alcance: Platform/Events, Platform/Notifications, mensajería asíncrona sobre RabbitMQ
- Origen: Fase 5 — Eventos y notificaciones (PLAN.md, PROJECT.md apartados 12 y 13)
- Autoridad: decisión del coordinador dentro del alcance aprobado por el propietario para la Fase 5

## Contexto

La Fase 5 de `aether-backend` introduce la infraestructura de eventos de integración sobre RabbitMQ 3.13 y el sistema canónico de notificaciones internas de Platform. La comunicación asíncrona entre módulos (Platform, Flowt y Zenith) requiere garantías estrictas de consistencia con la base de datos PostgreSQL, desacoplamiento de dependencias, entrega fiable ante fallos temporales de red o caída del broker, deduplicación de efectos secundarios y visibilidad operativa de errores sin comprometer la seguridad ni duplicar datos en tablas relacionales.

## Alternativas

1. **Librería de mensajería y formato de transporte**:
   - *Alternativa A*: Utilizar el sistema de colas integrado de Laravel (`Queue` y `Jobs`) con un conector AMQP de la comunidad. Descartada: las colas de Laravel serializan clases PHP específicas del framework (`Job` serializado), acoplando el formato del mensaje a la estructura interna de la aplicación e impidiendo establecer un contrato estable, neutral y versionado interoperable entre módulos o con futuros componentes externos.
   - *Alternativa B*: Utilizar directamente `php-amqplib` (v3.7) con una topología declarativa propia (exchange `topic` `{prefix}.events`, colas de trabajo, colas de espera por reintento y colas de fallos por consumidor) y un sobre (`Envelope`) estandarizado en JSON versionado. Aceptada: el sobre y la topología representan un contrato de integración propio, agnóstico y estable entre los módulos del sistema.

2. **Garantía de publicación: Transactional Outbox**:
   - *Alternativa A*: Publicar directamente en RabbitMQ en el momento de ejecutar la acción de dominio (antes o después del commit de PostgreSQL). Descartada: adolece del problema de la doble escritura (*dual-write*). Si la publicación se realiza antes del commit y la base de datos falla, se emite un evento fantasma; si se publica tras el commit y la red o el broker fallan, el evento se pierde definitivamente sin constancia en el sistema.
   - *Alternativa B*: Patrón Transactional Outbox mediante la tabla `outbox_messages`. La emisión del evento y el cambio de negocio se persisten dentro de la misma transacción PostgreSQL. Un proceso en segundo plano (`php artisan aether:outbox:publish`) sondea la tabla extrayendo lotes con `SELECT ... FOR UPDATE SKIP LOCKED`, publica en RabbitMQ exigiendo confirmación del broker (`confirm_select` y `wait_for_pending_acks`) y marca la fila como publicada (`published_at`). Aceptada: asegura atomicidad transaccional y previene colisiones o bloqueos entre múltiples instancias del publicador.

3. **Mecanismo de reintentos escalonados**:
   - *Alternativa A*: Instalar y utilizar el plugin de mensajes diferidos de RabbitMQ (`rabbitmq-delayed-message-exchange`). Descartada: requiere instalar y mantener plugins externos no oficiales en el servidor RabbitMQ, incrementando la complejidad de despliegue y actualización de la infraestructura.
   - *Alternativa B*: Topología de reintentos basada en colas de espera nativas con tiempo de expiración por mensaje (`x-message-ttl`) y enrutamiento hacia la cola de trabajo principal mediante dead-lettering (`x-dead-letter-exchange` por defecto y `x-dead-letter-routing-key`). Cada consumidor dispone de colas secuenciales de reintento (`.retry.1`, `.retry.2`, etc.) con retardos configurables (`platform.events.retry_delays`). Al expirar el TTL, RabbitMQ reinyecta el mensaje en la cola de trabajo. Aceptada: utiliza exclusivamente primitivas estándar y nativas de RabbitMQ 3.13.

4. **Gestión y almacenamiento de mensajes fallidos**:
   - *Alternativa A*: Duplicar los mensajes fallidos en una tabla relacional en PostgreSQL (`dead_letter_messages` o similar) para su inspección desde el panel de administración. Descartada: crea redundancia y desincronización de estado entre la base de datos y el broker de mensajería; contradice la directriz de `docs/database/database.md` (apartado 5.12).
   - *Alternativa B*: La cola de fallos (*dead-letter queue*) reside exclusivamente en RabbitMQ (`{prefix}.{consumer}.dead`). La API administrativa (`/api/v1/admin/events/failed`) inspecciona directamente la cola duradera del broker para consultar, reprocesar o descartar mensajes, registrando las acciones correspondientes en la tabla de auditoría `audit_entries`. Aceptada: mantiene a RabbitMQ como fuente única de verdad para el estado de la mensajería en tránsito y fallida.

5. **Garantía de entrega e idempotencia de consumidores**:
   - *Alternativa A*: Asumir entrega exactamente una vez (*exactly-once*) o almacenar el estado de procesamiento en claves de Redis. Descartada: el protocolo AMQP proporciona entrega "al menos una vez" (*at-least-once*); Redis no participa en las transacciones ACID de PostgreSQL, lo que permitiría fallos inconsistentes si la base de datos revierte pero Redis marca el mensaje como procesado.
   - *Alternativa B*: Registro relacional en la tabla `consumed_messages` con restricción de unicidad compuesta `UNIQUE (message_id, consumer)`. El consumidor inserta este registro dentro de la misma transacción PostgreSQL que aplica el efecto de negocio. Si la transacción revierte por cualquier fallo, el registro de consumo también revierte, permitiendo el reintento limpio sin duplicar efectos. Aceptada.

6. **Estrategia de conexión y sondeo**:
   - *Alternativa A*: Consumo continuo reactivo mediante `basic_consume` con latidos (*heartbeat*) frecuentes. Descartada: bucles bloqueantes de suscripción dificultan el control de paradas ordenadas y lotes acotados (`--once`, `--max-messages`, `--max-time`), y transacciones de base de datos lentas pueden demorar el latido provocando la desconexión forzada del socket TCP por parte del broker.
   - *Alternativa B*: Desactivar el latido en la conexión (`heartbeat = 0`) y consumir mediante sondeo explícito con `basic_get`. Los workers gestionan el control de flujo por lotes, pausas entre ciclos vacíos y captura de señales SIGTERM/SIGINT, manejando las interrupciones de red como errores de E/S recuperables. Aceptada.

7. **Alcance de canales de notificación**:
   - *Alternativa A*: Implementar pasarelas externas de correo electrónico y notificaciones push web o móviles en esta fase. Descartada: la decisión ADR-0001 estableció que los canales externos de correo quedan fuera de las fases iniciales hasta disponer de infraestructura de producción validada (Fase 6).
   - *Alternativa B*: Notificaciones exclusivamente internas a través de la entidad `notifications` de Platform, accesibles por API y consola de pruebas. El diseño contempla enlaces relativos seguros (`action_url`) y contexto estructurado (`context`), permitiendo conectar en el futuro consumidores de correo o push a los mismos eventos de integración sin alterar el modelo. Aceptada.

## Decisión

1. **`php-amqplib` y sobre neutral**: La integración asíncrona se implementa directamente con `php-amqplib` 3.7. Los eventos viajan sobre un exchange topic duradero (`{prefix}.events`) encapsulados en un sobre inmutable (`Envelope`) serializado en JSON con identificador único, versión, productor, marcas temporales UTC, correlación y payload mínimo.
2. **Transactional Outbox con sondeo y `SKIP LOCKED`**: Los cambios de dominio y el registro en `outbox_messages` ocurren en la misma transacción PostgreSQL mediante `RecordOutboxMessage`. El comando `aether:outbox:publish` sondea periódicamente la tabla seleccionando lotes con `FOR UPDATE SKIP LOCKED`, publica en RabbitMQ bajo confirmaciones del broker (`confirm_select`) y marca la publicación.
3. **Reintentos con colas de espera TTL nativas**: Tras un fallo de consumo, el mensaje se redirige a colas de espera con `x-message-ttl` decrecientes o crecientes según `platform.events.retry_delays` (por defecto 5s, 30s, 120s) y `x-dead-letter-exchange` de vuelta a la cola de trabajo. Agotados los reintentos, el mensaje pasa a la cola de fallos.
4. **Cola de fallos duradera en RabbitMQ**: La dead-letter queue (`{prefix}.{consumer}.dead`) se aloja únicamente en RabbitMQ. Los endpoints administrativos de `/api/v1/admin/events/failed` permiten consultar (hasta 100 mensajes, sin payload), reprocesar (reinyectando con entrega a 1) y descartar mensajes directamente del broker, auditando cada acción.
5. **Idempotencia transaccional**: La deduplicación se implementa registrando `(message_id, consumer)` en la tabla `consumed_messages` dentro de la transacción de negocio del consumidor.
6. **Conexión sin latido y sondeo con `basic_get`**: Se configura `heartbeat = 0` para evitar cierres de socket por bloqueo durante operaciones pesadas de base de datos; los workers consumen mediante `basic_get` en ciclos controlados.
7. **Notificaciones internas exclusivas**: La primera versión restringe las notificaciones a la bandeja interna de la plataforma (`notifications`), garantizando aislamiento absoluto entre usuarios, enlaces de acción exclusivamente internos y purga de caducadas.

## Consecuencias

- Desacoplamiento estricto entre productores y consumidores sin dependencias de código entre aplicaciones de negocio (Flowt y Zenith no comparten transacciones ni modelos de base de datos).
- Se elimina el riesgo de inconsistencias por fallos parciales entre la base de datos relacional y el broker de mensajería (garantía de entrega al menos una vez).
- La topología de RabbitMQ no depende de plugins de terceros y funciona sobre cualquier instalación estándar de RabbitMQ 3.13.
- Modificar las esperas de reintento (`AETHER_EVENTS_RETRY_DELAYS`) requiere recrear la topología con `php artisan aether:events:setup --fresh` debido a la inmutabilidad de los argumentos de colas AMQP.
- Las colas de fallos no saturan la base de datos relacional y la intervención humana queda auditada en `audit_entries`.
- La plataforma queda preparada para incorporar pasarelas externas (correo, push) en fases futuras simplemente añadiendo nuevos consumidores suscritos a los eventos existentes.

## Verificación y documentación

- Pruebas automatizadas de características en Pest (`tests/Feature/`) cubriendo publicación de outbox, entrega con confirmación, reintentos por TTL, desvío a dead-letter queue, idempotencia ante duplicados, endpoints de administración y aislamiento de notificaciones.
- Configuración de pruebas aislada mediante el prefijo `aether_testing` y reintentos inmediatos (`[0, 0]`), asegurando independencia respecto a las colas de desarrollo.
- Especificación OpenAPI documentada mediante atributos PHP para las rutas de eventos y notificaciones.
- Documentación técnica actualizada: `DATABASE.md`, `docs/API.md`, `docs/SECURITY.md`, `docs/DEVELOPMENT.md`, `docs/OPERATIONS.md`, `docs/decisions/README.md`.
- Verificación local del 2026-10-12 y revisión independiente de fiabilidad y seguridad: ver `STATUS.md` y el apartado de eventos de `docs/SECURITY.md`, que recoge los límites aceptados.

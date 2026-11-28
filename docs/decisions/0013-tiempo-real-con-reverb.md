# ADR-0013: Tiempo real con Laravel Reverb

- Estado: aceptada
- Fecha: 2026-10-14
- Alcance: `config/reverb.php`, `config/broadcasting.php`, `routes/channels.php`, `bootstrap/app.php`, servicio `reverb` en `docker-compose.yml`, frontends consumidores (Flowt, Platform)
- Origen: Capacidad de tiempo real para sincronización de recursos hacia el frontend (PLAN.md, PROJECT.md)

## Contexto

Los clientes web de la plataforma (como el frontend de Flowt en React 19 y las interfaces de Platform) necesitan reflejar cambios en sus recursos cuando ocurren mutaciones originadas en la misma u otras sesiones del usuario, sin obligar al usuario a recargar la página completa ni recurrir a sondeos periódicos continuos contra la API REST.

Para ello se requiere una capacidad de tiempo real basada en WebSockets que cumpla las siguientes condiciones:
1. **Desacoplamiento y autorización unificada**: la autorización de canales debe reutilizar la misma sesión basada en cookies de Sanctum y protección CSRF que el resto de la API, garantizando que cada cuenta acceda únicamente a sus propios eventos.
2. **Carga mínima y no duplicación de lógica**: el websocket debe actuar como mecanismo de invalidación de caché ("thin event"), sin transportar datos confidenciales, conceptos ni importes financieros, delegando la obtención y autorización de los recursos en la API REST.
3. **Consistencia transaccional y tolerancia a fallos**: la emisión debe producirse únicamente tras confirmar la transacción en base de datos (`afterCommit`), evitando eventos fantasma tras un rollback. Asimismo, una indisponibilidad o fallo del servidor de websockets no debe abortar la operación de negocio en la API HTTP.
4. **Resiliencia en el frontend**: el aviso de tiempo real es una mejora sobrevenida; si el canal de websockets se interrumpe, el cliente debe mantener una degradación elegante volviendo a pedir los datos al recuperar el foco de la ventana.

## Alternativas

1. **Servidor y protocolo de WebSockets**:
   - *Alternativa A*: Servidor compatible con Pusher externo (Soketi). Descartada: proyecto con escaso mantenimiento en la comunidad, lo que introduce riesgos de soporte, compatibilidad y seguridad a largo plazo.
   - *Alternativa B*: Server-Sent Events (SSE) servidos por PHP-FPM. Descartada: al ser conexiones persistentes unidireccionales, cada pestaña abierta del navegador mantendría ocupado un worker de PHP-FPM de forma continua, saturando rápidamente los procesos disponibles del servidor web.
   - *Alternativa C*: Laravel Reverb 1.12 en un contenedor dedicado (`reverb`). Aceptada: servidor oficial de WebSockets de Laravel con protocolo Pusher, optimizado para alto rendimiento mediante bucle asíncrono sobre ReactPHP, integrable de forma nativa con el sistema de broadcasting y los middleware del framework.

2. **Estrategia de carga de datos en los eventos**:
   - *Alternativa A*: Enviar el recurso completo con todos sus atributos en el payload del evento de websocket. Descartada: duplicaría los transformadores, la serialización y las comprobaciones de permisos de la API REST, incrementaría el consumo de ancho de banda y expondría datos sensibles (importes monetarios, nombres de bancos, conceptos) a través de conexiones de websocket.
   - *Alternativa B*: Aviso mínimo de invalidación (`resource.changed`). Aceptada: el evento transporta exclusivamente la referencia mínima (`app`, `resource`, `action` y los `ids` afectados). El cliente recibe el aviso e invalida su caché local, solicitando el recurso actualizado a través del endpoint habitual de la API REST, que aplica permisos de cuenta y devuelve la representación canónica.

## Decisión

1. **Servidor Reverb**: Se adopta Laravel Reverb 1.12 ejecutándose en el servicio `reverb` de `docker-compose.yml` (puerto 8080 dentro de Docker, publicado en el 6001 del equipo; protocolo Pusher). En desarrollo local, el cliente web se conecta a `ws://localhost:8080`.
2. **Restricción de orígenes y eventos de cliente**:
   - Los orígenes permitidos se definen taxativamente en `REVERB_ALLOWED_ORIGINS` (por defecto `localhost,127.0.0.1`). Se prohíbe explícitamente el uso del comodín `*`.
   - Se desactivan los eventos de cliente configurando `accept_client_events_from = none`: los clientes no pueden enviarse mensajes entre sí a través del servidor.
3. **Canal privado de usuario y autorización**:
   - Se utiliza un único canal privado por usuario: `users.{id}`, donde `{id}` corresponde al identificador de la cuenta (`user_id`).
   - La autorización se realiza mediante `POST /broadcasting/auth`, protegido por la pila de middleware `web`, `account.session` y `auth:sanctum`, exigiendo la cookie de sesión y la cabecera `X-XSRF-TOKEN`.
   - La regla en `routes/channels.php` restringe la suscripción exclusivamente al dueño de la cuenta (`$user->getKey() === $id`).
4. **Contrato del evento `resource.changed`**:
   - Se establece un único evento `resource.changed` con carga mínima:
     `{"app": "flowt"|"platform", "resource": ..., "action": "created"|"updated"|"deleted"|"voided"|"imported", "ids": [...]}`.
   - Recursos admitidos:
     - Flowt: `transactions`, `wallets`, `banks`, `subscriptions`, `categories`, `settings`.
     - Platform: `notifications`.
   - Acciones: `created`, `updated`, `deleted`, `voided`, `imported`.
   - Reglas de propagación: cualquier mutación en un movimiento emite también `wallets` con acción `updated` (para recalcular saldos) y, si tiene banco asociado, `banks` con acción `updated`.
   - Importación de Flowt: emite `{"app":"flowt","resource":"*","action":"imported","ids":[]}`.
   - Nunca viajan importes, nombres ni conceptos en el payload.
5. **Difusión tras commit y tolerancia a fallos**:
   - La difusión se realiza tras la confirmación de la transacción en PostgreSQL (`afterCommit`). Si la transacción revierte, no se difunde ningún evento.
   - Si el servidor de WebSockets falla o no está disponible, la petición HTTP original no se interrumpe ni devuelve error (se registra la anomalía).
   - El aviso de websocket es complementario: el frontend debe seguir funcionando sin conexión websocket, volviendo a solicitar los datos al recuperar el foco de la ventana.
6. **Gestión de claves**:
   - `REVERB_APP_KEY` es pública en el protocolo Pusher.
   - `REVERB_APP_SECRET` permanece exclusivamente en el servidor.
   - Los valores presentes en `.env.example` son exclusivos de desarrollo local y deben generarse nuevos valores para cada entorno.
7. **Resolución de dependencias**:
   - Reverb 1.12 exige `guzzlehttp/psr7` 2.x. Como consecuencia, Guzzle (dependencia indirecta de Laravel compatible con versiones 7 y 8) desciende temporalmente de la versión 8 a la 7. Se volverá a Guzzle 8 en cuanto Reverb actualice su restricción.
8. **Alcance de despliegue**:
   - El contenedor `reverb` se incorpora en `docker-compose.yml` para desarrollo local. En producción está en `compose.prod.yml`, en la red interna; Caddy le envía `/app/*` y el navegador conecta a `wss://<dominio>/app/<clave>`.

## Consecuencias

- Los frontends reaccionan inmediatamente a cambios producidos en sus recursos sin saturar la API REST con sondeos periódicos ni requerir recargas manuales.
- No se duplica la lógica de autorización ni el formateo de datos en el servidor de websockets: la API REST sigue siendo la única fuente de verdad y control de acceso.
- Aislamiento total: ningún usuario puede recibir avisos de recursos ajenos ni emitir eventos no autorizados hacia otros clientes.
- La fiabilidad de las peticiones HTTP no depende del estado del servicio de WebSockets.
- Dependencia de Guzzle temporalmente fijada en v7 hasta compatibilidad upstream de Reverb.

## Verificación y documentación

- Comprobación del servicio `reverb` en Docker: `docker compose logs reverb`.
- Autorización de canales privados validada en `POST /broadcasting/auth` con cookies de sesión y token CSRF.
- Documentación técnica actualizada:
  - `docs/decisions/README.md`: registro del ADR-0013.
  - `docs/DEVELOPMENT.md`: apartado del servicio Reverb y variables de entorno.
  - `docs/SECURITY.md`: modelo de seguridad de canales privados, autorización y carga mínima.
  - `docs/frontend/migracion-flowt.md`: guía de integración con `laravel-echo` y `pusher-js`.
  - `docs/API.md`: especificación de `POST /broadcasting/auth` y del evento `resource.changed`.

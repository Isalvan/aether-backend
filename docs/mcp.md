# Servidores MCP

Flowt y Zenith tienen cada uno un servidor MCP para que un asistente (Claude Code, Claude Desktop u otro cliente MCP) consulte y, si se permite, cambie los datos de la cuenta. Decisión y límites en [ADR-0016](decisions/0016-servidores-mcp.md).

| Aplicación | URL | Herramientas |
| --- | --- | --- |
| Flowt | `http://localhost:8000/mcp/flowt` | Las 46 herramientas del Worker MCP de Flowt, con su contrato exacto: movimientos, huchas, suscripciones, categorías, Renta, correos pendientes e historial, y revisión programada; más 6 propias del backend: próximos cobros, bancos y su saldo, tickets, préstamos entre huchas y cuadre de una hucha |
| Zenith | `http://localhost:8000/mcp/zenith` | Las 32 herramientas y el prompt `disenar_mesociclo` del Worker MCP de Zenith, con su contrato exacto: entrenos (registrar, editar por operaciones, fusionar, borrar), rutinas, ejercicios propios, plan semanal y plantillas, perfil, peso, racha, récords, logros y análisis; más las de Salud: `get_health_data` (resumen diario), `get_workout_health_data` (cada entreno con su pulso, zonas, recuperación y el sueño previo) y `get_health_timeline` (series intradía por minuto y fases del sueño); y 5 propias del backend: qué toca hoy, cumplimiento semanal, resumen del periodo, progresión de un ejercicio y entreno en curso |

Los cambios hechos por MCP llegan en directo a la aplicación abierta, como con Firestore: Flowt avisa desde sus acciones y, en Zenith, cada herramienta de escritura que termina bien emite `resource.changed` con recurso `*` (las lecturas y los errores no avisan).

## Flowt: el contrato del Worker

`/mcp/flowt` publica exactamente el contrato del Worker antiguo (`flowt/mcp-worker`): las mismas 46 herramientas, con el mismo nombre, descripción, `inputSchema` (argumentos en español, importes en euros, `additionalProperties: false`), anotaciones e instrucciones del servidor. Los contratos están copiados tal cual en `resources/mcp/flowt-worker-tools.json`; si el Worker cambia, se vuelve a copiar ese fichero.

Cada herramienta (`Platform\Mcp\Worker\FlowtWorkerTools`) traduce sus argumentos a una o varias llamadas a la API (`Platform\Mcp\Tools\InternalApi`, que usa el mismo controlador, validación y filtrado por propietario que el frontend) y devuelve la respuesta con la forma del Worker (`Platform\Mcp\Worker\FlowtShapes`, el equivalente de `mappers.ts` del frontend): `importe` en euros, `tipo` gasto/ingreso/traspaso con las dos patas `:out`/`:in`, `categoria` con el código de sistema, huchas y suscripciones con sus campos en español. Repetir una escritura con el mismo `operation_id` devuelve el mismo resultado sin volver a aplicarla durante 7 días.

Diferencias de fondo que no cambian el contrato: `delete_movement` anula el movimiento (desaparece de las listas, como antes), `convert_movement` lo corrige con uno nuevo y `get_movement_context` solo existe para movimientos con revisión programada, como en el Worker. Los rechazos de la revisión llevan el mensaje de la API (`version_conflict`, `configuration_conflict`, `operation_conflict`, `manual_field`, `review_closed`, `revert_conflict`).

### Herramientas propias del backend (Flowt)

No existían en el Worker; siguen sus convenciones (argumentos en español, importes en euros, `operation_id` en las escrituras) y aparecen tras las 46:

| Herramienta | API | Qué hace |
| --- | --- | --- |
| `list_upcoming_charges` | `GET /flowt/subscriptions/upcoming` y carteras | Cobros de los próximos `days` (30 por defecto) y, por hucha, el total, el saldo que queda (`saldo_tras_cobros`), si llega (`alcanza`) y el primer cobro que ya no cubre (`falta_desde`) |
| `list_banks` | `GET /flowt/banks` | Bancos con el saldo estimado desde su ancla; total estimado frente al total de las huchas y diferencia |
| `set_bank_balance` | `PUT /flowt/banks/{id}/anchor` | Guarda el saldo real que muestra el banco; no crea movimientos |
| `get_receipt` | `GET /flowt/transactions/{id}/receipt` | Ticket del movimiento con líneas, personas, la parte exacta de cada una (`Flowt\Receipts\ReceiptSplit`, misma regla que la app) y si ya pagó |
| `lend_between_huchas` | `POST /flowt/wallets/{id}/loan` | Préstamo de una hucha a otra, devuelto en `meses` cuotas |
| `reconcile_hucha` | `POST /flowt/wallets/{id}/reconcile` | Lleva la hucha al `saldo_real` con un ajuste por la diferencia (no para la de efectivo); si ya cuadra no hace nada |

## Zenith: el contrato del Worker

`/mcp/zenith` publica exactamente el contrato del Worker antiguo (`zenith-fit/src/mcp`): las mismas 32 herramientas (copiadas en `resources/mcp/zenith-worker-tools.json`) y el prompt `disenar_mesociclo` con su texto. Además publica tres herramientas de Salud de solo lectura que no existían en el Worker: `get_workout_health_data` (sobre `GET /zenith/health/workouts`), `get_health_timeline` (sobre `GET /zenith/health/minutes` y `/sleep-stages`, rango máximo 7 días) y `get_health_data`: los días de `GET /api/v1/zenith/health/days` en camelCase, filtrables por `startDate`/`endDate` y `limit` (14 por defecto, 180 como máximo). Los argumentos son los de la app (camelCase y forma de Firestore: `exerciseId` es la clave del sistema como `bench-press`, `exerciseDocId` el ejercicio propio, `expectedUpdatedAt` la versión leída) y cada respuesta lleva el mismo texto (Markdown en las lecturas, con `<user_data>`) y `structuredContent` con la forma que ve la app.

`Platform\Mcp\Worker\ZenithWorkerTools` traduce cada herramienta a la API con las mismas reglas que el frontend (`src/data/api/mappers.js`, portado en `ZenithShapes`): las horas `HH:mm` van en la zona horaria de la cuenta, los ejercicios que no existen se crean como propios antes de guardar y `requestId` evita duplicados durante 30 días. Las escrituras avisan en directo a la app abierta (`resource.changed` con recurso `*`).

Herramientas propias del backend (solo lectura, texto Markdown con `<user_data>` y `structuredContent` en camelCase):

| Herramienta | API | Qué hace |
| --- | --- | --- |
| `get_today_plan` | `GET /zenith/plan/day`, rutinas, `compliance/weeks` y `streak` | Rutina que toca un día (hoy por defecto) con sus ejercicios, si ya está hecha, cómo va la semana frente al objetivo y la racha |
| `get_weekly_compliance` | `GET /zenith/compliance/weeks` | Objetivo, días protegidos, entrenados, los que ya no se pueden recuperar y estado de cada semana (8 por defecto) |
| `get_training_summary` | `GET /zenith/stats/summary` | Entrenos, días, tiempo, volumen, series efectivas y reparto por músculo y semana (últimos 28 días por defecto) |
| `get_exercise_progress` | Historial de entrenos | Por sesión: mejor serie, 1RM estimado, volumen y series; tendencia del periodo. Si el texto coincide con varios ejercicios pide el `exerciseId` |
| `get_current_workout` | `GET /zenith/workouts/current` | Entreno en curso con las series hechas y los minutos transcurridos |

Diferencias de fondo que no cambian el contrato: los récords, el volumen por músculo y `find_sets` se calculan sobre los entrenos terminados del backend; `get_achievements` devuelve los 33 logros y el árbol de habilidades que calcula el backend con el mismo catálogo y motor que la pantalla de la app (el Worker antiguo leía unos contadores obsoletos); `merge_workouts` usa la fusión del backend (misma propuesta: mayor volumen por serie, empate para A) y después ajusta fecha y horas a la elección.

## Crear un token

Cada token es de una sola aplicación, caduca en 90 días como mucho y por defecto solo permite consultar.

- Desde la consola: `docker compose exec app php artisan aether:mcp:token tu@correo flowt --write --name="Claude Code"`.
- Desde la API, con sesión: `POST /api/v1/account/mcp-tokens` con `{"application": "flowt", "name": "Claude Code", "write": true, "expires_in_days": 90}`.

El valor solo se muestra una vez. Para revocarlo: `DELETE /api/v1/account/mcp-tokens/{id}`. Los tokens caen solos al deshabilitar o eliminar la cuenta y al cambiar o restablecer la contraseña.

## Conectar Claude Code

```sh
claude mcp add --transport http aether-flowt http://localhost:8000/mcp/flowt --header "Authorization: Bearer <token>"
claude mcp add --transport http aether-zenith http://localhost:8000/mcp/zenith --header "Authorization: Bearer <token>"
```

## Conectar por OAuth (ChatGPT y otros conectores remotos)

Igual que en los Workers: el cliente se registra solo y el usuario aprueba la conexión en la pantalla de su aplicación, sin copiar ningún token. Hace falta una URL pública (`APP_URL`) y configurar la pantalla de consentimiento de cada aplicación con `AETHER_MCP_FLOWT_CONSENT_URL` y `AETHER_MCP_ZENITH_CONSENT_URL`.

1. Una llamada sin token a `/mcp/{app}` responde 401 con `WWW-Authenticate` (lo añade laravel/mcp) apuntando a `/.well-known/oauth-protected-resource/mcp/{app}`. Los metadatos del servidor de autorización están en `/.well-known/oauth-authorization-server`.
2. El cliente se registra en `POST /oauth/register` (cliente público, sin secreto) y abre `GET /oauth/authorize`. Esa ruta redirige a la pantalla de consentimiento de la aplicación del recurso pedido, con la misma petición.
3. La pantalla, con la sesión del usuario, describe la petición con `POST /api/v1/account/mcp-oauth/preview` (`{"params": {...}}`) y responde con `POST /api/v1/account/mcp-oauth/decision` (`{"params": {...}, "approve": true, "write": false}`). Después lleva al navegador a `data.redirect_to`.
4. El cliente cambia el código en `POST /oauth/token` con PKCE S256. Recibe un token de acceso de una hora, que es un token personal de Sanctum con los permisos de la conexión, y uno de renovación de 90 días que rota en cada uso. `POST /oauth/revoke` termina la conexión.

Las aplicaciones conectadas se listan con `GET /api/v1/account/mcp-connections` (`?application=zenith` para filtrar) y se desconectan con `DELETE /api/v1/account/mcp-connections/{id}`. Un código usado dos veces, o un token de renovación antiguo usado después de rotar, termina la conexión.

Cambiar o restablecer la contraseña, deshabilitar la cuenta o eliminarla revoca todos sus códigos, conexiones y tokens OAuth. El canje y la renovación requieren una cuenta activa. Al renovar, el permiso de escritura siempre conserva el de lectura.

El registro responde HTTP 400 con `invalid_client_metadata` si `grant_types` contiene valores distintos de los tipos admitidos, y con `invalid_redirect_uri` si el host de retorno supera los 253 caracteres. El canje de un código antiguo con ese host también devuelve `invalid_redirect_uri`.

## Widgets de escritorio

`GET /widget/flowt/summary` devuelve las carteras activas con su saldo (`balance_minor`), los totales por divisa y los totales del mes en curso, sin identificadores. Se usa con un token MCP de Flowt de solo lectura en `Authorization: Bearer <token>` y nunca con la cookie de sesión. Admite CORS desde cualquier origen y sin credenciales (`Access-Control-Allow-Origin: *`), porque lo llaman webviews de escritorio como la barra de Seelen UI (origen `http://tauri.localhost`); la petición previa `OPTIONS` se responde sin token. Con `?format=text` el mismo JSON sale como `text/plain`, porque Seelen UI 2.8.12 rompe los elementos de la barra cuyo `remoteData` devuelve `application/json` (issue 2008 de Seelen UI). Comparte el límite de 120 llamadas por minuto y cuenta con los servidores MCP.

## Seguridad

- Los tokens no sirven en el resto de la API (solo en `/mcp/*` y `/widget/*`), y ni el servidor MCP ni los widgets aceptan la cookie de sesión.
- Sin permiso de escritura, las herramientas que cambian datos ni siquiera aparecen.
- Las herramientas usan los mismos controladores que la API: mismo filtrado por cuenta y mismas validaciones.
- Límite de 120 llamadas por minuto y cuenta.

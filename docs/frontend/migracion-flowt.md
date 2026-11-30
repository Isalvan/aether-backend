# Migrar el frontend de Flowt a la API de aether-backend

Documento de traspaso para la sesión que adapta el frontend de Flowt (React 19 + Vite, hoy sobre Firebase) a esta API. Resume lo que hace falta saber sin leer el backend. El contrato exacto de cada ruta está en la especificación OpenAPI; aquí está lo que la especificación no cuenta.

## Reglas de la migración

- **Firebase sigue siendo la fuente por defecto.** La app que el propietario usa a diario no puede romperse. Cambia el acceso a datos detrás de una interfaz con dos implementaciones (Firestore, la de hoy, y la API) y un interruptor, y migra pantalla a pantalla.
- **No modifiques el backend.** Si falta un campo o una ruta, apúntalo en una lista (pantalla, qué falta, por qué) y pásasela al propietario: el contrato se cambia en un solo sitio.
- **El dinero viaja en céntimos enteros** (`*_minor`). Convierte solo al mostrar y al leer lo que escribe el usuario. Nunca uses coma flotante para operar.

## Arrancar el backend

```bash
cd ../aether-backend
docker compose up -d
```

- API: `http://localhost:8000/api/v1`.
- OpenAPI (JSON): `http://localhost:8000/docs?api-docs.json`. Swagger UI: `http://localhost:8000/api/documentation`. Sirve para generar tipos o un cliente.
- Consola de pruebas del backend (para mirar datos y comparar): `http://localhost:8000/console`.
- Orígenes del frontend autorizados: `http://localhost:5173` y `http://127.0.0.1:5173` (el puerto por defecto de Vite). Si usas otro, hay que añadirlo en el `.env` del backend (`SANCTUM_STATEFUL_DOMAINS` y `CORS_ALLOWED_ORIGINS`).

Alternativa recomendada en desarrollo: un proxy de Vite (`server.proxy` con `/api` y `/sanctum` hacia `http://localhost:8000`). Así todo es del mismo origen y no hay CORS.

## Sesión: cookies, no tokens

El backend usa sesión de primera parte (Laravel Sanctum con cookies), no tokens de Firebase.

1. `GET /sanctum/csrf-cookie` al arrancar. Deja la cookie `XSRF-TOKEN`.
2. En toda petición que no sea `GET`, envía la cabecera `X-XSRF-TOKEN` con el valor de esa cookie (decodificado de URL). Sin ella, el backend responde **419**.
3. Todas las peticiones con `credentials: 'include'` (o `withCredentials` en axios) y `Accept: application/json`.
4. Inicio de sesión:
   - Con contraseña: `POST /api/v1/auth/login` con `{ email, password }`.
   - Con Google: navegar (no `fetch`) a `GET /api/v1/auth/google/redirect`. Al terminar, Google devuelve al backend y este redirige a la URL de `AETHER_GOOGLE_RETURN_URL` del `.env` del backend con `?google=...` (hoy apunta a la consola). El frontend puede pedir su propio retorno con `?return=<url>` si esa URL está en `AETHER_GOOGLE_RETURN_URLS` (por ejemplo `http://localhost:5173/`); así consola, Flowt y Zenith conviven. **No hay `signInWithPopup`**: es un flujo de redirección. En la app Android, que no puede abrir Google en el WebView, se envía el ID token de Credential Manager a `POST /api/v1/auth/google/id-token`; los avisos push se registran con `PUT /api/v1/account/push-devices`.
5. `GET /api/v1/auth/me` dice quién hay en sesión (401 si nadie). `POST /api/v1/auth/logout` la cierra.
6. Las cuentas son por invitación: el propietario ya tiene la suya. Flowt además exige que la aplicación esté **disponible para la cuenta (concedida, o abierta a todos) y activada**; si no, toda ruta de Flowt responde **403**. Se activa con `POST /api/v1/applications/flowt/activation`.

Comprobado desde el origen `http://localhost:5173` con CORS: cookie CSRF, inicio de sesión, lectura, escritura, y 419 sin token.

## Convenciones

- Respuestas `{"data": ...}`; listados paginados con `meta` (`current_page`, `last_page`, `per_page`, `total`). Excepciones: `login`, `me` y `register` devuelven `{"user": ...}` y la activación de aplicaciones `{"application": ...}`.
- Errores de validación: 422 con `message` y `errors` por campo (mensajes en español). Un recurso ajeno o inexistente: 404. Sin sesión: 401. Sin Flowt activado: 403.
- Fechas y horas en ISO 8601 UTC. Los filtros por día (`from`, `to`) se interpretan en la zona horaria de la cuenta (`GET/PUT /api/v1/account/preferences`).
- Identificadores UUID. Los de Firestore **no** existen aquí (salvo tras importar, guardados internamente): no uses ids de Firestore en URLs ni claves de la interfaz cuando el origen sea la API.

## Tiempo real

El frontend recibe por websocket un aviso mínimo cuando cambia un recurso que le pertenece y vuelve a pedir ese recurso por la API.

### Conexión con `laravel-echo` y `pusher-js`

La conexión se establece utilizando `laravel-echo` y `pusher-js`. En desarrollo local conecta al servicio Reverb en el puerto 6001 del equipo:

```javascript
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;

const echo = new Echo({
    broadcaster: 'reverb',
    key: 'aether-local-key',
    wsHost: 'localhost',
    wsPort: 6001,
    forceTLS: false,
    authEndpoint: 'http://localhost:8000/broadcasting/auth',
    auth: {
        headers: {
            'X-XSRF-TOKEN': decodeURIComponent(getXsrfCookie()),
        },
    },
});
```

- **Autenticación del canal**: `authEndpoint` apunta a `/broadcasting/auth` (o `http://localhost:8000/broadcasting/auth` si no se usa proxy). La petición de autorización debe enviar la cookie de sesión (con credenciales incluidas) y la cabecera `X-XSRF-TOKEN` con el valor de la cookie CSRF obtenida previamente en `/sanctum/csrf-cookie`.
- **Canal privado**: cada cuenta se suscribe a su propio canal privado `users.{id}` (donde `{id}` es el id de la cuenta autenticada devuelto por `/api/v1/auth/me`):
  ```javascript
  echo.private(`users.${user.id}`)
      .listen('.resource.changed', (event) => {
          // Tratar la invalidación
      });
  ```
- **Evento único `resource.changed`**: recibe una carga mínima con la estructura:
  ```json
  {
    "app": "flowt",
    "resource": "transactions",
    "action": "created",
    "ids": ["019273c5-9f5a-7b3b-8f2e-4b69d0c6491a"]
  }
  ```
  Nunca viajan importes, nombres ni conceptos en el evento: el frontend siempre vuelve a pedir el recurso por la API REST, que aplica los permisos correspondientes.

### Qué recurso invalidar por cada evento

Al recibir el evento `resource.changed`, el frontend invalida la caché local y vuelve a pedir los datos correspondientes por la API:

| Recurso (`resource`) | Acción en el frontend |
| --- | --- |
| `transactions` | Volver a pedir movimientos (`GET /api/v1/flowt/transactions`). Un cambio en un movimiento emite también `wallets` con acción `updated` (y `banks` con acción `updated` si tiene banco asignado), por lo que también se actualizarán carteras y bancos. |
| `wallets` | Volver a pedir carteras y saldos (`GET /api/v1/flowt/wallets`). |
| `banks` | Volver a pedir cuentas bancarias y saldo estimado (`GET /api/v1/flowt/banks`). |
| `subscriptions` | Volver a pedir suscripciones (`GET /api/v1/flowt/subscriptions`). |
| `categories` | Volver a pedir categorías (`GET /api/v1/flowt/categories`). |
| `settings` | Volver a pedir ajustes de la cuenta (`GET /api/v1/flowt/settings`). |
| `notifications` | Volver a pedir notificaciones de plataforma (`GET /api/v1/notifications`). |
| `*` (con `action: "imported"`) | Emitido en importaciones completas de Flowt (`{"app":"flowt","resource":"*","action":"imported","ids":[]}`): invalidar y recargar todos los recursos de Flowt (`wallets`, `transactions`, `banks`, `subscriptions`, `categories`, `settings`). |

### Funcionamiento sin conexión

El aviso por websocket es un extra: el frontend debe seguir funcionando sin él. Si la conexión se interrumpe o el servidor de websockets no está disponible, el cliente debe seguir volviendo a pedir los datos al recuperar el foco de la ventana (`focus`) y tras cada escritura propia. Las escrituras que modifican un recurso lo devuelven actualizado; los borrados (y establecer o quitar el PIN) responden 204 sin cuerpo.

## Cambios de comportamiento que el frontend tiene que asumir

| Hoy en Firestore | En la API |
|---|---|
| El saldo de cada hucha está guardado (`saldo_acumulado`) y el cliente lo actualiza | El saldo **se calcula** en el servidor (`balance_minor`); el cliente nunca lo escribe |
| Borrar un movimiento | **Se anula**: `POST /transactions/{id}/void`. Sigue en el listado como anulado (`status=voided`); por defecto el listado solo muestra los contabilizados |
| Editar importe, hucha o convertir gasto↔ingreso | `POST /transactions/{id}/correct` con el movimiento completo: anula el original y crea el nuevo en una sola operación |
| Editar concepto, categoría, notas, fecha, banco | `PATCH /transactions/{id}` (no toca saldos) |
| Una transferencia son dos documentos con `transfer_id` | **Un** movimiento `kind=transfer` con `from_wallet_id` y `to_wallet_id` |
| El cliente calcula el reparto de la nómina y escribe saldos | Ingreso sin cartera = reparto automático en el servidor (mismas reglas: fijas, extras, porcentajes, resto, deuda); o el cliente envía las carteras explícitas |
| Recalcular o revertir un reparto | Anular el ingreso (y, si se quiere, crearlo de nuevo) |
| "Ajuste para cuadrar con el banco" | `POST /wallets/{id}/reconcile` con `delta_minor` |
| Subsanar / saldar deuda entre huchas | `POST /wallets/{id}/top-up` y `POST /wallets/{id}/debt/settle`; la deuda se deriva de los movimientos (`debt` en la cartera) |
| Compensaciones (`compensaciones_destinos`, `compensado_por`) | `POST /transactions/{id}/compensations` y `DELETE /transactions/{id}/compensations/{other}` |
| Borrar o restaurar una hucha | `DELETE` solo si no tiene movimientos ni deuda entre carteras pendiente (si no, 409); si los tiene, archivar con `PATCH is_active=false` (y recuperar con `true`) |
| PIN con hash y sal en el cliente | El servidor guarda el hash: `PUT/DELETE /settings/pin` y `POST /settings/pin/verify`; 5 fallos bloquean 5 minutos (423). «Restablecer con Google»: navegar a `/api/v1/auth/google/redirect?intent=reauth&return=<url>`; al volver con `action=reauthenticated`, `DELETE /settings/pin` sin `current_pin` (vale 5 minutos, una vez) |
| Bancos en `bancos/{uid}/items` y saldo estimado en el cliente | `/banks`, ancla con `PUT /banks/{id}/anchor` y el saldo estimado lo da el servidor (`estimated_balance_minor`) |
| `stats/{uid}` (totales de ingresos y gastos) | No existe: el frontend ya recalcula sus estadísticas desde los movimientos; que lo siga haciendo |

## Qué endpoint usa cada pantalla

Todas las rutas cuelgan de `/api/v1/flowt`. Campos exactos en la especificación OpenAPI.

| Pantalla | Lee | Escribe |
|---|---|---|
| **Inicio / Dashboard** | `GET /wallets` (`balance_minor`, `debt`, `extra_allocation_minor`, `extra_allocation_months`, `top_up_target_minor`), `GET /transactions?per_page=10` (recientes), `GET /transactions?from=&to=&per_page=500` (ventana del gráfico, recorriendo páginas), `GET /subscriptions`, `GET /categories`, `GET /banks` | Movimientos (crear, `PATCH`, `correct`, `void`), compensaciones, carteras (`POST`, `PATCH`, `DELETE`, `PUT /wallets/order`), transferencias (`POST /transactions` con `kind=transfer`) |
| **Calendario** | `GET /transactions` por rango, `GET /subscriptions/upcoming?days=` | — |
| **Nómina** | `GET /transactions?kind=income`, `GET /wallets`, `GET /subscriptions`, `GET /settings` (inicio de periodo, horas) | Ingresos con reparto automático; `top-up` y `debt/settle` |
| **Ajustes: suscripciones** | `GET /subscriptions` (con totales en `meta`) | `POST`, `PATCH` (incluida baja programada con `cancel_effective_date`), `DELETE` |
| **Ajustes: bancos** | `GET /banks` (con estimado y resumen en `meta`), `GET /transactions?financial_account_id=none` (sin banco) | `POST/PATCH/DELETE /banks`, `PUT /banks/{id}/anchor`, asignar banco con `PATCH /transactions/{id}` (`financial_account_id`) |
| **Ajustes: categorías** | `GET /categories` | `POST`, `PATCH`, `DELETE /categories/{id}` |
| **Ajustes: preferencias y privacidad** | `GET /settings`, `GET /api/v1/account/preferences` | `PUT /settings`, PIN, `PUT /api/v1/account/preferences` (tema, idioma, zona) |
| **Ajustes: exportar** | `GET /transactions` paginado | — (sigue en el cliente) |

## Correos bancarios (Fase 7.5a)

Los correos bancarios y su bandeja de revisión ya están disponibles en la API bajo `/api/v1/flowt/mail` (conexión OAuth de Gmail en modo de solo lectura, ajustes y clave de Gemini por usuario, listado y detalle de correos, aprobación manual de movimientos, reintento y descarte, además de los recursos de tiempo real `mail_settings`, `mail_connection` y `bank_emails`). El funcionamiento completo y la puesta en marcha se detallan en [docs/flowt/correos-bancarios.md](../flowt/correos-bancarios.md) y el contrato de rutas en [docs/API.md](../API.md).

## Lo que todavía no está en la API (dejar en Firebase)

- **Conexiones** (`connectionsApi`) e **historial de revisión** (`/api/reviews/history`): son de otro servicio.
- **Modo demo**: es local y no depende de la API.

Esas pantallas siguen con su implementación actual hasta nueva orden.

## Datos

Para que las pantallas enseñen datos reales hace falta importar la exportación de Firebase en el backend: guía en [docs/flowt/importacion.md](../flowt/importacion.md) (primero en simulación). La importación es repetible: se puede volver a hacer cuando haya datos nuevos en Firebase.

## Orden sugerido

1. Capa de datos intercambiable (interfaz + implementación Firestore actual, sin cambiar comportamiento) y cliente HTTP con la sesión y el CSRF de arriba.
2. Inicio de sesión contra la API detrás del interruptor.
3. Lectura: carteras, movimientos, categorías, suscripciones, bancos.
4. Escrituras simples: categorías, suscripciones, ajustes, bancos.
5. Escrituras del libro: crear, corregir, anular, transferencias, compensaciones, deudas, cuadrar saldo.
6. Comparar cifras con la app en Firebase sobre los mismos datos importados antes de cambiar el interruptor por defecto.

# Servidores MCP

Flowt y Zenith tienen cada uno un servidor MCP para que un asistente (Claude Code, Claude Desktop u otro cliente MCP) consulte y, si se permite, cambie los datos de la cuenta. Decisión y límites en [ADR-0016](decisions/0016-servidores-mcp.md).

| Aplicación | URL | Herramientas |
| --- | --- | --- |
| Flowt | `http://localhost:8000/mcp/flowt` | Las 46 herramientas del Worker MCP de Flowt, con su contrato exacto: movimientos, huchas, suscripciones, categorías, Renta, correos pendientes e historial, y revisión programada |
| Zenith | `http://localhost:8000/mcp/zenith` | Ajustes, plan semanal y plantillas, entrenamientos (empezar, editar, terminar, cancelar), cardio, rutinas, ejercicios propios, marcas, racha, cumplimiento semanal y peso |

Las herramientas reutilizan los controladores de la API. En Zenith una herramienta puede fijar argumentos, marcarse como de lectura aunque el endpoint sea `POST` o adaptar los argumentos antes de llamar a la API (el plan semanal se envía como listas de 7 días y se convierte en el objeto con claves 0 a 6 que espera el endpoint).

Los cambios hechos por MCP llegan en directo a la aplicación abierta, como con Firestore: Flowt avisa desde sus acciones y, en Zenith, cada herramienta de escritura que termina bien emite `resource.changed` con recurso `*` (las lecturas y los errores no avisan).

## Flowt: el contrato del Worker

`/mcp/flowt` publica exactamente el contrato del Worker antiguo (`flowt/mcp-worker`): las mismas 46 herramientas, con el mismo nombre, descripción, `inputSchema` (argumentos en español, importes en euros, `additionalProperties: false`), anotaciones e instrucciones del servidor. Los contratos están copiados tal cual en `resources/mcp/flowt-worker-tools.json`; si el Worker cambia, se vuelve a copiar ese fichero.

Cada herramienta (`Platform\Mcp\Worker\FlowtWorkerTools`) traduce sus argumentos a una o varias llamadas a la API (`Platform\Mcp\Tools\InternalApi`, que usa el mismo controlador, validación y filtrado por propietario que el frontend) y devuelve la respuesta con la forma del Worker (`Platform\Mcp\Worker\FlowtShapes`, el equivalente de `mappers.ts` del frontend): `importe` en euros, `tipo` gasto/ingreso/traspaso con las dos patas `:out`/`:in`, `categoria` con el código de sistema, huchas y suscripciones con sus campos en español. Repetir una escritura con el mismo `operation_id` devuelve el mismo resultado sin volver a aplicarla durante 7 días.

Diferencias de fondo que no cambian el contrato: `delete_movement` anula el movimiento (desaparece de las listas, como antes), `convert_movement` lo corrige con uno nuevo y `get_movement_context` solo existe para movimientos con revisión programada, como en el Worker. Los rechazos de la revisión llevan el mensaje de la API (`version_conflict`, `configuration_conflict`, `operation_conflict`, `manual_field`, `review_closed`, `revert_conflict`).

## Zenith frente al Worker

Equivalencias con el MCP del Worker de Zenith: get_user_profile es get_settings, get_weekly_plan es get_plan, get_routines es list_routines, get_exercise_catalog es list_exercises, get_fitness_history es list_workouts, get_weight_history es list_body_weight, get_streak_protections es list_streak_protections, get_muscle_volume es get_stats_summary (por músculo y por semana), find_sets es exercise_history, create_custom_exercise/update_custom_exercise/delete_custom_exercise son create_exercise/update_exercise/delete_exercise, save_weekly_template/apply_weekly_template/delete_weekly_template son create_plan_template/apply_plan_template/delete_plan_template, y delete_routine y delete_workout se llaman igual. El prompt `disenar_mesociclo` existe con los nombres del backend.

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

## Seguridad

- Los tokens no sirven en el resto de la API, y el servidor MCP no acepta la cookie de sesión.
- Sin permiso de escritura, las herramientas que cambian datos ni siquiera aparecen.
- Las herramientas usan los mismos controladores que la API: mismo filtrado por cuenta y mismas validaciones.
- Límite de 120 llamadas por minuto y cuenta.

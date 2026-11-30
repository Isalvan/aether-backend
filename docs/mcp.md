# Servidores MCP

Flowt y Zenith tienen cada uno un servidor MCP para que un asistente (Claude Code, Claude Desktop u otro cliente MCP) consulte y, si se permite, cambie los datos de la cuenta. Decisión y límites en [ADR-0016](decisions/0016-servidores-mcp.md).

| Aplicación | URL | Herramientas |
| --- | --- | --- |
| Flowt | `http://localhost:8000/mcp/flowt` | Carteras (traspasos, préstamos, subsanar y saldar deuda, cerrar y recuperar, retirada de efectivo), categorías, movimientos y resumen histórico, compensaciones y avisos descartados, bancos y saldo estimado, tickets y reparto, suscripciones (con baja programada), Renta, ajustes, correos del banco y revisión asistida |
| Zenith | `http://localhost:8000/mcp/zenith` | Ajustes, plan semanal y plantillas, entrenamientos (empezar, editar, terminar, cancelar), cardio, rutinas, ejercicios propios, marcas, racha, cumplimiento semanal y peso |

Las herramientas reutilizan los controladores de la API. Una herramienta puede fijar argumentos (por ejemplo `transfer_between_wallets` envía siempre `kind = transfer`), marcarse como de lectura aunque el endpoint sea `POST` (`split_receipt` solo calcula) o adaptar los argumentos antes de llamar a la API (el plan semanal se envía como listas de 7 días y se convierte en el objeto con claves 0 a 6 que espera el endpoint).

Los cambios hechos por MCP llegan en directo a la aplicación abierta, como con Firestore: Flowt avisa desde sus acciones y, en Zenith, cada herramienta de escritura que termina bien emite `resource.changed` con recurso `*` (las lecturas y los errores no avisan).

## Revisión asistida de Flowt

Las mismas herramientas que la revisión programada del Worker de Flowt, con nombres del backend:

| Worker | Backend |
| --- | --- |
| list_pending_reviews | list_pending_reviews |
| get_movement_context | get_review_context |
| get_finance_configuration | get_review_configuration |
| search_related_movements | search_related_transactions |
| preview_review / apply_review | preview_review / apply_review (`proposal` con `category_id`, `new_subscription.amount_minor` y `evidence_transaction_ids`) |
| get_review_history / revert_review | get_review_history / revert_review |
| record_question / resolve_question / list_review_questions | record_review_question / resolve_review_question / list_review_questions |
| defer_review | defer_review |
| update_movement | edit_transaction |
| set_category_hucha | set_category_wallet |

Otras equivalencias: delete_movement es void_transaction (los movimientos se anulan), convert_movement es correct_transaction, archive_hucha es close_wallet, cover_hucha_shortfall es top_up_wallet, revert_hucha_debt es settle_wallet_debt y create_cash_withdrawal es withdraw_cash.

Los rechazos de la revisión llevan `reason`: `version_conflict`, `configuration_conflict`, `operation_conflict`, `manual_field`, `review_closed` y `revert_conflict` responden 409; una propuesta inválida, 422.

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

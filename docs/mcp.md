# Servidores MCP

Flowt y Zenith tienen cada uno un servidor MCP para que un asistente (Claude Code, Claude Desktop u otro cliente MCP) consulte y, si se permite, cambie los datos de la cuenta. Decisión y límites en [ADR-0016](decisions/0016-servidores-mcp.md).

| Aplicación | URL | Herramientas |
| --- | --- | --- |
| Flowt | `http://localhost:8000/mcp/flowt` | Carteras, categorías, movimientos, compensaciones, suscripciones y correos del banco |
| Zenith | `http://localhost:8000/mcp/zenith` | Ajustes, plan, entrenamientos, rutinas, ejercicios, marcas, racha, cumplimiento semanal y peso |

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

## Seguridad

- Los tokens no sirven en el resto de la API, y el servidor MCP no acepta la cookie de sesión.
- Sin permiso de escritura, las herramientas que cambian datos ni siquiera aparecen.
- Las herramientas usan los mismos controladores que la API: mismo filtrado por cuenta y mismas validaciones.
- Límite de 120 llamadas por minuto y cuenta.

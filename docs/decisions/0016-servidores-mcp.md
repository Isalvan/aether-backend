# ADR-0016: Servidores MCP de Flowt y Zenith sobre la API existente, con tokens personales por aplicación

- **Estado**: Aceptado
- **Fecha**: 2026-11-28
- **Contexto**:
  Las aplicaciones actuales tienen cada una su servidor MCP para que un asistente consulte y gestione los datos: Flowt con OAuth propio en un Worker (`mcp-worker`) y ZenithFit con tokens personales de hasta 90 días (`mcp_tokens`). El plan pedía servidores MCP en el backend como entrega propia tras la 7.5. El backend se ejecuta de momento en el equipo del propietario, sin dominio público, así que solo pueden conectarse clientes locales (Claude Code, Claude Desktop u otros que admitan cabeceras), no conectores de claude.ai.

## Opciones consideradas

1. **Reescribir cada herramienta sobre las acciones de dominio**: control fino de cada salida, pero duplica validación, filtrado por propietario y formato de respuesta de casi 50 endpoints, y puede divergir de la API del frontend.
2. **Herramientas que reutilizan los controladores de la API**: cada herramienta construye una petición interna con el usuario del token y llama al mismo controlador y método que la ruta. Misma validación, mismos errores y mismo aislamiento entre cuentas. El coste es que la salida es la de la API, no un resumen pensado para el asistente.
3. **OAuth 2.1 (Passport) desde el principio**: necesario para conectores remotos de claude.ai, pero exige una URL pública y un servidor de autorización que hoy no aportan nada en local.

## Decisión

Se adopta la **opción 2** con **tokens personales de Sanctum**, y OAuth queda para cuando haya VPS.

1. Paquete `laravel/mcp` (fijado en 1.1.2). Rutas `POST /mcp/flowt` y `POST /mcp/zenith` (`routes/ai.php`), transporte HTTP en streaming.
2. `Platform\Mcp\Tools\ApiTool` define cada herramienta como controlador y método, argumentos y parámetros de ruta. Los parámetros de ruta se validan con el mismo formato que la ruta (UUID o fecha). Los errores de validación y los 4xx vuelven como resultado de error con el mensaje de la API.
3. **Tokens**: un token por aplicación (`flowt:read` y opcionalmente `flowt:write`, igual para Zenith), con caducidad obligatoria de 1 a 90 días y como mucho 10 vigentes por cuenta. Se crean desde la cuenta (`/api/v1/account/mcp-tokens`, con sesión) o con `aether:mcp:token`. Solo se guarda el hash, y la creación y la revocación quedan auditadas.
4. **Aislamiento**: los tokens solo se leen en rutas `mcp/*` (`Sanctum::getAccessTokenFromRequestUsing`), así que no abren el resto de la API. El servidor MCP no acepta la cookie de sesión. `EnsureMcpAccess` exige un token de la aplicación, una cuenta activa y la aplicación disponible y activada.
5. Las herramientas de escritura solo aparecen en `tools/list` para tokens con escritura y vuelven a comprobarse al ejecutarse.
6. Deshabilitar o eliminar la cuenta, cambiar la contraseña o restablecerla revoca todos sus tokens.
7. La tabla de Sanctum se creó con `tokenable_id` entero; como nunca se había emitido un token, se recrea con UUID (la migración se aborta si hubiera filas).

## Consecuencias

- Las herramientas se mantienen solas: un cambio en un endpoint cambia igual su herramienta. Una herramienta nueva es una entrada en `FlowtServer::tools()` o `ZenithServer::tools()`.
- No hay herramientas para el PIN, la conexión de Gmail ni los borrados de carteras, categorías, rutinas o entrenamientos. Son operaciones sensibles o irreversibles que siguen solo en la aplicación.
- Las herramientas compuestas del MCP antiguo de Flowt (resumen de movimientos, revisión asistida, huchas con deuda...) no tienen equivalente directo. El asistente puede construirlas con las de consulta.
- Cuando haya VPS: OAuth para conectores remotos.

**Actualización (2026-11-30)**: para que Flowt y Zenith funcionen exactamente igual que con los Workers, se añade OAuth 2.1 propio (registro dinámico, PKCE, renovación rotatoria) sin Passport. Los tokens de acceso son tokens personales de Sanctum con nombre `oauth:{app}:{conexión}`. Solo sirve para conectores remotos cuando haya URL pública. Ver [mcp.md](../mcp.md).

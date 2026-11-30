<?php

namespace Platform\Mcp\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use OpenApi\Attributes as OA;
use Platform\Applications\ApplicationAccess;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Mcp\McpScopes;
use Platform\Mcp\OAuth\AuthorizationServer;
use Platform\Mcp\OAuth\OAuthError;

#[OA\Schema(schema: 'McpConnection', type: 'object', properties: [
    new OA\Property(property: 'id', type: 'string'),
    new OA\Property(property: 'application', type: 'string', enum: ['flowt', 'zenith']),
    new OA\Property(property: 'client_name', type: 'string'),
    new OA\Property(property: 'scopes', type: 'array', items: new OA\Items(type: 'string')),
    new OA\Property(property: 'write', type: 'boolean'),
    new OA\Property(property: 'redirect_host', type: 'string', nullable: true),
    new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    new OA\Property(property: 'last_used_at', type: 'string', format: 'date-time', nullable: true),
])]
class McpConnectionController
{
    public function __construct(private AuthorizationServer $server) {}

    #[OA\Post(path: '/api/v1/account/mcp-oauth/preview', operationId: 'accountMcpOAuthPreview', tags: ['Cuenta'], summary: 'Describir una petición de autorización OAuth de un cliente MCP', description: 'La pantalla de consentimiento envía tal cual los parámetros que recibió de /oauth/authorize.', security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['params'], properties: [new OA\Property(property: 'params', type: 'object')])), responses: [
        new OA\Response(response: 200, description: 'Aplicación, cliente, permisos pedidos y destino', content: new OA\JsonContent(type: 'object', properties: [new OA\Property(property: 'data', type: 'object', properties: [
            new OA\Property(property: 'application', type: 'string'), new OA\Property(property: 'client_name', type: 'string'),
            new OA\Property(property: 'scopes', type: 'array', items: new OA\Items(type: 'string')), new OA\Property(property: 'redirect_host', type: 'string'), new OA\Property(property: 'local', type: 'boolean'),
        ])])),
        new OA\Response(response: 400, description: 'Petición no válida (error OAuth; redirect_to si debe volver al cliente)'),
        new OA\Response(response: 401, description: 'Sin sesión válida'),
    ])]
    public function preview(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => $this->server->describe($request->input('params'))]);
        } catch (OAuthError $error) {
            return $this->error($error);
        }
    }

    #[OA\Post(path: '/api/v1/account/mcp-oauth/decision', operationId: 'accountMcpOAuthDecision', tags: ['Cuenta'], summary: 'Aprobar o rechazar la conexión de un cliente MCP', description: 'Sin write la conexión solo permite consultar.', security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['params', 'approve'], properties: [
        new OA\Property(property: 'params', type: 'object'), new OA\Property(property: 'approve', type: 'boolean'), new OA\Property(property: 'write', type: 'boolean', default: false),
    ])), responses: [
        new OA\Response(response: 200, description: 'URL a la que volver', content: new OA\JsonContent(type: 'object', properties: [new OA\Property(property: 'data', type: 'object', properties: [new OA\Property(property: 'redirect_to', type: 'string')])])),
        new OA\Response(response: 400, description: 'Petición no válida'),
        new OA\Response(response: 401, description: 'Sin sesión válida'),
        new OA\Response(response: 403, description: 'Sin acceso a la aplicación'),
        new OA\Response(response: 422, description: 'Datos no válidos'),
    ])]
    public function decision(Request $request, ApplicationAccess $access, RecordAuditEntry $audit): JsonResponse
    {
        $data = $request->validate(['params' => ['required', 'array'], 'approve' => ['required', 'boolean'], 'write' => ['sometimes', 'boolean']]);
        /** @var User $user */
        $user = $request->user();
        try {
            $application = $this->server->describe($data['params'])['application'];
            if ((bool) $data['approve']) {
                $catalog = $access->catalogFor($user)->where('key', $application)->first();
                if ($catalog === null || ! $access->hasAccess($user, $catalog)) {
                    return response()->json(['message' => 'No tienes acceso a esta aplicación.'], 403);
                }
            }
            $redirect = DB::transaction(function () use ($user, $data, $application, $audit, $request): string {
                $redirect = $this->server->decide($user, $data['params'], (bool) $data['approve'], (bool) ($data['write'] ?? false));
                if ((bool) $data['approve']) {
                    $audit->execute('platform.mcp_oauth.approved', $user, $user, ['application' => $application, 'write' => (bool) ($data['write'] ?? false)], ipAddress: $request->ip());
                }

                return $redirect;
            });
        } catch (OAuthError $error) {
            return $this->error($error);
        }

        return response()->json(['data' => ['redirect_to' => $redirect]]);
    }

    #[OA\Get(path: '/api/v1/account/mcp-connections', operationId: 'accountMcpConnectionIndex', tags: ['Cuenta'], summary: 'Listar las aplicaciones conectadas por OAuth a los servidores MCP', security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'application', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['flowt', 'zenith']))], responses: [
        new OA\Response(response: 200, description: 'Conexiones y URL de cada servidor', content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/McpConnection')),
            new OA\Property(property: 'mcp_urls', type: 'object', properties: [new OA\Property(property: 'flowt', type: 'string'), new OA\Property(property: 'zenith', type: 'string')]),
        ])),
        new OA\Response(response: 401, description: 'Sin sesión válida'),
        new OA\Response(response: 422, description: 'Aplicación no válida'),
    ])]
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['application' => ['sometimes', 'string', 'in:'.implode(',', McpScopes::APPLICATIONS)]]);
        /** @var User $user */
        $user = $request->user();
        $urls = [];
        foreach (McpScopes::APPLICATIONS as $application) {
            $urls[$application] = $this->server->resource($application);
        }

        return response()->json(['data' => $this->server->connections($user, $data['application'] ?? null), 'mcp_urls' => $urls]);
    }

    #[OA\Delete(path: '/api/v1/account/mcp-connections/{connection}', operationId: 'accountMcpConnectionDestroy', tags: ['Cuenta'], summary: 'Desconectar una aplicación conectada por OAuth', description: 'Revoca sus tokens de acceso y de renovación.', security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'connection', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [
        new OA\Response(response: 204, description: 'Desconectada'),
        new OA\Response(response: 401, description: 'Sin sesión válida'),
        new OA\Response(response: 404, description: 'No existe o no es propia'),
    ])]
    public function destroy(Request $request, string $connection, RecordAuditEntry $audit): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();
        $disconnected = DB::transaction(function () use ($user, $connection, $audit, $request): bool {
            if (! $this->server->disconnect($user, $connection)) {
                return false;
            }
            $audit->execute('platform.mcp_oauth.revoked', $user, $user, ['connection_id' => $connection], ipAddress: $request->ip());

            return true;
        });

        return $disconnected ? response()->noContent() : response()->json(['message' => 'La conexión no existe.'], 404);
    }

    private function error(OAuthError $error): JsonResponse
    {
        return response()->json([...$error->payload(), 'message' => $error->getMessage(), 'redirect_to' => $error->redirect], 400);
    }
}

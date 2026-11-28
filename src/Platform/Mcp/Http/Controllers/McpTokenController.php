<?php

namespace Platform\Mcp\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Sanctum\PersonalAccessToken;
use OpenApi\Attributes as OA;
use Platform\Applications\ApplicationAccess;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Mcp\Actions\IssueMcpToken;
use Platform\Mcp\McpScopes;

#[OA\Schema(schema: 'McpToken', type: 'object', properties: [
    new OA\Property(property: 'id', type: 'string'),
    new OA\Property(property: 'name', type: 'string'),
    new OA\Property(property: 'application', type: 'string', enum: ['flowt', 'zenith']),
    new OA\Property(property: 'write', type: 'boolean'),
    new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'last_used_at', type: 'string', format: 'date-time', nullable: true),
])]
class McpTokenController
{
    #[OA\Get(path: '/api/v1/account/mcp-tokens', operationId: 'accountMcpTokenIndex', tags: ['Cuenta'], summary: 'Listar los tokens MCP vigentes de la cuenta', security: [['sessionCookie' => []]], responses: [
        new OA\Response(response: 200, description: 'Tokens vigentes, sin su valor', content: new OA\JsonContent(type: 'object', properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/McpToken'))])),
        new OA\Response(response: 401, description: 'Sin sesión válida'),
    ])]
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tokens = $user->tokens()->where('name', 'like', IssueMcpToken::PREFIX.'%')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('created_at')->get();

        return response()->json(['data' => $tokens->map(fn (PersonalAccessToken $token): array => $this->payload($token))->values()->all()]);
    }

    #[OA\Post(path: '/api/v1/account/mcp-tokens', operationId: 'accountMcpTokenStore', tags: ['Cuenta'], summary: 'Crear un token MCP para Flowt o Zenith', description: 'El valor del token solo se devuelve en esta respuesta. Caduca en 90 días como máximo; sin write solo permite consultar.', security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['application', 'name'], properties: [
        new OA\Property(property: 'application', type: 'string', enum: ['flowt', 'zenith']),
        new OA\Property(property: 'name', type: 'string', maxLength: 80),
        new OA\Property(property: 'write', type: 'boolean', default: false),
        new OA\Property(property: 'expires_in_days', type: 'integer', minimum: 1, maximum: 90, default: 90),
    ])), responses: [
        new OA\Response(response: 201, description: 'Token creado', content: new OA\JsonContent(type: 'object', properties: [new OA\Property(property: 'data', allOf: [new OA\Schema(ref: '#/components/schemas/McpToken'), new OA\Schema(properties: [new OA\Property(property: 'token', type: 'string')])])])),
        new OA\Response(response: 401, description: 'Sin sesión válida'),
        new OA\Response(response: 403, description: 'Sin acceso a la aplicación'),
        new OA\Response(response: 422, description: 'Datos no válidos o demasiados tokens'),
    ])]
    public function store(Request $request, IssueMcpToken $issue, ApplicationAccess $access): JsonResponse
    {
        $data = $request->validate([
            'application' => ['required', 'string', 'in:'.implode(',', McpScopes::APPLICATIONS)],
            'name' => ['required', 'string', 'max:80'],
            'write' => ['sometimes', 'boolean'],
            'expires_in_days' => ['sometimes', 'integer', 'min:1', 'max:'.IssueMcpToken::MAX_DAYS],
        ], [
            'application.in' => 'La aplicación debe ser flowt o zenith.',
            'name.required' => 'El nombre es obligatorio.',
            'name.max' => 'El nombre no puede superar los 80 caracteres.',
            'expires_in_days.max' => 'La caducidad no puede superar los '.IssueMcpToken::MAX_DAYS.' días.',
        ]);
        /** @var User $user */
        $user = $request->user();
        $application = $access->catalogFor($user)->where('key', $data['application'])->first();
        if ($application === null || ! $access->hasAccess($user, $application)) {
            return response()->json(['message' => 'No tienes acceso a esta aplicación.'], 403);
        }
        try {
            $token = $issue->execute($user, $data['application'], $data['name'], (bool) ($data['write'] ?? false), (int) ($data['expires_in_days'] ?? IssueMcpToken::MAX_DAYS), $request->ip());
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'errors' => ['name' => [$exception->getMessage()]]], 422);
        }

        return response()->json(['data' => [...$this->payload($token->accessToken), 'token' => $token->plainTextToken]], 201);
    }

    #[OA\Delete(path: '/api/v1/account/mcp-tokens/{token}', operationId: 'accountMcpTokenDestroy', tags: ['Cuenta'], summary: 'Revocar un token MCP propio', security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'token', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [
        new OA\Response(response: 204, description: 'Token revocado'),
        new OA\Response(response: 401, description: 'Sin sesión válida'),
        new OA\Response(response: 404, description: 'No existe o no es propio'),
    ])]
    public function destroy(Request $request, string $token, RecordAuditEntry $audit): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();
        $model = ctype_digit($token) ? $user->tokens()->where('name', 'like', IssueMcpToken::PREFIX.'%')->whereKey((int) $token)->first() : null;
        if ($model === null) {
            return response()->json(['message' => 'El token no existe.'], 404);
        }
        DB::transaction(function () use ($model, $user, $audit, $request): void {
            $audit->execute('platform.mcp_token.revoked', $user, $user, ['credential_id' => $model->getKey()], ipAddress: $request->ip());
            $model->delete();
        });

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function payload(PersonalAccessToken $token): array
    {
        [, $application, $name] = array_pad(explode(':', $token->name, 3), 3, '');

        return ['id' => (string) $token->getKey(), 'name' => $name, 'application' => $application,
            'write' => in_array(McpScopes::write($application), $token->abilities ?? [], true),
            'created_at' => $token->created_at?->toISOString(), 'expires_at' => $token->expires_at?->toISOString(),
            'last_used_at' => $token->last_used_at?->toISOString()];
    }
}

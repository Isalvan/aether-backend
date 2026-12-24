<?php

namespace Platform\Identity\Http\Controllers\Admin;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use OpenApi\Attributes as OA;
use Platform\Applications\Models\Application;
use Platform\Identity\Actions\CreateInvitation;
use Platform\Identity\Actions\RevokeInvitation;
use Platform\Identity\Models\Invitation;
use Platform\Identity\Models\User;
use Platform\System\Http\Pagination;
use Symfony\Component\HttpFoundation\Response;

#[OA\Tag(name: 'Admin · Invitaciones', description: 'Administración de invitaciones de acceso')]
class InvitationController
{
    #[OA\Get(
        path: '/api/v1/admin/invitations',
        operationId: 'adminInvitationIndex',
        summary: 'Listar invitaciones',
        description: 'Estado derivado con precedencia accepted > revoked > expired > pending. La caducidad incluye el instante expires_at.',
        security: [['sessionCookie' => []]],
        tags: ['Admin · Invitaciones'],
        parameters: [
            new OA\Parameter(name: 'state', in: 'query', description: 'Estado derivado', schema: new OA\Schema(type: 'string', enum: ['pending', 'accepted', 'revoked', 'expired'])),
            new OA\Parameter(name: 'search', in: 'query', description: 'Subcadena literal del correo, sin distinguir mayúsculas', schema: new OA\Schema(type: 'string', maxLength: 255)),
            new OA\Parameter(name: 'per_page', in: 'query', description: 'Resultados por página', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25)),
            new OA\Parameter(name: 'page', in: 'query', description: 'Página solicitada', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Listado paginado', content: new OA\JsonContent(ref: '#/components/schemas/AdminInvitationListResponse')),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Permiso de administración requerido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Filtros no válidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'state' => ['sometimes', 'string', 'in:pending,accepted,revoked,expired'],
            'search' => ['sometimes', 'string', 'max:255'],
            'per_page' => Pagination::perPageRules(),
            'page' => ['sometimes', 'integer', 'min:1'],
        ], [
            'string' => 'El campo :attribute debe ser un texto.',
            'in' => 'El estado seleccionado no es válido.',
            'integer' => 'El campo :attribute debe ser un número entero.',
            'min' => 'El campo :attribute debe ser al menos :min.',
            'max' => 'El campo :attribute no puede superar :max.',
        ]);
        $now = now();
        $query = Invitation::query();

        if (isset($data['search'])) {
            $query->whereRaw('strpos(LOWER(email), ?) > 0', [strtolower($data['search'])]);
        }

        if (isset($data['state'])) {
            if ($data['state'] === 'accepted') {
                $query->whereNotNull('accepted_at');
            } else {
                $query->whereNull('accepted_at');
                if ($data['state'] === 'revoked') {
                    $query->whereNotNull('revoked_at');
                } else {
                    $query->whereNull('revoked_at')->where('expires_at', $data['state'] === 'expired' ? '<=' : '>', $now);
                }
            }
        }

        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(Pagination::perPage($request));

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (Invitation $invitation) => $this->payload($invitation, $now))->all(),
            'meta' => Pagination::meta($paginator),
        ]);
    }

    #[OA\Post(
        path: '/api/v1/admin/invitations',
        operationId: 'adminInvitationStore',
        summary: 'Crear una invitación',
        description: 'Devuelve el token en claro una sola vez y revoca las invitaciones anteriores sin consumir para ese correo.',
        security: [['sessionCookie' => []]],
        tags: ['Admin · Invitaciones'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AdminInvitationCreateRequest')),
        responses: [
            new OA\Response(response: 201, description: 'Invitación creada', content: new OA\JsonContent(ref: '#/components/schemas/AdminInvitationCreateResponse')),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Permiso de administración requerido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 409, description: 'Cuenta existente o creación concurrente', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Datos no válidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ]
    )]
    public function store(Request $request, CreateInvitation $createInvitation): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'expires_in_days' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'applications' => ['sometimes', 'array', 'max:20'],
            'applications.*' => ['string', 'distinct', 'exists:applications,key'],
        ], [
            'required' => 'El correo electrónico es obligatorio.',
            'email' => 'El correo electrónico no es válido.',
            'integer' => 'Los días de validez deben ser un número entero.',
            'min' => 'Los días de validez deben ser al menos :min.',
            'max' => 'El campo :attribute no puede superar :max.',
            'array' => 'Las aplicaciones deben enviarse como una lista.',
            'applications.*.string' => 'Cada aplicación debe ser su clave.',
            'applications.*.distinct' => 'Hay aplicaciones repetidas.',
            'applications.*.exists' => 'La aplicación :input no existe.',
        ]);
        $email = strtolower(trim($data['email']));

        if (User::whereRaw('LOWER(TRIM(email)) = ?', [$email])->exists()) {
            return response()->json(['message' => 'Ya existe una cuenta con ese correo electrónico.'], 409);
        }

        /** @var User $actor */
        $actor = $request->user();

        try {
            $applicationIds = Application::whereIn('key', $data['applications'] ?? [])->pluck('id')->all();
            $result = $createInvitation->execute($email, $actor->id, $data['expires_in_days'] ?? null, $actor, $request->ip(), $applicationIds);
        } catch (UniqueConstraintViolationException $exception) {
            if (! str_contains($exception->getMessage(), 'invitations_pending_email_unique')) {
                throw $exception;
            }

            return response()->json(['message' => 'Se ha creado otra invitación para ese correo. Vuelve a intentarlo.'], 409);
        }

        return response()->json(['invitation' => $this->payload($result['invitation'], now()), 'token' => $result['token']], 201);
    }

    #[OA\Delete(
        path: '/api/v1/admin/invitations/{invitation}',
        operationId: 'adminInvitationDestroy',
        summary: 'Revocar una invitación',
        description: 'Idempotente para invitaciones revocadas o caducadas. Una invitación aceptada no puede revocarse.',
        security: [['sessionCookie' => []]],
        tags: ['Admin · Invitaciones'],
        parameters: [new OA\Parameter(name: 'invitation', in: 'path', required: true, description: 'Identificador de la invitación', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 204, description: 'Invitación revocada o ya inactiva'),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Permiso de administración requerido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Invitación inexistente', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 409, description: 'Invitación aceptada', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function destroy(Request $request, string $invitation, RevokeInvitation $revokeInvitation): Response
    {
        abort_unless(Str::isUuid($invitation), 404, 'Invitación no encontrada.');
        $model = Invitation::find($invitation);
        if ($model === null) {
            abort(404, 'Invitación no encontrada.');
        }

        /** @var User $actor */
        $actor = $request->user();

        try {
            $revokeInvitation->execute($model, $actor, $request->ip());
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function payload(Invitation $invitation, Carbon $now): array
    {
        $state = $invitation->isAccepted() ? 'accepted' : ($invitation->isRevoked() ? 'revoked' : ($invitation->expires_at->lte($now) ? 'expired' : 'pending'));

        return [
            'id' => $invitation->id,
            'email' => $invitation->email,
            'state' => $state,
            'invited_by_user_id' => $invitation->invited_by_user_id,
            'accepted_by_user_id' => $invitation->accepted_by_user_id,
            'expires_at' => $invitation->expires_at->toISOString(),
            'accepted_at' => $invitation->accepted_at?->toISOString(),
            'revoked_at' => $invitation->revoked_at?->toISOString(),
            'created_at' => $invitation->created_at->toISOString(),
            'applications' => $invitation->application_ids === [] ? [] : Application::whereIn('id', $invitation->application_ids)->orderBy('key')->pluck('key')->all(),
        ];
    }
}

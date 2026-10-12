<?php

namespace Platform\Audit\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;
use Platform\Audit\Models\AuditEntry;
use Platform\System\Http\Pagination;

#[OA\Tag(name: 'Admin · Auditoría', description: 'Consulta de solo lectura del registro de auditoría')]
class AuditEntryController
{
    #[OA\Get(
        path: '/api/v1/admin/audit',
        operationId: 'auditEntryIndex',
        summary: 'Consultar el registro de auditoría',
        description: 'Orden descendente por fecha y UUID. Consultar no genera entradas de auditoría.',
        security: [['sessionCookie' => []]],
        tags: ['Admin · Auditoría'],
        parameters: [
            new OA\Parameter(name: 'action', in: 'query', description: 'Acción exacta o prefijo terminado en punto, por ejemplo identity.user.', schema: new OA\Schema(type: 'string', maxLength: 255)),
            new OA\Parameter(name: 'actor_user_id', in: 'query', description: 'UUID del actor', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'actor_type', in: 'query', description: 'Tipo de actor', schema: new OA\Schema(type: 'string', enum: ['user', 'system'])),
            new OA\Parameter(name: 'target_type', in: 'query', description: 'Tipo polimórfico del objetivo', schema: new OA\Schema(type: 'string', maxLength: 255)),
            new OA\Parameter(name: 'target_id', in: 'query', description: 'UUID del objetivo', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'result', in: 'query', description: 'Resultado', schema: new OA\Schema(type: 'string', enum: ['success', 'failure'])),
            new OA\Parameter(name: 'from', in: 'query', description: 'Inicio inclusivo ISO 8601 con zona horaria', schema: new OA\Schema(type: 'string', format: 'date-time')),
            new OA\Parameter(name: 'to', in: 'query', description: 'Fin inclusivo ISO 8601 con zona horaria, igual o posterior a from', schema: new OA\Schema(type: 'string', format: 'date-time')),
            new OA\Parameter(name: 'per_page', in: 'query', description: 'Resultados por página', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25)),
            new OA\Parameter(name: 'page', in: 'query', description: 'Página solicitada', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Listado paginado', content: new OA\JsonContent(ref: '#/components/schemas/AuditEntryListResponse')),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Permiso de administración requerido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Filtros no válidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $dateRules = ['sometimes', 'string', 'date', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/'];
        $data = $request->validate([
            'action' => ['sometimes', 'string', 'max:255'],
            'actor_user_id' => ['sometimes', 'uuid'],
            'actor_type' => ['sometimes', 'in:user,system'],
            'target_type' => ['sometimes', 'string', 'max:255'],
            'target_id' => ['sometimes', 'uuid'],
            'result' => ['sometimes', 'in:success,failure'],
            'from' => $dateRules,
            'to' => $request->has('from') ? [...$dateRules, 'after_or_equal:from'] : $dateRules,
            'per_page' => Pagination::perPageRules(),
            'page' => ['sometimes', 'integer', 'min:1'],
        ], [
            'string' => 'El campo :attribute debe ser un texto.',
            'uuid' => 'El campo :attribute debe ser un UUID válido.',
            'in' => 'El valor seleccionado para :attribute no es válido.',
            'date' => 'El campo :attribute debe ser una fecha válida.',
            'regex' => 'El campo :attribute debe ser una fecha ISO 8601 con zona horaria.',
            'after_or_equal' => 'La fecha final debe ser igual o posterior a la inicial.',
            'integer' => 'El campo :attribute debe ser un número entero.',
            'min' => 'El campo :attribute debe ser al menos :min.',
            'max' => 'El campo :attribute no puede superar :max.',
        ]);
        $query = AuditEntry::with('actor');

        foreach (['actor_user_id', 'actor_type', 'target_type', 'target_id', 'result'] as $filter) {
            if (isset($data[$filter])) {
                $query->where($filter, $data[$filter]);
            }
        }

        if (isset($data['action'])) {
            if (str_ends_with($data['action'], '.')) {
                // Comparación literal: % y _ no actúan como comodines SQL.
                $query->whereRaw('starts_with(action, ?)', [$data['action']]);
            } else {
                $query->where('action', $data['action']);
            }
        }

        foreach (['from' => '>=', 'to' => '<='] as $filter => $operator) {
            if (isset($data[$filter])) {
                $query->where('created_at', $operator, Carbon::parse($data[$filter])->utc());
            }
        }

        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(Pagination::perPage($request));

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (AuditEntry $entry) => $this->payload($entry))->all(),
            'meta' => Pagination::meta($paginator),
        ]);
    }

    #[OA\Get(
        path: '/api/v1/admin/audit/{entry}',
        operationId: 'auditEntryShow',
        summary: 'Consultar una entrada de auditoría',
        security: [['sessionCookie' => []]],
        tags: ['Admin · Auditoría'],
        parameters: [new OA\Parameter(name: 'entry', in: 'path', required: true, description: 'Identificador de la entrada', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Entrada de auditoría', content: new OA\JsonContent(ref: '#/components/schemas/AuditEntryResponse')),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Permiso de administración requerido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Entrada inexistente', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function show(string $entry): JsonResponse
    {
        abort_unless(Str::isUuid($entry), 404, 'Entrada de auditoría no encontrada.');
        $model = AuditEntry::with('actor')->find($entry);
        if ($model === null) {
            abort(404, 'Entrada de auditoría no encontrada.');
        }

        return response()->json(['entry' => $this->payload($model)]);
    }

    /** @return array<string, mixed> */
    private function payload(AuditEntry $entry): array
    {
        $actor = $entry->actor;

        return [
            'id' => $entry->id,
            'action' => $entry->action,
            'result' => $entry->result,
            'actor_type' => $entry->actor_type,
            'actor_user_id' => $entry->actor_user_id,
            'actor' => $actor === null ? null : ['id' => $actor->id, 'name' => $actor->name, 'email' => $actor->email],
            'target_type' => $entry->target_type,
            'target_id' => $entry->target_id,
            'metadata' => (object) $entry->metadata,
            'ip_address' => $entry->ip_address,
            'created_at' => $entry->created_at->toISOString(),
        ];
    }
}

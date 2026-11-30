<?php

namespace Flowt\Imports\Http\Controllers;

use Flowt\Imports\ImportContext;
use Flowt\Imports\Models\MigrationIdMapping;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * Traduce identificadores de Firestore a los de la cuenta tras importar los datos de Flowt.
 * La app los necesita para conservar lo que guardaba en el navegador con los ids antiguos
 * (por ejemplo, los avisos de suscripción que el usuario ya descartó).
 */
class ImportedIdController
{
    public const ENTITIES = ['movimientos', 'suscripciones', 'huchas'];

    #[OA\Post(
        path: '/api/v1/flowt/imported-ids', operationId: 'flowtImportedIds', summary: 'Ids de Firestore a ids del backend',
        description: 'Devuelve, para los ids de Firestore dados, el id que recibieron al importar los datos de Flowt en esta cuenta. Los que no se importaron no aparecen.',
        tags: ['Flowt · Movimientos'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['entity', 'ids'], properties: [
            new OA\Property(property: 'entity', type: 'string', enum: self::ENTITIES),
            new OA\Property(property: 'ids', type: 'array', maxItems: 500, items: new OA\Items(type: 'string')),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Mapa id de Firestore → id del backend', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'data', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string', format: 'uuid')),
            ])),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 422, description: 'Datos no válidos'),
        ]
    )]
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'entity' => ['required', 'string', 'in:'.implode(',', self::ENTITIES)],
            'ids' => ['present', 'array', 'list', 'max:500'],
            'ids.*' => ['required', 'string', 'max:200', 'distinct'],
        ]);
        $map = MigrationIdMapping::query()->where('source', ImportContext::SOURCE)
            ->where('user_id', (string) $request->user()->getAuthIdentifier())
            ->where('source_entity', $data['entity'])->whereIn('source_id', $data['ids'])
            ->pluck('target_id', 'source_id');

        return response()->json(['data' => (object) $map->all()]);
    }
}

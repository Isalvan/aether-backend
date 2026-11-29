<?php

namespace Zenith\Shared\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithRest', type: 'object', description: 'Descanso en segundos por tipo de serie (calentamiento, trabajo y fallo), de 15 a 600. Lo usa el temporizador de la aplicación.', properties: [
    new OA\Property(property: 'W', type: 'integer', minimum: 15, maximum: 600, nullable: true),
    new OA\Property(property: 'R', type: 'integer', minimum: 15, maximum: 600, nullable: true),
    new OA\Property(property: 'F', type: 'integer', minimum: 15, maximum: 600, nullable: true),
], additionalProperties: false)]
class RestSchema {}

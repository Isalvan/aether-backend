<?php

namespace Platform\Applications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'AdminApplication',
    title: 'Aplicación en el catálogo administrativo',
    type: 'object',
    required: ['id', 'key', 'name', 'description', 'icon_url', 'frontend_url', 'version', 'status', 'availability', 'is_mandatory', 'public_config', 'created_at', 'updated_at', 'users_granted_count', 'users_activated_count'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'key', type: 'string', pattern: '^[a-z][a-z0-9-]{1,31}$'),
        new OA\Property(property: 'name', type: 'string', maxLength: 100),
        new OA\Property(property: 'description', type: 'string', maxLength: 1000, nullable: true),
        new OA\Property(property: 'icon_url', description: 'URL con esquema http o https', type: 'string', format: 'uri', nullable: true),
        new OA\Property(property: 'frontend_url', description: 'URL con esquema http o https', type: 'string', format: 'uri', nullable: true),
        new OA\Property(property: 'version', type: 'string', maxLength: 32, nullable: true),
        new OA\Property(property: 'status', type: 'string', enum: ['active', 'development', 'disabled'], default: 'development'),
        new OA\Property(property: 'availability', type: 'string', enum: ['everyone', 'restricted'], default: 'restricted'),
        new OA\Property(property: 'is_mandatory', type: 'boolean', default: false),
        new OA\Property(property: 'public_config', description: 'Objeto JSON público sin secretos; máximo 8192 bytes serializado. Se rechazan claves sensibles también en objetos y listas anidados.', type: 'object', additionalProperties: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'users_granted_count', description: 'Filas con granted_at no nulo', type: 'integer', minimum: 0),
        new OA\Property(property: 'users_activated_count', description: 'Filas con activated_at no nulo; excluye activación obligatoria implícita', type: 'integer', minimum: 0),
    ]
)]
class AdminApplicationSchema {}

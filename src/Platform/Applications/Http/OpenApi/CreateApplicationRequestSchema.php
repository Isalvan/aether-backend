<?php

namespace Platform\Applications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'CreateApplicationRequest',
    title: 'Alta de aplicación',
    type: 'object',
    required: ['key', 'name'],
    properties: [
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
    ]
)]
class CreateApplicationRequestSchema {}

<?php

namespace Platform\Applications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'UserApplicationView',
    title: 'Aplicación disponible para el usuario',
    type: 'object',
    required: ['key', 'name', 'description', 'icon_url', 'frontend_url', 'version', 'is_mandatory', 'activated', 'activated_at', 'public_config', 'hub_card_url'],
    properties: [
        new OA\Property(property: 'key', type: 'string', pattern: '^[a-z][a-z0-9-]{1,31}$'),
        new OA\Property(property: 'name', type: 'string', maxLength: 100),
        new OA\Property(property: 'description', type: 'string', maxLength: 1000, nullable: true),
        new OA\Property(property: 'icon_url', description: 'URL con esquema http o https', type: 'string', format: 'uri', nullable: true),
        new OA\Property(property: 'frontend_url', description: 'URL con esquema http o https', type: 'string', format: 'uri', nullable: true),
        new OA\Property(property: 'version', type: 'string', maxLength: 32, nullable: true),
        new OA\Property(property: 'is_mandatory', type: 'boolean', default: false),
        new OA\Property(property: 'activated', description: 'Activación explícita o activación implícita de una aplicación obligatoria disponible', type: 'boolean'),
        new OA\Property(property: 'activated_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'public_config', description: 'Objeto JSON público sin secretos; máximo 8192 bytes serializado. Se rechazan claves sensibles también en objetos y listas anidados.', type: 'object', additionalProperties: true),
        new OA\Property(property: 'hub_card_url', description: 'Dónde pide el Hub el cuadro de la app: `public_config.hub_card_url` si es una URL http o https; si no, la ruta relativa de este backend; null si no tiene cuadro', type: 'string', nullable: true),
    ]
)]
class UserApplicationViewSchema {}

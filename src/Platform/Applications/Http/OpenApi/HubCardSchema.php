<?php

namespace Platform\Applications\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'HubCard',
    title: 'Cuadro de una app en el Hub',
    description: 'Contrato en docs/ecosistema/cuadro-del-hub.md. Todo es opcional menos `version`.',
    type: 'object',
    required: ['version'],
    properties: [
        new OA\Property(property: 'version', type: 'integer', enum: [1]),
        new OA\Property(property: 'look', type: 'object', properties: [
            new OA\Property(property: 'background', type: 'array', minItems: 1, maxItems: 2, items: new OA\Items(type: 'string', pattern: '^#[0-9a-f]{6}$')),
            new OA\Property(property: 'floor', type: 'string', pattern: '^#[0-9a-f]{6}$'),
            new OA\Property(property: 'ink', type: 'string', pattern: '^#[0-9a-f]{6}$'),
            new OA\Property(property: 'button', type: 'string', pattern: '^#[0-9a-f]{6}$'),
            new OA\Property(property: 'button_ink', type: 'string', pattern: '^#[0-9a-f]{6}$'),
            new OA\Property(property: 'title_font', type: 'string', enum: ['plain', 'condensed', 'pixel']),
            new OA\Property(property: 'size', type: 'string', enum: ['wide', 'tall', 'normal']),
            new OA\Property(property: 'art', type: 'string', description: 'URL relativa a la del cuadro'),
        ]),
        new OA\Property(property: 'label', type: 'string'),
        new OA\Property(property: 'title', type: 'string'),
        new OA\Property(property: 'title_private', type: 'boolean'),
        new OA\Property(property: 'detail', type: 'string'),
        new OA\Property(property: 'notes', type: 'array', maxItems: 3, items: new OA\Items(type: 'object', properties: [
            new OA\Property(property: 'text', type: 'string'),
            new OA\Property(property: 'private', type: 'boolean'),
        ])),
        new OA\Property(property: 'days', type: 'array', minItems: 7, maxItems: 7, items: new OA\Items(type: 'object', properties: [
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'state', type: 'string', enum: ['done', 'planned', 'rest']),
            new OA\Property(property: 'today', type: 'boolean'),
        ])),
        new OA\Property(property: 'images', type: 'array', maxItems: 4, items: new OA\Items(type: 'object', properties: [
            new OA\Property(property: 'url', type: 'string'),
            new OA\Property(property: 'alt', type: 'string'),
            new OA\Property(property: 'cutout', type: 'boolean'),
        ])),
        new OA\Property(property: 'action', type: 'object', properties: [
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'path', type: 'string', description: 'Ruta dentro de la app, relativa a su frontend_url'),
        ]),
    ]
)]
class HubCardSchema {}

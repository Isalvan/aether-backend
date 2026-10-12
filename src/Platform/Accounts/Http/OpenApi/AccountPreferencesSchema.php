<?php

namespace Platform\Accounts\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'AccountPreferences', type: 'object', required: ['locale', 'timezone', 'theme'], properties: [
    new OA\Property(property: 'locale', type: 'string', enum: ['es-ES', 'en-US']),
    new OA\Property(property: 'timezone', type: 'string', example: 'Europe/Madrid'),
    new OA\Property(property: 'theme', type: 'string', enum: ['system', 'light', 'dark']),
])]
class AccountPreferencesSchema {}

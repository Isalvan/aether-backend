<?php

namespace Flowt\Wallets\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtWalletList', type: 'object', required: ['data', 'meta'], properties: [
    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/FlowtWallet')),
    new OA\Property(property: 'meta', type: 'object', required: ['totals'], properties: [new OA\Property(property: 'totals', type: 'array', items: new OA\Items(type: 'object', required: ['currency', 'balance_minor'], properties: [new OA\Property(property: 'currency', type: 'string'), new OA\Property(property: 'balance_minor', type: 'integer', format: 'int64')]))]),
])]
class FlowtWalletListSchema {}

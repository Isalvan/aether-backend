<?php

namespace Flowt\Wallets\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtWalletDebtResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', type: 'object', required: ['wallet', 'transaction'], properties: [
        new OA\Property(property: 'wallet', ref: '#/components/schemas/FlowtWallet'),
        new OA\Property(property: 'transaction', ref: '#/components/schemas/FlowtTransaction'),
    ]),
])]
class FlowtWalletDebtResponseSchema {}

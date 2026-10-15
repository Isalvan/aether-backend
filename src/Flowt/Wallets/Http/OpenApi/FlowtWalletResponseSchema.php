<?php

namespace Flowt\Wallets\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'FlowtWalletResponse', type: 'object', required: ['data'], properties: [new OA\Property(property: 'data', ref: '#/components/schemas/FlowtWallet')])]
class FlowtWalletResponseSchema {}

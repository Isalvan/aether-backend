<?php

return [
    // Clave de Flowt en el catálogo de aplicaciones de Platform (middleware app.access).
    'application_key' => 'flowt',

    // Divisas admitidas en carteras y movimientos (ISO 4217). La primera es la de por defecto.
    'currencies' => ['EUR', 'USD', 'GBP'],

    // Importe máximo de un movimiento en unidades mínimas (céntimos): 10.000 millones.
    'max_amount_minor' => 1_000_000_000_000,

    // Límites por cuenta, para acotar listados sin paginar.
    'max_wallets' => 100,
    'max_custom_categories' => 200,
    'max_subscriptions' => 200,

    // Enlaces de compensación vigentes que admite un mismo movimiento.
    'max_compensations_per_transaction' => 50,
];

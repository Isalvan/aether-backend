<?php

return [
    'console' => [
        'enabled' => (bool) env('AETHER_DEV_CONSOLE', false),
    ],
    'invitations' => [
        'ttl_days' => (int) env('AETHER_INVITATION_TTL_DAYS', 7),
    ],
];

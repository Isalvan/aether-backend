<?php

use App\Providers\AppServiceProvider;
use Flowt\Mail\Providers\MailServiceProvider;
use L5Swagger\L5SwaggerServiceProvider;
use Platform\Realtime\Providers\RealtimeServiceProvider;
use Platform\System\Providers\PlatformServiceProvider;

return [
    AppServiceProvider::class,
    MailServiceProvider::class,
    PlatformServiceProvider::class,
    RealtimeServiceProvider::class,
    L5SwaggerServiceProvider::class,
];

<?php

use App\Providers\AppServiceProvider;
use L5Swagger\L5SwaggerServiceProvider;
use Platform\System\Providers\PlatformServiceProvider;

return [
    AppServiceProvider::class,
    PlatformServiceProvider::class,
    L5SwaggerServiceProvider::class,
];

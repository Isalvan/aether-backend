<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    Platform\System\Providers\PlatformServiceProvider::class,
    L5Swagger\L5SwaggerServiceProvider::class,
];

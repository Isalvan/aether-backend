<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\ParallelTesting;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // En paralelo, cada proceso usa su propia topología de RabbitMQ para no consumir mensajes de otro.
        $token = ParallelTesting::token();

        if ($token !== false) {
            config(['platform.events.prefix' => config('platform.events.prefix').'_p'.$token]);
        }
    }
}

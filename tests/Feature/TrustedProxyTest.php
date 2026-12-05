<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/__test/client-ip', fn (Request $request): array => ['ip' => $request->ip()]);
});

it('usa la IP real que manda Caddy desde la red de Docker', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.20.0.5'])
        ->withHeader('X-Forwarded-For', '203.0.113.7')
        ->getJson('/__test/client-ip')
        ->assertJson(['ip' => '203.0.113.7']);
});

it('ignora X-Forwarded-For si la petición no viene de un proxy de confianza', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
        ->withHeader('X-Forwarded-For', '203.0.113.7')
        ->getJson('/__test/client-ip')
        ->assertJson(['ip' => '198.51.100.9']);
});

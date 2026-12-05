<?php

it('exposes the Sanctum CSRF cookie endpoint for first-party clients', function () {
    $response = $this->get('/sanctum/csrf-cookie');

    $response->assertNoContent();
    expect($response->headers->getCookies())->not->toBeEmpty();
});

it('allows credentials only from the configured first-party origin', function () {
    $response = $this->withHeaders([
        'Origin' => 'http://localhost:3000',
        'Access-Control-Request-Method' => 'GET',
    ])->options('/api/v1/health');

    $response->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000')
        ->assertHeader('Access-Control-Allow-Credentials', 'true');
});

it('does not grant CORS credentials to an unconfigured origin', function () {
    $response = $this->withHeaders([
        'Origin' => 'https://untrusted.example',
        'Access-Control-Request-Method' => 'GET',
    ])->options('/api/v1/health');

    expect($response->headers->get('Access-Control-Allow-Origin'))
        ->not->toBe('https://untrusted.example');
});

it('allows the first-party origin to authorize Reverb channels from another domain', function () {
    $response = $this->withHeaders([
        'Origin' => 'http://localhost:3000',
        'Access-Control-Request-Method' => 'POST',
        'Access-Control-Request-Headers' => 'x-xsrf-token, content-type',
    ])->options('/broadcasting/auth');

    $response->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000')
        ->assertHeader('Access-Control-Allow-Credentials', 'true');
});

it('does not let an unconfigured origin authorize Reverb channels', function () {
    $response = $this->withHeaders([
        'Origin' => 'https://untrusted.example',
        'Access-Control-Request-Method' => 'POST',
    ])->options('/broadcasting/auth');

    expect($response->headers->get('Access-Control-Allow-Origin'))
        ->not->toBe('https://untrusted.example');
});

<?php

afterEach(function () {
    putenv('AETHER_DEV_CONSOLE=false');
    $_ENV['AETHER_DEV_CONSOLE'] = 'false';
});

test('console returns 404 when disabled', function () {
    putenv('AETHER_DEV_CONSOLE=false');
    $_ENV['AETHER_DEV_CONSOLE'] = 'false';
    $this->refreshApplication();

    $this->get('/console')->assertNotFound();
    $this->get('/console/app.js')->assertNotFound();
    $this->get('/console/app.css')->assertNotFound();
});

test('console returns 200 and html when enabled', function () {
    putenv('AETHER_DEV_CONSOLE=true');
    $_ENV['AETHER_DEV_CONSOLE'] = 'true';
    $this->refreshApplication();

    $response = $this->get('/console');
    $response->assertOk();
    $response->assertHeader('Content-Type', 'text/html; charset=UTF-8');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $response->assertSee('Consola de pruebas', false);
});

test('console serves app.js and app.css when enabled', function () {
    putenv('AETHER_DEV_CONSOLE=true');
    $_ENV['AETHER_DEV_CONSOLE'] = 'true';
    $this->refreshApplication();

    $jsResponse = $this->get('/console/app.js');
    $jsResponse->assertOk();
    $jsResponse->assertHeader('Content-Type', 'text/javascript; charset=UTF-8');
    expect($jsResponse->headers->get('Cache-Control'))->toContain('no-store');

    $cssResponse = $this->get('/console/app.css');
    $cssResponse->assertOk();
    $cssResponse->assertHeader('Content-Type', 'text/css; charset=UTF-8');
    expect($cssResponse->headers->get('Cache-Control'))->toContain('no-store');
});

test('console returns 404 for files outside allowlist', function () {
    putenv('AETHER_DEV_CONSOLE=true');
    $_ENV['AETHER_DEV_CONSOLE'] = 'true';
    $this->refreshApplication();

    $this->get('/console/otro.js')->assertNotFound();
    $this->get('/console/../.env')->assertNotFound();
    $this->get('/console/index.html')->assertNotFound();
    $this->get('/console/app.json')->assertNotFound();
});

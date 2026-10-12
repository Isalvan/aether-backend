<?php

it('does not serve the console when the option is disabled', function (string $uri) {
    config(['platform.console.enabled' => false]);

    $this->get($uri)->assertNotFound();
})->with(['/console', '/console/app.js', '/console/app.css']);

it('does not serve the console outside local and testing environments', function () {
    config(['platform.console.enabled' => true]);
    $this->app['env'] = 'production';

    $this->get('/console')->assertNotFound();
    $this->get('/console/app.js')->assertNotFound();
});

it('serves the console files without caching when enabled', function (string $uri, string $contentType) {
    config(['platform.console.enabled' => true]);

    $response = $this->get($uri)->assertOk()->assertHeader('Content-Type', $contentType);

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Security-Policy'))->toContain("default-src 'self'");
})->with([
    ['/console', 'text/html; charset=UTF-8'],
    ['/console/app.js', 'text/javascript; charset=UTF-8'],
    ['/console/app.css', 'text/css; charset=UTF-8'],
]);

it('serves only the files on the allowlist', function (string $uri) {
    config(['platform.console.enabled' => true]);

    $this->get($uri)->assertNotFound();
})->with(['/console/otro.js', '/console/../.env', '/console/index.html', '/console/app.json', '/console/app.js/extra']);

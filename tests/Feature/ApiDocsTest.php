<?php

it('hides Swagger UI and the OpenAPI document when the docs are disabled', function (string $uri) {
    config(['platform.api_docs.enabled' => false]);

    $this->get($uri)->assertNotFound();
})->with(['/api/documentation', '/docs', '/docs/api-docs.json', '/api/oauth2-callback']);

it('serves Swagger UI when the docs are enabled', function () {
    config(['platform.api_docs.enabled' => true]);

    $this->get('/api/documentation')->assertOk();
});

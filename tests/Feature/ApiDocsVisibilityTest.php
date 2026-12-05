<?php

namespace Tests\Feature;

use Tests\TestCase;

class ApiDocsVisibilityTest extends TestCase
{
    public function test_swagger_ui_is_served_when_docs_are_enabled(): void
    {
        config(['l5-swagger.defaults.enabled' => true]);

        $this->get('/api/documentation')->assertOk();
    }

    public function test_swagger_ui_and_spec_are_hidden_when_docs_are_disabled(): void
    {
        config(['l5-swagger.defaults.enabled' => false]);

        $this->get('/api/documentation')->assertNotFound();
        $this->get('/docs')->assertNotFound();
        $this->get('/docs/api-docs.json')->assertNotFound();
    }
}

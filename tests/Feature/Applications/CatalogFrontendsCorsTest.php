<?php

use Database\Factories\ApplicationFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Applications\Enums\ApplicationStatus;

uses(RefreshDatabase::class);

function catalogCorsPreflight(string $origin): ?string
{
    return test()->withHeaders([
        'Origin' => $origin,
        'Access-Control-Request-Method' => 'POST',
    ])->options('/api/v1/auth/login')->headers->get('Access-Control-Allow-Origin');
}

it('grants CORS with credentials to the frontend of a catalog application', function () {
    ApplicationFactory::new()->create(['key' => 'percha', 'frontend_url' => 'https://percha.example.test/']);

    $response = $this->withHeaders([
        'Origin' => 'https://percha.example.test',
        'Access-Control-Request-Method' => 'POST',
    ])->options('/api/v1/auth/login');

    $response->assertHeader('Access-Control-Allow-Origin', 'https://percha.example.test')
        ->assertHeader('Access-Control-Allow-Credentials', 'true');
});

it('uses only the origin of a frontend that lives in a folder', function () {
    ApplicationFactory::new()->create(['key' => 'percha', 'frontend_url' => 'https://apps.example.test:8443/percha']);

    expect(catalogCorsPreflight('https://apps.example.test:8443'))->toBe('https://apps.example.test:8443');
});

it('does not grant CORS to disabled applications or unknown origins', function () {
    ApplicationFactory::new()->create(['key' => 'percha', 'frontend_url' => 'https://percha.example.test', 'status' => ApplicationStatus::DISABLED]);

    expect(catalogCorsPreflight('https://percha.example.test'))->not->toBe('https://percha.example.test')
        ->and(catalogCorsPreflight('https://untrusted.example.test'))->not->toBe('https://untrusted.example.test');
});

it('picks up a new catalog application without waiting for the cache', function () {
    expect(catalogCorsPreflight('https://percha.example.test'))->not->toBe('https://percha.example.test');

    ApplicationFactory::new()->create(['key' => 'percha', 'frontend_url' => 'https://percha.example.test']);

    expect(catalogCorsPreflight('https://percha.example.test'))->toBe('https://percha.example.test');
});

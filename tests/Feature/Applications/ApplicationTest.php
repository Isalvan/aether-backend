<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Platform\Applications\Models\UserApplication;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->applicationUser = UserFactory::new()->create();
});

it('requires authentication on all personal application endpoints', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized()->assertJsonStructure(['message']);
})->with([
    ['GET', '/api/v1/applications'],
    ['POST', '/api/v1/applications/unknown/activation'],
    ['DELETE', '/api/v1/applications/unknown/activation'],
]);

it('lists only available applications in name order with the exact public fields', function () {
    $everyone = ApplicationFactory::new()->everyone()->create(['name' => 'Zulu']);
    $development = ApplicationFactory::new()->create(['name' => 'Alpha', 'availability' => 'everyone']);
    UserApplicationFactory::new()->create(['application_id' => $development->id, 'user_id' => $this->applicationUser->id, 'granted_at' => now()]);
    ApplicationFactory::new()->create(['status' => 'active']);
    ApplicationFactory::new()->create(['status' => 'development', 'availability' => 'everyone']);
    $disabled = ApplicationFactory::new()->create(['status' => 'disabled']);
    UserApplicationFactory::new()->create(['application_id' => $disabled->id, 'user_id' => $this->applicationUser->id, 'granted_at' => now(), 'activated_at' => now()]);
    Auth::forgetGuards();
    $this->actingAs($this->applicationUser, 'web')->withSession(['session_version' => $this->applicationUser->session_version]);

    $response = $this->getJson('/api/v1/applications')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.key', $development->key)->assertJsonPath('data.1.key', $everyone->key);
    expect(array_keys($response->json('data.0')))->toBe([
        'key', 'name', 'description', 'icon_url', 'frontend_url', 'version', 'is_mandatory', 'activated', 'activated_at', 'public_config', 'hub_card_url',
    ])->and(json_decode($response->getContent())->data[0]->public_config)->toBeInstanceOf(stdClass::class);
});

it('uses two catalog queries regardless of the number of available applications', function () {
    ApplicationFactory::new()->everyone()->create();
    Auth::forgetGuards();
    $this->actingAs($this->applicationUser, 'web')->withSession(['session_version' => $this->applicationUser->session_version]);
    DB::enableQueryLog();
    try {
        foreach ([1, 9] as $total) {
            DB::flushQueryLog();
            $this->getJson('/api/v1/applications')->assertOk()->assertJsonCount($total, 'data');
            $queries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select')
                && str_contains($query['query'], 'applications'));
            expect($queries)->toHaveCount(2);
            if ($total === 1) {
                ApplicationFactory::new()->everyone()->count(8)->create();
            }
        }
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

it('activates and deactivates idempotently while preserving the row and avoiding audit entries', function () {
    $application = ApplicationFactory::new()->create(['status' => 'active']);
    UserApplicationFactory::new()->create(['application_id' => $application->id, 'user_id' => $this->applicationUser->id, 'granted_at' => now()]);
    Auth::forgetGuards();
    $this->actingAs($this->applicationUser, 'web')->withSession(['session_version' => $this->applicationUser->session_version]);
    $uri = '/api/v1/applications/'.$application->key.'/activation';
    $first = $this->postJson($uri)->assertOk()->assertJsonPath('application.activated', true);
    $assignment = UserApplication::firstOrFail();
    expect($assignment->id)->toMatch('/^[0-9a-f-]{14}7/');
    $this->travel(1)->minutes();
    $this->postJson($uri)->assertOk()->assertExactJson($first->json());
    expect($assignment->fresh()->updated_at->toISOString())->toBe($assignment->updated_at->toISOString());
    $this->deleteJson($uri)->assertOk()->assertJsonPath('application.activated', false)->assertJsonPath('application.activated_at', null);
    $deactivated = $assignment->fresh();
    $this->travel(1)->minutes();
    $this->deleteJson($uri)->assertOk()->assertJsonPath('application.activated', false);
    expect(UserApplication::count())->toBe(1)
        ->and($assignment->fresh()->id)->toBe($assignment->id)
        ->and($assignment->fresh()->updated_at->toISOString())->toBe($deactivated->updated_at->toISOString())
        ->and(AuditEntry::count())->toBe(0);
});

it('does not create a row nor allow deactivating implicitly active applications', function () {
    config(['app.debug' => true]);
    $open = ApplicationFactory::new()->everyone()->create();
    $mandatory = ApplicationFactory::new()->everyone()->create(['is_mandatory' => true]);
    Auth::forgetGuards();
    $this->actingAs($this->applicationUser, 'web')->withSession(['session_version' => $this->applicationUser->session_version]);
    $this->deleteJson('/api/v1/applications/'.$open->key.'/activation')->assertStatus(409)
        ->assertExactJson(['message' => 'Esta aplicación está abierta a todas las cuentas y no se puede desactivar.']);
    $this->postJson('/api/v1/applications/'.$mandatory->key.'/activation')->assertOk()
        ->assertJsonPath('application.activated', true)->assertJsonPath('application.activated_at', null);
    $this->deleteJson('/api/v1/applications/'.$mandatory->key.'/activation')->assertStatus(409)
        ->assertExactJson(['message' => 'No se puede desactivar una aplicación obligatoria.']);
    expect(UserApplication::count())->toBe(0)->and(AuditEntry::count())->toBe(0);
});

it('returns indistinguishable errors for unavailable and nonexistent applications', function (string $method) {
    config(['app.debug' => true]);
    $application = ApplicationFactory::new()->create(['is_mandatory' => true]);
    Auth::forgetGuards();
    $this->actingAs($this->applicationUser, 'web')->withSession(['session_version' => $this->applicationUser->session_version]);
    $hidden = $this->json($method, '/api/v1/applications/'.$application->key.'/activation')->assertNotFound();
    $missing = $this->json($method, '/api/v1/applications/nonexistent/activation')->assertNotFound();
    expect($hidden->json())->toBe($missing->json());
})->with(['POST', 'DELETE']);

it('isolates grants and activation state between identities and ignores owner input', function () {
    $other = UserFactory::new()->create();
    $restricted = ApplicationFactory::new()->create(['status' => 'active']);
    $everyone = ApplicationFactory::new()->everyone()->create();
    $otherAssignment = UserApplicationFactory::new()->create([
        'application_id' => $restricted->id, 'user_id' => $other->id, 'granted_at' => now(), 'activated_at' => now(),
    ]);
    $otherActivation = UserApplicationFactory::new()->activated()->create(['application_id' => $everyone->id, 'user_id' => $other->id]);
    Auth::forgetGuards();
    $this->actingAs($this->applicationUser, 'web')->withSession(['session_version' => $this->applicationUser->session_version]);
    $this->getJson('/api/v1/applications')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.activated', true)
        ->assertJsonPath('data.0.activated_at', null);
    foreach (['POST', 'DELETE'] as $method) {
        $this->json($method, '/api/v1/applications/'.$restricted->key.'/activation', ['user_id' => $other->id])->assertNotFound();
    }
    $this->postJson('/api/v1/applications/'.$everyone->key.'/activation', ['user_id' => $other->id])->assertOk()->assertJsonPath('application.activated', true);
    $this->deleteJson('/api/v1/applications/'.$everyone->key.'/activation', ['user_id' => $other->id])->assertStatus(409);
    expect($otherAssignment->fresh()->activated_at->toISOString())->toBe($otherAssignment->activated_at->toISOString())
        ->and($otherActivation->fresh()->activated_at->toISOString())->toBe($otherActivation->activated_at->toISOString());
    Auth::forgetGuards();
    $this->actingAs($other, 'web')->withSession(['session_version' => $other->session_version]);
    $this->getJson('/api/v1/applications')->assertOk()->assertJsonCount(2, 'data');
    expect(UserApplication::where('user_id', $this->applicationUser->id)->where('application_id', $restricted->id)->exists())->toBeFalse();
});

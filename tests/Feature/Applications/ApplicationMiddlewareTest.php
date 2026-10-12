<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Platform\Applications\Actions\GrantApplicationAccess;
use Platform\Applications\Actions\RevokeApplicationAccess;
use Platform\Applications\Actions\UpdateApplication;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Orden intencionadamente invertido: la prioridad debe colocar app.access después de auth.
    Route::get('/api/v1/test-application-access', fn () => response()->json(['message' => 'Acceso permitido.']))
        ->middleware(['web', 'account.session', 'app.access:flowt', 'auth:sanctum']);
});

it('authenticates before checking the application even with an inverted route array', function () {
    $this->getJson('/api/v1/test-application-access')->assertUnauthorized()->assertJsonStructure(['message']);
});

it('permits access only for available and activated applications', function (string $scenario, bool $allowed) {
    $user = $scenario === 'admin' ? UserFactory::new()->admin()->create() : UserFactory::new()->create();
    if ($scenario !== 'missing') {
        $application = ApplicationFactory::new()->everyone()->create([
            'key' => 'flowt',
            'status' => $scenario === 'disabled' ? 'disabled' : ($scenario === 'development' ? 'development' : 'active'),
            'is_mandatory' => $scenario === 'mandatory',
        ]);
        if (in_array($scenario, ['activated', 'disabled', 'development', 'granted-development', 'revoked'], true)) {
            UserApplicationFactory::new()->activated()->create([
                'user_id' => $user->id,
                'application_id' => $application->id,
                'granted_at' => $scenario === 'granted-development' ? now() : null,
            ]);
            if ($scenario === 'granted-development') {
                $application->update(['status' => 'development']);
            }
            if ($scenario === 'revoked') {
                $application->update(['availability' => 'restricted']);
            }
        }
    }
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $response = $this->getJson('/api/v1/test-application-access');
    if ($allowed) {
        $response->assertOk()->assertExactJson(['message' => 'Acceso permitido.']);
    } else {
        $response->assertForbidden()->assertExactJson(['message' => 'No tienes acceso a esta aplicación.']);
    }
})->with([
    ['activated', true], ['mandatory', true], ['inactive', false], ['admin', false],
    ['missing', false], ['disabled', false], ['development', false], ['granted-development', true], ['revoked', false],
]);

it('blocks all activated users while disabled and restores access without losing activation', function () {
    $application = ApplicationFactory::new()->everyone()->create(['key' => 'flowt']);
    $admin = UserFactory::new()->admin()->create();
    $users = [UserFactory::new()->create(), UserFactory::new()->create(), $admin];
    $assignments = [];
    foreach ($users as $user) {
        $assignments[] = UserApplicationFactory::new()->activated()->create(['user_id' => $user->id, 'application_id' => $application->id]);
        Auth::forgetGuards();
        $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
        $this->getJson('/api/v1/test-application-access')->assertOk();
    }
    foreach (['disabled', 'active'] as $status) {
        app(UpdateApplication::class)->execute($application, ['status' => $status], $admin, '192.0.2.10');
        foreach ($users as $index => $user) {
            Auth::forgetGuards();
            $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
            $this->getJson('/api/v1/test-application-access')->assertStatus($status === 'active' ? 200 : 403);
            $this->getJson('/api/v1/applications')->assertOk()->assertJsonCount($status === 'active' ? 1 : 0, 'data');
            expect($assignments[$index]->fresh()->activated_at->toISOString())->toBe($assignments[$index]->activated_at->toISOString());
        }
    }
    expect(AuditEntry::count())->toBe(2);
});

it('restores a retained activation after a restricted grant is revoked and granted again', function () {
    $application = ApplicationFactory::new()->create(['key' => 'flowt', 'status' => 'active']);
    $user = UserFactory::new()->create();
    $admin = UserFactory::new()->admin()->create();
    app(GrantApplicationAccess::class)->execute($application, $user, $admin);
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->postJson('/api/v1/applications/flowt/activation')->assertOk();
    $activatedAt = $this->getJson('/api/v1/applications')->assertOk()->json('data.0.activated_at');
    $this->getJson('/api/v1/test-application-access')->assertOk();
    app(RevokeApplicationAccess::class)->execute($application, $user, $admin);
    $this->getJson('/api/v1/test-application-access')->assertForbidden();
    $this->getJson('/api/v1/applications')->assertOk()->assertJsonCount(0, 'data');
    $this->deleteJson('/api/v1/applications/flowt/activation')->assertNotFound();
    app(GrantApplicationAccess::class)->execute($application, $user, $admin);
    $this->getJson('/api/v1/test-application-access')->assertOk();
    $this->getJson('/api/v1/applications')->assertOk()->assertJsonPath('data.0.activated', true)
        ->assertJsonPath('data.0.activated_at', $activatedAt);
    expect(AuditEntry::count())->toBe(3);
});

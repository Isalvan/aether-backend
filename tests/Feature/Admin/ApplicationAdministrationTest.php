<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Applications\Models\Application;
use Platform\Applications\Models\UserApplication;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->applicationsAdmin = UserFactory::new()->admin()->create();
    Auth::forgetGuards();
    $this->actingAs($this->applicationsAdmin, 'web')->withSession(['session_version' => $this->applicationsAdmin->session_version]);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.25']);
});

it('creates an application with contract defaults, object configuration and a safe audit entry', function () {
    $response = $this->postJson('/api/v1/admin/applications', ['key' => 'flowt', 'name' => 'Flowt'])->assertCreated()
        ->assertJsonPath('application.status', 'development')->assertJsonPath('application.availability', 'everyone')
        ->assertJsonPath('application.is_mandatory', false)->assertJsonPath('application.users_granted_count', 0)
        ->assertJsonPath('application.users_activated_count', 0);
    expect(json_decode($response->getContent())->application->public_config)->toBeInstanceOf(stdClass::class);
    $application = Application::firstOrFail();
    expect($application->id)->toMatch('/^[0-9a-f-]{14}7/');
    expect(array_keys($response->json('application')))->toBe([
        'id', 'key', 'name', 'description', 'icon_url', 'frontend_url', 'version', 'status', 'availability', 'is_mandatory',
        'public_config', 'created_at', 'updated_at', 'users_granted_count', 'users_activated_count',
    ]);
    $entry = AuditEntry::firstOrFail();
    expect($entry->action)->toBe('applications.application.created')
        ->and($entry->actor_type)->toBe('user')->and($entry->actor_user_id)->toBe($this->applicationsAdmin->id)
        ->and($entry->target_type)->toBe($application->getMorphClass())->and($entry->target_id)->toBe($application->id)
        ->and($entry->ip_address)->toBe('192.0.2.25')->and($entry->result)->toBe('success')->and($entry->metadata)->toBe([]);
});

it('accepts all catalog fields and a nested public object', function () {
    $config = (object) ['theme' => (object) ['color' => 'blue'], 'features' => ['charts']];
    $data = [
        'key' => 'custom-app', 'name' => 'Aplicación', 'description' => 'Descripción', 'icon_url' => 'https://example.test/icon.svg',
        'frontend_url' => 'http://example.test', 'version' => '1.0', 'status' => 'active', 'availability' => 'everyone',
        'is_mandatory' => true, 'public_config' => $config,
    ];
    $response = $this->postJson('/api/v1/admin/applications', $data)->assertCreated();
    foreach ($data as $field => $value) {
        if ($field !== 'public_config') {
            $response->assertJsonPath('application.'.$field, $value);
        }
    }
    expect(Application::firstOrFail()->public_config)->toEqual($config);
});

it('rejects invalid catalog input without writes or audits', function (array $data, string $field) {
    $this->postJson('/api/v1/admin/applications', array_replace(['key' => 'valid-app', 'name' => 'Aplicación'], $data))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Application::count())->toBe(0)->and(AuditEntry::count())->toBe(0);
})->with([
    [['key' => 'a'], 'key'], [['key' => 'Upper'], 'key'], [['key' => '1first'], 'key'], [['key' => 'bad_key'], 'key'],
    [['key' => str_repeat('a', 33)], 'key'], [['key' => "valid-app\n"], 'key'],
    [['name' => ''], 'name'], [['name' => str_repeat('a', 101)], 'name'], [['name' => null], 'name'],
    [['description' => str_repeat('a', 1001)], 'description'], [['version' => str_repeat('a', 33)], 'version'],
    [['status' => 'hidden'], 'status'], [['status' => null], 'status'], [['availability' => 'private'], 'availability'],
    [['is_mandatory' => 'yes'], 'is_mandatory'], [['is_mandatory' => null], 'is_mandatory'],
    [['icon_url' => 'ftp://example.test/icon.png'], 'icon_url'], [['frontend_url' => 'javascript:alert(1)'], 'frontend_url'],
    [['frontend_url' => '//example.test'], 'frontend_url'], [['icon_url' => ['https://example.test']], 'icon_url'],
    [['public_config' => []], 'public_config'], [['public_config' => ['item']], 'public_config'],
    [['public_config' => 'text'], 'public_config'], [['public_config' => null], 'public_config'],
    [['public_config' => (object) ['text' => str_repeat('a', 8192)]], 'public_config'],
    [['public_config' => (object) ['apiToken' => 'synthetic']], 'public_config'],
    [['public_config' => (object) ['nested' => (object) ['PASSWORD' => 'synthetic']]], 'public_config'],
    [['public_config' => (object) ['items' => [(object) ['client_secret' => 'synthetic']]]], 'public_config'],
    [['public_config' => (object) ['privateKey' => 'synthetic']], 'public_config'],
    [['public_config' => (object) ['private-key' => 'synthetic']], 'public_config'],
    [['public_config' => (object) ['clave_privada' => 'synthetic']], 'public_config'],
]);

it('requires key and name on create and rejects duplicate keys', function () {
    $this->postJson('/api/v1/admin/applications', [])->assertUnprocessable()->assertJsonValidationErrors(['key', 'name']);
    ApplicationFactory::new()->create(['key' => 'flowt']);
    $this->postJson('/api/v1/admin/applications', ['key' => 'flowt', 'name' => 'Duplicada'])
        ->assertUnprocessable()->assertJsonValidationErrors('key');
    expect(Application::count())->toBe(1)->and(AuditEntry::count())->toBe(0);
});

it('accepts an empty object and the exact serialized byte limit', function () {
    // {"text":""} ocupa 11 bytes; el límite se mide en bytes UTF-8 sin escapes opcionales.
    foreach ([(object) [], (object) ['text' => str_repeat('a', 8181)], (object) ['text' => str_repeat('á', 4090)]] as $index => $config) {
        $this->postJson('/api/v1/admin/applications', ['key' => 'config-'.$index, 'name' => 'Configuración', 'public_config' => $config])
            ->assertCreated();
    }
    $this->postJson('/api/v1/admin/applications', [
        'key' => 'config-too-large', 'name' => 'Configuración', 'public_config' => (object) ['text' => str_repeat('á', 4091)],
    ])->assertUnprocessable()->assertJsonValidationErrors('public_config');
});

it('updates partially, audits field names without values and skips unchanged updates', function () {
    $application = ApplicationFactory::new()->create(['description' => 'Original', 'public_config' => (object) ['theme' => 'blue']]);
    $data = ['name' => 'Nuevo nombre', 'status' => 'active', 'public_config' => (object) ['theme' => 'green']];
    $uri = '/api/v1/admin/applications/'.$application->id;
    $this->patchJson($uri, $data)->assertOk()->assertJsonPath('application.name', 'Nuevo nombre')
        ->assertJsonPath('application.description', 'Original')->assertJsonPath('application.key', $application->key);
    $updated = $application->fresh();
    $entry = AuditEntry::firstOrFail();
    expect($entry->action)->toBe('applications.application.updated')
        ->and($entry->metadata)->toBe(['fields' => 'name,status,public_config'])
        ->and($entry->actor_user_id)->toBe($this->applicationsAdmin->id)->and($entry->target_id)->toBe($application->id)
        ->and($entry->ip_address)->toBe('192.0.2.25');
    $this->travel(1)->minutes();
    $this->patchJson($uri, $data)->assertOk();
    $this->patchJson($uri, [])->assertOk();
    expect(AuditEntry::count())->toBe(1)->and($application->fresh()->updated_at->toISOString())->toBe($updated->updated_at->toISOString());
    $this->patchJson($uri, ['description' => null, 'icon_url' => null, 'frontend_url' => null, 'version' => null])->assertOk()
        ->assertJsonPath('application.description', null);
});

it('rejects key on patch even when empty or null', function (mixed $key) {
    $application = ApplicationFactory::new()->create();
    $this->patchJson('/api/v1/admin/applications/'.$application->id, ['key' => $key])
        ->assertUnprocessable()->assertJsonValidationErrors('key');
    expect($application->fresh()->key)->toBe($application->key)->and(AuditEntry::count())->toBe(0);
})->with(['new-key', '', null]);

it('validates partial updates with the same catalog rules', function (array $data, string $field) {
    $application = ApplicationFactory::new()->create();
    $this->patchJson('/api/v1/admin/applications/'.$application->id, $data)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(AuditEntry::count())->toBe(0);
})->with([
    [['name' => null], 'name'], [['name' => str_repeat('a', 101)], 'name'],
    [['description' => str_repeat('a', 1001)], 'description'], [['version' => str_repeat('a', 33)], 'version'],
    [['status' => 'invalid'], 'status'], [['availability' => null], 'availability'],
    [['icon_url' => 'file:///tmp/icon.png'], 'icon_url'], [['frontend_url' => 'not-a-url'], 'frontend_url'],
    [['public_config' => []], 'public_config'], [['public_config' => (object) ['secret' => 'synthetic']], 'public_config'],
    [['public_config' => (object) ['text' => str_repeat('a', 8192)]], 'public_config'],
]);

it('lists and filters the catalog with pagination, literal search and explicit counters', function () {
    $alpha = ApplicationFactory::new()->everyone()->create(['key' => 'alpha', 'name' => 'Alpha %_']);
    $beta = ApplicationFactory::new()->create(['key' => 'beta', 'name' => 'Beta']);
    ApplicationFactory::new()->create(['status' => 'disabled', 'name' => 'Zulu']);
    UserApplicationFactory::new()->granted()->activated()->create(['application_id' => $alpha->id]);
    UserApplicationFactory::new()->granted()->create(['application_id' => $alpha->id]);
    UserApplicationFactory::new()->activated()->create(['application_id' => $alpha->id]);
    UserApplicationFactory::new()->create(['application_id' => $alpha->id]);
    $this->getJson('/api/v1/admin/applications?per_page=1&page=2')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $beta->id)->assertJsonPath('meta', ['current_page' => 2, 'per_page' => 1, 'total' => 3, 'last_page' => 3]);
    $this->getJson('/api/v1/admin/applications?status=active&availability=everyone&search=ALPHA')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $alpha->id)
        ->assertJsonPath('data.0.users_granted_count', 2)->assertJsonPath('data.0.users_activated_count', 2);
    $this->getJson('/api/v1/admin/applications?search='.urlencode('%_'))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/admin/applications?status=development&availability=restricted&search=BeTa')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $beta->id);
    $this->getJson('/api/v1/admin/applications/'.$alpha->id)->assertOk()
        ->assertJsonPath('application.users_granted_count', 2)->assertJsonPath('application.users_activated_count', 2);
    $mandatory = ApplicationFactory::new()->everyone()->create(['is_mandatory' => true]);
    $this->getJson('/api/v1/admin/applications/'.$mandatory->id)->assertOk()->assertJsonPath('application.users_activated_count', 0);
});

it('validates catalog filters and pagination', function (string $query, string $field) {
    $this->getJson('/api/v1/admin/applications?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    ['status=hidden', 'status'], ['availability=private', 'availability'], ['search[]=a', 'search'],
    ['search='.str_repeat('a', 256), 'search'], ['per_page=0', 'per_page'], ['per_page=101', 'per_page'],
    ['per_page=abc', 'per_page'], ['page=0', 'page'], ['page=1.5', 'page'],
]);

it('grants and revokes idempotently without deleting activation or duplicating audit', function () {
    $application = ApplicationFactory::new()->create();
    $user = UserFactory::new()->create();
    $assignment = UserApplicationFactory::new()->activated()->create(['application_id' => $application->id, 'user_id' => $user->id]);
    $uri = '/api/v1/admin/applications/'.$application->id.'/users/'.$user->id;
    $first = $this->putJson($uri)->assertOk()->assertJsonPath('access.user.id', $user->id)
        ->assertJsonPath('access.user.status', 'active')->assertJsonPath('access.granted_by_user_id', $this->applicationsAdmin->id)
        ->assertJsonPath('access.activated_at', $assignment->activated_at->toISOString());
    expect(array_keys($first->json('access')))->toBe(['user', 'granted_at', 'granted_by_user_id', 'activated_at', 'blocked_at'])
        ->and(array_keys($first->json('access.user')))->toBe(['id', 'name', 'email', 'status']);
    $granted = $assignment->fresh();
    $this->travel(1)->minutes();
    $this->putJson($uri)->assertOk()->assertExactJson($first->json());
    expect(AuditEntry::count())->toBe(1)->and($assignment->fresh()->updated_at->toISOString())->toBe($granted->updated_at->toISOString());
    $this->deleteJson($uri)->assertNoContent();
    $revoked = $assignment->fresh();
    $this->travel(1)->minutes();
    $this->deleteJson($uri)->assertNoContent();
    expect(UserApplication::count())->toBe(1)->and($assignment->fresh()->granted_at)->toBeNull()
        ->and($assignment->fresh()->granted_by_user_id)->toBeNull()
        ->and($assignment->fresh()->activated_at->toISOString())->toBe($assignment->activated_at->toISOString())
        ->and($assignment->fresh()->updated_at->toISOString())->toBe($revoked->updated_at->toISOString())
        ->and(AuditEntry::count())->toBe(2);
    foreach (AuditEntry::orderBy('created_at')->get() as $index => $entry) {
        expect($entry->action)->toBe($index === 0 ? 'applications.access.granted' : 'applications.access.revoked')
            ->and($entry->target_id)->toBe($application->id)->and($entry->target_type)->toBe($application->getMorphClass())
            ->and($entry->actor_user_id)->toBe($this->applicationsAdmin->id)->and($entry->ip_address)->toBe('192.0.2.25')
            ->and($entry->metadata)->toBe(['user_id' => $user->id]);
    }
    $this->getJson('/api/v1/admin/applications/'.$application->id)->assertOk()
        ->assertJsonPath('application.users_granted_count', 0)->assertJsonPath('application.users_activated_count', 1);
});

it('creates only a grant when granting a user without an assignment and ignores repeated actors', function () {
    $application = ApplicationFactory::new()->create();
    $user = UserFactory::new()->disabled()->create();
    $otherAdmin = UserFactory::new()->admin()->create();
    $uri = '/api/v1/admin/applications/'.$application->id.'/users/'.$user->id;
    $first = $this->putJson($uri)->assertOk()->assertJsonPath('access.activated_at', null)->assertJsonPath('access.user.status', 'disabled');
    Auth::forgetGuards();
    $this->actingAs($otherAdmin, 'web')->withSession(['session_version' => $otherAdmin->session_version]);
    $this->putJson($uri)->assertOk()->assertExactJson($first->json());
    expect(UserApplication::count())->toBe(1)->and(AuditEntry::count())->toBe(1);
});

it('blocks an account without an assignment and audits it once', function () {
    $application = ApplicationFactory::new()->create();
    $user = UserFactory::new()->create();
    for ($i = 0; $i < 2; $i++) {
        $this->deleteJson('/api/v1/admin/applications/'.$application->id.'/users/'.$user->id)->assertNoContent();
    }
    $assignment = UserApplication::sole();
    expect($assignment->blocked_at)->not->toBeNull()->and($assignment->blocked_by_user_id)->toBe($this->applicationsAdmin->id)
        ->and($assignment->granted_at)->toBeNull()->and(AuditEntry::sole()->action)->toBe('applications.access.revoked');
});

it('rejects grants for deleted accounts but permits revocation and administrative inspection', function () {
    config(['app.debug' => true]);
    $application = ApplicationFactory::new()->create();
    $user = UserFactory::new()->create();
    $assignment = UserApplicationFactory::new()->granted()->create(['application_id' => $application->id, 'user_id' => $user->id]);
    $user->delete();
    $uri = '/api/v1/admin/applications/'.$application->id.'/users/'.$user->id;
    $this->putJson($uri)->assertStatus(409)->assertExactJson(['message' => 'No se puede conceder acceso a una cuenta eliminada.']);
    expect(AuditEntry::count())->toBe(0)->and($assignment->fresh()->granted_at)->not->toBeNull();
    $this->getJson('/api/v1/admin/applications/'.$application->id.'/users')->assertOk()->assertJsonPath('data.0.user.status', 'deleted');
    $this->getJson('/api/v1/admin/users/'.$user->id.'/applications')->assertOk()->assertJsonCount(1, 'data');
    $this->deleteJson($uri)->assertNoContent();
    expect($assignment->fresh()->granted_at)->toBeNull();
});

it('lists all assignment rows including inactive and deleted users with pagination', function () {
    $application = ApplicationFactory::new()->create();
    $user = UserFactory::new()->create();
    UserApplicationFactory::new()->create(['application_id' => $application->id, 'user_id' => $user->id]);
    UserApplicationFactory::new()->activated()->create(['application_id' => $application->id]);
    UserApplicationFactory::new()->granted()->create(['application_id' => $application->id]);
    UserApplicationFactory::new()->create();
    $user->delete();
    $this->getJson('/api/v1/admin/applications/'.$application->id.'/users')->assertOk()->assertJsonCount(3, 'data')
        ->assertJsonPath('meta.total', 3)->assertJsonPath('data.0.user.status', 'deleted')->assertJsonPath('data.0.granted_at', null);
    $this->getJson('/api/v1/admin/applications/'.$application->id.'/users?per_page=1&page=2')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('meta', ['current_page' => 2, 'per_page' => 1, 'total' => 3, 'last_page' => 3]);
    $this->getJson('/api/v1/admin/applications/'.$application->id.'/users?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    $this->getJson('/api/v1/admin/applications/'.$application->id.'/users?page=0')->assertUnprocessable()->assertJsonValidationErrors('page');
});

it('shows the entire catalog with the specified user state and no other user assignments', function () {
    $user = UserFactory::new()->create();
    $other = UserFactory::new()->create();
    $available = ApplicationFactory::new()->everyone()->create(['name' => 'Alpha', 'is_mandatory' => true]);
    $disabled = ApplicationFactory::new()->create(['name' => 'Beta', 'status' => 'disabled']);
    $hidden = ApplicationFactory::new()->create(['name' => 'Gamma']);
    $assignment = UserApplicationFactory::new()->granted()->activated()->create(['application_id' => $disabled->id, 'user_id' => $user->id]);
    UserApplicationFactory::new()->granted()->activated()->create(['application_id' => $hidden->id, 'user_id' => $other->id]);
    $response = $this->getJson('/api/v1/admin/users/'.$user->id.'/applications')->assertOk()->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.application.id', $available->id)->assertJsonPath('data.0.available', true)
        ->assertJsonPath('data.0.activated', true)->assertJsonPath('data.0.activated_at', null)
        ->assertJsonPath('data.1.available', false)->assertJsonPath('data.1.activated', true)
        ->assertJsonPath('data.1.activated_at', $assignment->activated_at->toISOString())
        ->assertJsonPath('data.2.available', false)->assertJsonPath('data.2.activated', false)->assertJsonPath('data.2.granted_at', null);
    expect(array_keys($response->json('data.0')))->toBe(['application', 'available', 'activated', 'granted_at', 'activated_at', 'blocked_at'])
        ->and(array_keys($response->json('data.0.application')))->toBe(['id', 'key', 'name', 'status', 'availability', 'is_mandatory']);
});

it('returns 404 for malformed or missing identifiers on every bound route', function (string $method, string $uri) {
    $application = ApplicationFactory::new()->create();
    $user = UserFactory::new()->create();
    foreach (['invalid', '019a0000-0000-7000-8000-000000000001'] as $invalid) {
        $uriWithIds = str_replace(['{application}', '{user}', '{invalid}'], [$application->id, $user->id, $invalid], $uri);
        $this->json($method, $uriWithIds)->assertNotFound()->assertJsonStructure(['message']);
    }
})->with([
    ['GET', '/api/v1/admin/applications/{invalid}'], ['PATCH', '/api/v1/admin/applications/{invalid}'],
    ['GET', '/api/v1/admin/applications/{invalid}/users'],
    ['PUT', '/api/v1/admin/applications/{invalid}/users/{user}'], ['DELETE', '/api/v1/admin/applications/{invalid}/users/{user}'],
    ['PUT', '/api/v1/admin/applications/{application}/users/{invalid}'], ['DELETE', '/api/v1/admin/applications/{application}/users/{invalid}'],
    ['GET', '/api/v1/admin/users/{invalid}/applications'],
]);

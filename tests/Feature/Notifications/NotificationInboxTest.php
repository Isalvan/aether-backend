<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Platform\Notifications\Actions\SendNotification;
use Platform\Notifications\Models\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->startOfSecond());
    $this->notificationUser = UserFactory::new()->create();
});

it('requires a session on every notification endpoint', function (string $method, string $path) {
    $this->json($method, '/api/v1/notifications'.$path)->assertUnauthorized();
})->with([
    ['GET', ''], ['GET', '/unread-count'], ['POST', '/read-all'],
    ['POST', '/00000000-0000-7000-8000-000000000001/read'], ['DELETE', '/00000000-0000-7000-8000-000000000001'],
]);

it('lists exact public fields, origin application, ordering and pagination with an independent unread count', function () {
    $application = ApplicationFactory::new()->create();
    $send = app(SendNotification::class);
    $old = $send->execute($this->notificationUser->id, 'old', 'Antigua', 'Cuerpo');
    $this->travel(1)->minutes();
    $read = $send->execute($this->notificationUser->id, 'read', 'Leída', 'Cuerpo');
    $read->read_at = now();
    $read->save();
    $this->travel(1)->minutes();
    $new = $send->execute($this->notificationUser->id, 'new', 'Nueva', 'Cuerpo', $application->key, '/flowt/wallets', ['key' => 'value'], now()->addDay());
    Auth::forgetGuards();
    $this->actingAs($this->notificationUser, 'web')->withSession(['session_version' => $this->notificationUser->session_version]);

    $response = $this->getJson('/api/v1/notifications?per_page=1')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 1, 'total' => 3, 'last_page' => 3, 'unread_count' => 2]);
    expect(array_keys($response->json('data.0')))->toBe(['id', 'type', 'title', 'body', 'action_url', 'application', 'context', 'read_at', 'created_at', 'expires_at']);
    expect($response->json('data.0'))->toBe([
        'id' => $new->id, 'type' => 'new', 'title' => 'Nueva', 'body' => 'Cuerpo', 'action_url' => '/flowt/wallets',
        'application' => ['key' => $application->key, 'name' => $application->name], 'context' => ['key' => 'value'],
        'read_at' => null, 'created_at' => $new->created_at->toISOString(), 'expires_at' => $new->expires_at->toISOString(),
    ]);
    $this->getJson('/api/v1/notifications?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $read->id);
    $this->getJson('/api/v1/notifications?per_page=1&page=3')->assertOk()->assertJsonPath('data.0.id', $old->id)->assertJsonPath('data.0.application', null);
    $this->getJson('/api/v1/notifications?unread=true')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2)->assertJsonPath('data.1.id', $old->id);
    $this->getJson('/api/v1/notifications?unread=false')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $read->id)->assertJsonPath('meta.unread_count', 2);
    $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertExactJson(['data' => ['unread_count' => 2]]);
});

it('isolates another users notifications even for administrators', function (string $role) {
    $this->notificationUser->update(['role' => $role]);
    $other = UserFactory::new()->create();
    $send = app(SendNotification::class);
    $mine = $send->execute($this->notificationUser->id, 'mine', 'Propia', 'Cuerpo');
    $theirs = $send->execute($other->id, 'theirs', 'Ajena', 'Cuerpo');
    $before = $theirs->fresh()->getAttributes();
    Auth::forgetGuards();
    $this->actingAs($this->notificationUser, 'web')->withSession(['session_version' => $this->notificationUser->session_version]);
    $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id);
    $this->getJson('/api/v1/notifications/unread-count')->assertExactJson(['data' => ['unread_count' => 1]]);
    $this->postJson('/api/v1/notifications/'.$theirs->id.'/read')->assertNotFound()->assertExactJson(['message' => 'Notificación no encontrada.']);
    $this->deleteJson('/api/v1/notifications/'.$theirs->id)->assertNotFound()->assertExactJson(['message' => 'Notificación no encontrada.']);
    $this->postJson('/api/v1/notifications/read-all')->assertNoContent();
    expect($mine->fresh()->read_at)->not->toBeNull()->and($theirs->fresh()->getAttributes())->toBe($before);
})->with(['user', 'admin']);

it('marks a notification idempotently, preserves read timestamps on read-all and deletes its own row', function () {
    $notification = app(SendNotification::class)->execute($this->notificationUser->id, 'valid', 'Título', 'Cuerpo');
    Auth::forgetGuards();
    $this->actingAs($this->notificationUser, 'web')->withSession(['session_version' => $this->notificationUser->session_version]);
    $uri = '/api/v1/notifications/'.$notification->id;
    $first = $this->postJson($uri.'/read')->assertOk()->assertJsonPath('data.id', $notification->id);
    expect(json_decode($first->getContent())->data->context)->toBeInstanceOf(stdClass::class);
    $readAt = $notification->fresh()->read_at->toISOString();
    $this->travel(1)->minutes();
    $this->postJson($uri.'/read')->assertOk()->assertExactJson($first->json());
    $this->postJson('/api/v1/notifications/read-all')->assertNoContent();
    expect($notification->fresh()->read_at->toISOString())->toBe($readAt);
    $this->getJson('/api/v1/notifications/unread-count')->assertExactJson(['data' => ['unread_count' => 0]]);
    $this->deleteJson($uri)->assertNoContent();
    expect(Notification::whereKey($notification->id)->exists())->toBeFalse();
});

it('excludes expired notifications at the boundary from all reads and mutations', function () {
    $send = app(SendNotification::class);
    $expired = $send->execute($this->notificationUser->id, 'expired', 'Caducada', 'Cuerpo', expiresAt: now()->addSecond());
    $active = $send->execute($this->notificationUser->id, 'active', 'Activa', 'Cuerpo', expiresAt: now()->addDay());
    $this->travel(1)->seconds();
    Auth::forgetGuards();
    $this->actingAs($this->notificationUser, 'web')->withSession(['session_version' => $this->notificationUser->session_version]);
    $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $active->id)->assertJsonPath('meta.unread_count', 1);
    $this->getJson('/api/v1/notifications/unread-count')->assertExactJson(['data' => ['unread_count' => 1]]);
    $this->postJson('/api/v1/notifications/'.$expired->id.'/read')->assertNotFound()->assertExactJson(['message' => 'Notificación no encontrada.']);
    $this->deleteJson('/api/v1/notifications/'.$expired->id)->assertNotFound()->assertExactJson(['message' => 'Notificación no encontrada.']);
    $missing = (string) Str::uuid7();
    $this->postJson('/api/v1/notifications/'.$missing.'/read')->assertNotFound()->assertExactJson(['message' => 'Notificación no encontrada.']);
    $this->deleteJson('/api/v1/notifications/'.$missing)->assertNotFound()->assertExactJson(['message' => 'Notificación no encontrada.']);
    $this->postJson('/api/v1/notifications/read-all')->assertNoContent();
    expect($expired->fresh()->read_at)->toBeNull()->and($active->fresh()->read_at)->not->toBeNull();
});

it('validates list filters explicitly', function (string $query) {
    Auth::forgetGuards();
    $this->actingAs($this->notificationUser, 'web')->withSession(['session_version' => $this->notificationUser->session_version]);
    $this->getJson('/api/v1/notifications?'.$query)->assertUnprocessable();
})->with(['unread=invalid', 'unread=1', 'per_page=0', 'per_page=101', 'per_page=abc', 'page=0', 'page=abc']);

it('restricts notification path parameters to UUIDs', function () {
    Auth::forgetGuards();
    $this->actingAs($this->notificationUser, 'web')->withSession(['session_version' => $this->notificationUser->session_version]);
    $this->postJson('/api/v1/notifications/invalid/read')->assertNotFound();
    $this->deleteJson('/api/v1/notifications/invalid')->assertNotFound();
});

<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;
use Platform\Events\Actions\EmitTestEvent;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Events\Models\OutboxMessage;

uses(RefreshDatabase::class);

afterEach(function () {
    $this->travelBack();
});

it('lists exact metadata without payload, applies filters and paginates in descending order', function (string $query, array $expected, int $total) {
    $admin = UserFactory::new()->admin()->create();
    Auth::forgetGuards();
    $this->actingAs($admin, 'web')->withSession(['session_version' => $admin->session_version]);
    $this->travelTo(now()->utc()->startOfSecond());
    $events = [];
    foreach (['pending', 'retrying', 'published'] as $status) {
        $this->travel(1)->seconds();
        $event = DB::transaction(fn () => app(RecordOutboxMessage::class)->execute(
            $status === 'published' ? 'platform.user.registered' : 'platform.system.test', 1, 'platform', 'user', $admin->id, ['requested_by' => $admin->id], $admin->id
        ));
        if ($status === 'retrying') {
            $event->attempts = 1;
            $event->last_error = 'RuntimeException: Fallo de prueba.';
            $event->available_at = now()->addSeconds(30);
        } elseif ($status === 'published') {
            $event->published_at = now();
            $event->attempts = 1; // Un publicado que se reintentó no aparece en retrying.
        }
        $event->save();
        $events[$status] = $event;
    }

    $response = $this->getJson('/api/v1/admin/events/outbox'.$query)->assertOk()->assertJsonPath('meta.total', $total);
    expect(array_column($response->json('data'), 'id'))->toBe(array_map(fn (string $status) => $events[$status]->id, $expected));
    foreach ($response->json('data') as $item) {
        expect(array_keys($item))->toBe([
            'id', 'event_name', 'event_version', 'producer', 'aggregate_type', 'aggregate_id', 'user_id', 'correlation_id',
            'status', 'attempts', 'last_error', 'occurred_at', 'available_at', 'published_at',
        ])->and($item)->not->toHaveKey('payload');
    }
    $response->assertJsonStructure(['data', 'meta' => ['current_page', 'per_page', 'total', 'last_page']]);
})->with([
    'all' => ['', ['published', 'retrying', 'pending'], 3],
    'pending' => ['?status=pending', ['pending'], 1],
    'retrying' => ['?status=retrying', ['retrying'], 1],
    'published' => ['?status=published', ['published'], 1],
    'exact event' => ['?event_name=platform.system.test', ['retrying', 'pending'], 2],
    'combined' => ['?status=retrying&event_name=platform.system.test', ['retrying'], 1],
    'no wildcard' => ['?event_name=platform.%25', [], 0],
    'second page' => ['?per_page=1&page=2', ['retrying'], 3],
]);

it('validates outbox filters', function (string $query, string $field) {
    $admin = UserFactory::new()->admin()->create();
    Auth::forgetGuards();
    $this->actingAs($admin, 'web')->withSession(['session_version' => $admin->session_version]);
    $this->getJson('/api/v1/admin/events/outbox?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    ['status=unknown', 'status'], ['per_page=101', 'per_page'], ['per_page=0', 'per_page'],
    ['page=0', 'page'], ['event_name[]=invalid', 'event_name'],
]);

it('requires an administrator session on both endpoints', function (string $identity) {
    if ($identity === 'user') {
        $user = UserFactory::new()->create();
        Auth::forgetGuards();
        $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    }
    $status = $identity === 'user' ? 403 : 401;
    $this->getJson('/api/v1/admin/events/outbox')->assertStatus($status);
    $this->postJson('/api/v1/admin/events/test', [])->assertStatus($status);
    expect(OutboxMessage::count())->toBe(0);
})->with(['user', 'anonymous']);

it('emits the requested test event and audits it atomically', function (?int $seconds) {
    $admin = UserFactory::new()->admin()->create();
    Auth::forgetGuards();
    $this->actingAs($admin, 'web')->withSession(['session_version' => $admin->session_version]);
    $this->travelTo(now()->utc()->startOfSecond());
    $response = $this->postJson('/api/v1/admin/events/test', $seconds === null ? [] : ['fail_for_seconds' => $seconds])->assertAccepted();
    $event = OutboxMessage::sole();
    $response->assertExactJson(['data' => ['event_id' => $event->id]]);
    expect(Str::isUuid($event->id))->toBeTrue()
        ->and($event->event_name)->toBe('platform.system.test')
        ->and($event->aggregate_type)->toBe('user')
        ->and($event->aggregate_id)->toBe($admin->id)
        ->and($event->user_id)->toBe($admin->id)
        ->and($event->payload)->toEqual([
            'requested_by' => $admin->id,
            'fail_until' => ($seconds ?? 0) === 0 ? null : now()->utc()->addSeconds($seconds)->toISOString(),
        ]);
    $audit = AuditEntry::where('action', 'events.test.emitted')->sole();
    expect($audit->actor_user_id)->toBe($admin->id)
        ->and($audit->target_id)->toBe($event->id)
        ->and($audit->metadata)->toBe(['event_id' => $event->id]);
})->with([null, 0, 600]);

it('rejects invalid test failure durations before emitting or auditing', function (mixed $seconds) {
    $admin = UserFactory::new()->admin()->create();
    Auth::forgetGuards();
    $this->actingAs($admin, 'web')->withSession(['session_version' => $admin->session_version]);
    $this->postJson('/api/v1/admin/events/test', ['fail_for_seconds' => $seconds])->assertUnprocessable()->assertJsonValidationErrors('fail_for_seconds');
    expect(OutboxMessage::count())->toBe(0)->and(AuditEntry::count())->toBe(0);
})->with([-1, 601, 1.5, 'invalid', [null]]);

it('rolls back the test event when its audit fails', function () {
    $admin = UserFactory::new()->admin()->create();
    $this->mock(RecordAuditEntry::class, function ($mock): void {
        $mock->shouldReceive('execute')->once()->andThrow(new RuntimeException('Fallo de auditoría.'));
    });
    expect(fn () => app(EmitTestEvent::class)->execute($admin))->toThrow(RuntimeException::class);
    expect(OutboxMessage::count())->toBe(0)->and(AuditEntry::count())->toBe(0);
});

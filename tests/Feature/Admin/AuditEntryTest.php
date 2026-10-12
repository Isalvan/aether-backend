<?php

use Database\Factories\InvitationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = UserFactory::new()->admin()->create();
    $this->otherActor = UserFactory::new()->create();
    $this->target = UserFactory::new()->create();
    $this->invitation = InvitationFactory::new()->create();
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);
    $record = app(RecordAuditEntry::class);

    $this->travelTo(Carbon::parse('2026-10-12T10:00:00Z'));
    $this->entries = [
        'first' => $record->execute('identity.user.disabled', $this->admin, $this->target, ['from' => 'active'], ipAddress: '192.0.2.10'),
    ];
    $this->travelTo(Carbon::parse('2026-10-12T11:00:00Z'));
    $this->entries['second'] = $record->execute('identity.user.enabled', $this->otherActor, $this->target, result: 'failure');
    $this->travelTo(Carbon::parse('2026-10-12T12:00:00Z'));
    $this->entries['third'] = $record->execute('identity.invitation.created', target: $this->invitation, metadata: ['expires_in_days' => 7]);
    $this->entries['fourth'] = $record->execute('identity.user.disabled', $this->admin, $this->invitation);
});

afterEach(function () {
    $this->travelBack();
    DB::disableQueryLog();
});

it('applies every audit filter', function (string $field, string $value, array $expected) {
    $values = [
        'admin' => $this->admin->id,
        'user_type' => $this->target->getMorphClass(),
        'invitation_type' => $this->invitation->getMorphClass(),
        'target' => $this->target->id,
    ];
    $query = http_build_query([$field => $values[$value] ?? $value]);
    $response = $this->getJson('/api/v1/admin/audit?'.$query)->assertOk()->assertJsonCount(count($expected), 'data');
    $expectedIds = array_map(fn (string $key) => $this->entries[$key]->id, $expected);
    $actualIds = array_column($response->json('data'), 'id');
    sort($expectedIds);
    sort($actualIds);
    expect($actualIds)->toBe($expectedIds);
})->with([
    'exact action' => ['action', 'identity.user.disabled', ['first', 'fourth']],
    'action prefix' => ['action', 'identity.user.', ['first', 'second', 'fourth']],
    'partial action without dot is exact' => ['action', 'identity.user', []],
    'literal wildcard prefix' => ['action', 'identity.%.', []],
    'actor uuid' => ['actor_user_id', 'admin', ['first', 'fourth']],
    'user actors' => ['actor_type', 'user', ['first', 'second', 'fourth']],
    'system actors' => ['actor_type', 'system', ['third']],
    'user target type' => ['target_type', 'user_type', ['first', 'second']],
    'invitation target type' => ['target_type', 'invitation_type', ['third', 'fourth']],
    'target uuid' => ['target_id', 'target', ['first', 'second']],
    'success result' => ['result', 'success', ['first', 'third', 'fourth']],
    'failure result' => ['result', 'failure', ['second']],
    'inclusive from' => ['from', '2026-10-12T11:00:00Z', ['second', 'third', 'fourth']],
    'inclusive to alone' => ['to', '2026-10-12T11:00:00Z', ['first', 'second']],
    'from with local offset' => ['from', '2026-10-12T13:00:00+02:00', ['second', 'third', 'fourth']],
]);

it('combines filters with an inclusive date range', function () {
    $query = http_build_query([
        'action' => 'identity.user.',
        'actor_type' => 'user',
        'actor_user_id' => $this->admin->id,
        'target_type' => $this->target->getMorphClass(),
        'target_id' => $this->target->id,
        'result' => 'success',
        'from' => '2026-10-12T10:00:00Z',
        'to' => '2026-10-12T11:00:00Z',
    ]);
    $this->getJson('/api/v1/admin/audit?'.$query)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->entries['first']->id);
    $this->getJson('/api/v1/admin/audit?'.http_build_query([
        'from' => '2026-10-12T11:00:00Z', 'to' => '2026-10-12T11:00:00Z',
    ]))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->entries['second']->id);
});

it('validates audit filters', function (array $filters, string $field) {
    $this->getJson('/api/v1/admin/audit?'.http_build_query($filters))->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'invalid actor uuid' => [['actor_user_id' => 'invalid'], 'actor_user_id'],
    'invalid target uuid' => [['target_id' => 'invalid'], 'target_id'],
    'invalid actor type' => [['actor_type' => 'robot'], 'actor_type'],
    'invalid result' => [['result' => 'unknown'], 'result'],
    'array action' => [['action' => ['identity.user.']], 'action'],
    'array target type' => [['target_type' => ['user']], 'target_type'],
    'non ISO date' => [['from' => 'yesterday'], 'from'],
    'date without time zone' => [['from' => '2026-10-12T11:00:00'], 'from'],
    'invalid to' => [['to' => 'invalid'], 'to'],
    'reversed range' => [['from' => '2026-10-12T12:00:00Z', 'to' => '2026-10-12T11:00:00Z'], 'to'],
    'zero per page' => [['per_page' => 0], 'per_page'],
    'too many per page' => [['per_page' => 101], 'per_page'],
    'invalid page' => [['page' => 0], 'page'],
]);

it('orders by descending creation date and UUID and paginates consistently', function () {
    $tied = [$this->entries['third']->id, $this->entries['fourth']->id];
    rsort($tied);
    $expected = [...$tied, $this->entries['second']->id, $this->entries['first']->id];
    $response = $this->getJson('/api/v1/admin/audit')->assertOk()->assertJsonPath('meta.total', 4);
    expect(array_column($response->json('data'), 'id'))->toBe($expected);
    $firstPage = $this->getJson('/api/v1/admin/audit?per_page=2')->assertOk()
        ->assertJsonPath('meta.per_page', 2)->assertJsonPath('meta.current_page', 1)->assertJsonPath('meta.last_page', 2);
    expect(array_column($firstPage->json('data'), 'id'))->toBe($tied);
    $secondPage = $this->getJson('/api/v1/admin/audit?per_page=2&page=2')->assertOk()->assertJsonPath('meta.current_page', 2);
    expect(array_column($secondPage->json('data'), 'id'))->toBe(array_slice($expected, 2));
});

it('returns the full entry and only the public actor fields without auditing reads', function () {
    $entry = $this->entries['first'];
    $before = AuditEntry::count();
    $this->getJson('/api/v1/admin/audit')->assertOk();
    $response = $this->getJson('/api/v1/admin/audit/'.$entry->id)->assertOk()->assertExactJson([
        'entry' => [
            'id' => $entry->id,
            'action' => 'identity.user.disabled',
            'result' => 'success',
            'actor_type' => 'user',
            'actor_user_id' => $this->admin->id,
            'actor' => ['id' => $this->admin->id, 'name' => $this->admin->name, 'email' => $this->admin->email],
            'target_type' => $this->target->getMorphClass(),
            'target_id' => $this->target->id,
            'metadata' => ['from' => 'active'],
            'ip_address' => '192.0.2.10',
            'created_at' => $entry->created_at->toISOString(),
        ],
    ]);
    expect($response->json('entry.actor'))->not->toHaveKey('password')->not->toHaveKey('session_version')
        ->and(AuditEntry::count())->toBe($before);
    $this->getJson('/api/v1/admin/audit/'.$this->entries['third']->id)->assertOk()->assertJsonPath('entry.actor', null);
    $emptyMetadata = $this->getJson('/api/v1/admin/audit/'.$this->entries['fourth']->id)->assertOk();
    expect($emptyMetadata->getContent())->toContain('"metadata":{}');
});

it('includes soft deleted actors in lists and details', function () {
    $this->otherActor->delete();
    $entry = $this->entries['second'];
    $this->getJson('/api/v1/admin/audit/'.$entry->id)->assertOk()
        ->assertJsonPath('entry.actor.id', $this->otherActor->id)->assertJsonPath('entry.actor.email', $this->otherActor->email);
    $this->getJson('/api/v1/admin/audit?actor_user_id='.$this->otherActor->id)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.actor.id', $this->otherActor->id);
});

it('eager loads all actors in a single relationship query', function () {
    DB::enableQueryLog();
    $this->getJson('/api/v1/admin/audit')->assertOk()->assertJsonCount(4, 'data');
    $actorQueries = array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], '"users"') && str_contains($query['query'], ' in ('));
    expect(count($actorQueries))->toBe(1);
});

it('returns JSON 404 for absent or malformed audit identifiers', function (string $id) {
    $this->getJson('/api/v1/admin/audit/'.$id)->assertNotFound()->assertJsonStructure(['message']);
})->with([fn () => (string) Str::uuid7(), 'invalid-uuid']);

it('does not expose audit write endpoints', function (string $method, string $suffix) {
    $uri = '/api/v1/admin/audit'.($suffix === 'entry' ? '/'.$this->entries['first']->id : '');
    $this->json($method, $uri, ['action' => 'modified'])->assertStatus(405);
    expect(AuditEntry::count())->toBe(4)->and($this->entries['first']->fresh()->action)->toBe('identity.user.disabled');
})->with([['POST', ''], ['PUT', 'entry'], ['PATCH', 'entry'], ['DELETE', 'entry']]);

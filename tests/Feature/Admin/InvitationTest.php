<?php

use Database\Factories\InvitationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Actions\CreateInvitation;
use Platform\Identity\Actions\RevokeInvitation;
use Platform\Identity\Actions\ValidateInvitation;
use Platform\Identity\Models\Invitation;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = UserFactory::new()->admin()->create();
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => $this->admin->session_version]);
});

afterEach(function () {
    $this->travelBack();
});

it('returns a registration token only at creation and never exposes its hash', function () {
    $response = $this->postJson('/api/v1/admin/invitations', ['email' => 'invite@example.test', 'expires_in_days' => 3])
        ->assertCreated()->assertJsonPath('invitation.state', 'pending')
        ->assertJsonPath('invitation.invited_by_user_id', $this->admin->id);
    $token = $response->json('token');
    $invitation = Invitation::findOrFail($response->json('invitation.id'));

    expect($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and($response->json('invitation'))->not->toHaveKey('token_hash');
    $listing = $this->getJson('/api/v1/admin/invitations')->assertOk();
    expect($listing->getContent())->not->toContain($token)->not->toContain($invitation->token_hash)
        ->and($listing->json('data.0'))->not->toHaveKey('token_hash')->not->toHaveKey('token');

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Invitado',
        'email' => 'invite@example.test',
        'password' => 'a-very-secure-password',
        'invitation_token' => $token,
    ])->assertCreated()->assertJsonPath('user.email', 'invite@example.test');
    expect($invitation->fresh()->isAccepted())->toBeTrue();
});

it('rejects existing accounts including disabled accounts', function (bool $disabled) {
    $factory = UserFactory::new();
    if ($disabled) {
        $factory = $factory->disabled();
    }
    $factory->create(['email' => 'existing@example.test']);

    $this->postJson('/api/v1/admin/invitations', ['email' => 'EXISTING@example.test'])->assertConflict()->assertJsonStructure(['message']);
    expect(Invitation::count())->toBe(0)->and(AuditEntry::count())->toBe(0);
})->with([false, true]);

it('allows an invitation for a soft deleted account email', function () {
    UserFactory::new()->create(['email' => 'deleted@example.test'])->delete();

    $this->postJson('/api/v1/admin/invitations', ['email' => 'deleted@example.test'])->assertCreated();
});

it('validates invitation input', function (array $data, string $field) {
    $this->postJson('/api/v1/admin/invitations', $data)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Invitation::count())->toBe(0)->and(AuditEntry::count())->toBe(0);
})->with([
    'missing email' => [[], 'email'],
    'invalid email' => [['email' => 'invalid'], 'email'],
    'zero days' => [['email' => 'invite@example.test', 'expires_in_days' => 0], 'expires_in_days'],
    'too many days' => [['email' => 'invite@example.test', 'expires_in_days' => 31], 'expires_in_days'],
    'fractional days' => [['email' => 'invite@example.test', 'expires_in_days' => 1.5], 'expires_in_days'],
    'null days' => [['email' => 'invite@example.test', 'expires_in_days' => null], 'expires_in_days'],
]);

it('accepts both expiration limits and the configured default', function (?int $days) {
    $this->travelTo(Carbon::parse('2026-10-12T12:00:00Z'));
    $data = ['email' => 'limits@example.test'];
    if ($days !== null) {
        $data['expires_in_days'] = $days;
    }
    $this->postJson('/api/v1/admin/invitations', $data)->assertCreated();
    expect(Invitation::firstOrFail()->expires_at->equalTo(now()->addDays($days ?? (int) config('platform.invitations.ttl_days', 7))))->toBeTrue();
})->with([[1], [30], [null]]);

it('supersedes unconsumed invitations and audits both changes with the administrator and IP', function (bool $expired) {
    $previous = InvitationFactory::new()->create([
        'email' => 'repeat@example.test',
        'expires_at' => $expired ? now()->subDay() : now()->addDay(),
    ]);
    $response = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
        ->postJson('/api/v1/admin/invitations', ['email' => 'REPEAT@example.test', 'expires_in_days' => 2])->assertCreated();
    $current = Invitation::findOrFail($response->json('invitation.id'));
    expect($previous->fresh()->isRevoked())->toBeTrue()->and($current->isPending())->toBeTrue()
        ->and(app(ValidateInvitation::class)->execute($response->json('token'), $current->email)?->id)->toBe($current->id);

    $revoked = AuditEntry::where('action', 'identity.invitation.revoked')->sole();
    $created = AuditEntry::where('action', 'identity.invitation.created')->sole();
    expect($revoked->target_id)->toBe($previous->id)->and($revoked->metadata)->toBe(['reason' => 'superseded'])
        ->and($created->target_id)->toBe($current->id)->and($created->metadata)->toBe(['expires_in_days' => 2]);
    foreach ([$revoked, $created] as $entry) {
        expect($entry->actor_user_id)->toBe($this->admin->id)->and($entry->actor_type)->toBe('user')
            ->and($entry->ip_address)->toBe('192.0.2.10')->and($entry->target_type)->toBe($current->getMorphClass())
            ->and($entry->result)->toBe('success')
            ->and(json_encode($entry->metadata))->not->toContain($current->email)->not->toContain($response->json('token'))->not->toContain($current->token_hash);
    }
})->with([false, true]);

it('audits the invitation command as the system including superseded invitations', function () {
    Artisan::call('aether:invite', ['email' => 'console@example.test', '--days' => 4]);
    Artisan::call('aether:invite', ['email' => 'console@example.test', '--days' => 5]);

    expect(AuditEntry::count())->toBe(3);
    foreach (AuditEntry::all() as $entry) {
        expect($entry->actor_type)->toBe('system')->and($entry->actor_user_id)->toBeNull()->and($entry->ip_address)->toBeNull()
            ->and(array_keys($entry->metadata))->toBe($entry->action === 'identity.invitation.created' ? ['expires_in_days'] : ['reason']);
    }
});

it('revokes a pending invitation once and audits the administrator and IP', function () {
    $invitation = InvitationFactory::new()->create();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
        ->deleteJson('/api/v1/admin/invitations/'.$invitation->id)->assertNoContent();
    $this->deleteJson('/api/v1/admin/invitations/'.$invitation->id)->assertNoContent();
    expect($invitation->fresh()->isRevoked())->toBeTrue();
    $entry = AuditEntry::sole();
    expect($entry->action)->toBe('identity.invitation.revoked')->and($entry->target_id)->toBe($invitation->id)
        ->and($entry->actor_user_id)->toBe($this->admin->id)->and($entry->ip_address)->toBe('192.0.2.10')
        ->and($entry->metadata)->toBe([]);
});

it('leaves an expired invitation unchanged without additional audit', function () {
    $invitation = InvitationFactory::new()->create(['expires_at' => now()->subDay()]);
    $this->deleteJson('/api/v1/admin/invitations/'.$invitation->id)->assertNoContent();
    $this->deleteJson('/api/v1/admin/invitations/'.$invitation->id)->assertNoContent();
    expect($invitation->fresh()->revoked_at)->toBeNull()->and(AuditEntry::count())->toBe(0);
});

it('leaves an already revoked invitation unchanged without additional audit', function () {
    $revokedAt = now()->subDay()->startOfSecond();
    $invitation = InvitationFactory::new()->create(['revoked_at' => $revokedAt]);
    $this->deleteJson('/api/v1/admin/invitations/'.$invitation->id)->assertNoContent();
    expect($invitation->fresh()->revoked_at->equalTo($revokedAt))->toBeTrue()->and(AuditEntry::count())->toBe(0);
});

it('rejects revoking accepted invitations even if also revoked or expired', function () {
    $invitation = InvitationFactory::new()->create(['accepted_at' => now(), 'revoked_at' => now(), 'expires_at' => now()->subDay()]);
    $this->deleteJson('/api/v1/admin/invitations/'.$invitation->id)->assertConflict()->assertJsonStructure(['message']);
    expect(AuditEntry::count())->toBe(0);
});

it('returns JSON 404 for missing or malformed invitation IDs', function (string $id) {
    $this->deleteJson('/api/v1/admin/invitations/'.$id)->assertNotFound()->assertJsonStructure(['message']);
})->with([fn () => (string) Str::uuid7(), 'invalid-uuid']);

it('filters exactly by derived state including precedence and the expiration boundary', function (string $state) {
    $this->travelTo(Carbon::parse('2026-10-12T12:00:00Z'));
    $pending = InvitationFactory::new()->create(['expires_at' => now()->addSecond()]);
    $expired = InvitationFactory::new()->create(['expires_at' => now()]);
    $revoked = InvitationFactory::new()->create(['revoked_at' => now(), 'expires_at' => now()->subDay()]);
    $accepted = InvitationFactory::new()->create(['accepted_at' => now(), 'revoked_at' => now(), 'expires_at' => now()->subDay()]);
    $expected = ['pending' => $pending, 'expired' => $expired, 'revoked' => $revoked, 'accepted' => $accepted];

    $this->getJson('/api/v1/admin/invitations?state='.$state)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $expected[$state]->id)->assertJsonPath('data.0.state', $state);
    $listing = $this->getJson('/api/v1/admin/invitations')->assertOk();
    foreach ($listing->json('data') as $row) {
        expect($expected[$row['state']]->id)->toBe($row['id']);
    }
})->with(['pending', 'accepted', 'revoked', 'expired']);

it('searches a literal substring and paginates in descending creation order', function () {
    $first = InvitationFactory::new()->create(['email' => 'first@example.test', 'created_at' => now()->subDays(2)]);
    $second = InvitationFactory::new()->create(['email' => 'second@example.test', 'created_at' => now()->subDay()]);
    InvitationFactory::new()->create(['email' => 'elsewhere@other.test']);
    $this->getJson('/api/v1/admin/invitations?search=EXAMPLE&per_page=1&page=1')->assertOk()
        ->assertJsonPath('data.0.id', $second->id)->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2);
    $this->getJson('/api/v1/admin/invitations?search=example&per_page=1&page=2')->assertOk()
        ->assertJsonPath('data.0.id', $first->id)->assertJsonPath('meta.current_page', 2);
    $this->getJson('/api/v1/admin/invitations?search=%25')->assertOk()->assertJsonCount(0, 'data');
});

it('validates invitation filters', function (string $query, string $field) {
    $this->getJson('/api/v1/admin/invitations?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    ['state=unknown', 'state'], ['per_page=0', 'per_page'], ['per_page=101', 'per_page'], ['page=0', 'page'], ['search[]=x', 'search'],
]);

it('rolls back supersession and creation when recording audit fails', function () {
    $previous = InvitationFactory::new()->create(['email' => 'rollback@example.test']);
    $this->mock(RecordAuditEntry::class, function ($mock) {
        $mock->shouldReceive('execute')->once()->andThrow(new RuntimeException('Audit unavailable'));
    });
    expect(fn () => app(CreateInvitation::class)->execute('rollback@example.test'))->toThrow(RuntimeException::class);
    expect($previous->fresh()->revoked_at)->toBeNull()->and(Invitation::count())->toBe(1)->and(AuditEntry::count())->toBe(0);
});

it('rolls back explicit revocation when recording audit fails', function () {
    $invitation = InvitationFactory::new()->create();
    $this->mock(RecordAuditEntry::class, function ($mock) {
        $mock->shouldReceive('execute')->once()->andThrow(new RuntimeException('Audit unavailable'));
    });
    expect(fn () => app(RevokeInvitation::class)->execute($invitation))->toThrow(RuntimeException::class);
    expect($invitation->fresh()->revoked_at)->toBeNull()->and(AuditEntry::count())->toBe(0);
});

it('rolls back a newly inserted invitation when its creation audit fails', function () {
    $this->mock(RecordAuditEntry::class, function ($mock) {
        $mock->shouldReceive('execute')->once()->andThrow(new RuntimeException('Audit unavailable'));
    });
    expect(fn () => app(CreateInvitation::class)->execute('rollback-new@example.test'))->toThrow(RuntimeException::class);
    expect(Invitation::count())->toBe(0)->and(AuditEntry::count())->toBe(0);
});

it('checks persisted acceptance before revoking a stale invitation model', function () {
    $invitation = InvitationFactory::new()->create();
    Invitation::whereKey($invitation->id)->update(['accepted_at' => now()]);
    expect(fn () => app(RevokeInvitation::class)->execute($invitation))->toThrow(InvalidArgumentException::class);
    expect($invitation->fresh()->revoked_at)->toBeNull()->and(AuditEntry::count())->toBe(0);
});

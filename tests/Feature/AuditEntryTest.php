<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

it('records a user action against a target', function () {
    $actor = UserFactory::new()->create();
    $target = UserFactory::new()->create();

    $entry = app(RecordAuditEntry::class)->execute('identity.user.disabled', $actor, $target, ['from' => 'active']);

    expect($entry->actor_type)->toBe('user')
        ->and($entry->actor_user_id)->toBe($actor->id)
        ->and($entry->target_id)->toBe($target->id)
        ->and($entry->fresh()->metadata)->toBe(['from' => 'active'])
        ->and($entry->fresh()->result)->toBe('success');
});

it('records system actions without an actor', function () {
    $entry = app(RecordAuditEntry::class)->execute('identity.admin.granted');

    expect($entry->actor_type)->toBe('system')->and($entry->actor_user_id)->toBeNull();
});

it('refuses metadata that could carry secrets', function (string $key) {
    app(RecordAuditEntry::class)->execute('identity.user.updated', metadata: [$key => 'x']);
})->with(['password', 'invitation_token', 'client_secret'])->throws(InvalidArgumentException::class);

it('keeps audit entries immutable', function () {
    $entry = app(RecordAuditEntry::class)->execute('identity.admin.granted');

    expect(fn () => $entry->update(['action' => 'otra']))->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class)
        ->and(AuditEntry::count())->toBe(1);
});

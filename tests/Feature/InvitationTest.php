<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Platform\Identity\Actions\AcceptInvitation;
use Platform\Identity\Actions\CreateInvitation;
use Platform\Identity\Actions\RevokeInvitation;
use Platform\Identity\Actions\ValidateInvitation;
use Platform\Identity\Models\Invitation;

uses(RefreshDatabase::class);

it('creates an invitation, normalizes email, and stores sha256 hash without original token', function () {
    $action = app(CreateInvitation::class);
    $result = $action->execute('   INVITED.USER@Aether.Local   ');

    /** @var Invitation $invitation */
    $invitation = $result['invitation'];
    $token = $result['token'];

    expect($invitation->email)->toBe('invited.user@aether.local')
        ->and(strlen($token))->toBeGreaterThanOrEqual(32)
        ->and($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and($invitation->token_hash)->not()->toBe($token)
        ->and($invitation->isPending())->toBeTrue();
});

it('revokes previous pending invitations when a new one is created for the same email', function () {
    $action = app(CreateInvitation::class);

    $firstResult = $action->execute('user@aether.local');
    $firstInvitation = $firstResult['invitation'];

    expect($firstInvitation->isPending())->toBeTrue();

    $secondResult = $action->execute('USER@AETHER.LOCAL');
    $secondInvitation = $secondResult['invitation'];

    $firstInvitation->refresh();

    expect($firstInvitation->isRevoked())->toBeTrue()
        ->and($secondInvitation->isPending())->toBeTrue();
});

it('validates a pending invitation correctly', function () {
    $createAction = app(CreateInvitation::class);
    $validateAction = app(ValidateInvitation::class);

    $result = $createAction->execute('user@aether.local');

    $validInvitation = $validateAction->execute($result['token'], 'user@aether.local');
    expect($validInvitation)->not()->toBeNull()
        ->and($validInvitation->id)->toBe($result['invitation']->id);

    // Reject wrong token
    expect($validateAction->execute('invalid-token-string', 'user@aether.local'))->toBeNull();

    // Reject wrong email
    expect($validateAction->execute($result['token'], 'other@aether.local'))->toBeNull();
});

it('rejects expired invitations', function () {
    Carbon::setTestNow(now());

    $createAction = app(CreateInvitation::class);
    $validateAction = app(ValidateInvitation::class);

    $result = $createAction->execute('user@aether.local', expirationDays: 7);

    // Travel 8 days into the future
    Carbon::setTestNow(now()->addDays(8));

    expect($result['invitation']->fresh()->isExpired())->toBeTrue()
        ->and($validateAction->execute($result['token'], 'user@aether.local'))->toBeNull();
});

it('accepts an invitation transactionally for matching user', function () {
    $createAction = app(CreateInvitation::class);
    $acceptAction = app(AcceptInvitation::class);

    $result = $createAction->execute('user@aether.local');

    $user = UserFactory::new()->create(['email' => 'user@aether.local']);

    $acceptedInvitation = $acceptAction->execute($result['token'], $user);

    expect($acceptedInvitation->isAccepted())->toBeTrue()
        ->and($acceptedInvitation->accepted_by_user_id)->toBe($user->id);
});

it('does not consume an invitation twice', function () {
    $createAction = app(CreateInvitation::class);
    $acceptAction = app(AcceptInvitation::class);

    $result = $createAction->execute('twice@aether.local');
    $user = UserFactory::new()->create(['email' => 'twice@aether.local']);

    $acceptAction->execute($result['token'], $user);

    expect(fn () => $acceptAction->execute($result['token'], $user))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects consuming an invitation for a disabled account', function () {
    $result = app(CreateInvitation::class)->execute('disabled@aether.local');
    $user = UserFactory::new()->disabled()->create(['email' => 'disabled@aether.local']);

    expect(fn () => app(AcceptInvitation::class)->execute($result['token'], $user))
        ->toThrow(InvalidArgumentException::class);
});

it('prevents consuming an invitation with a non-matching user email', function () {
    $createAction = app(CreateInvitation::class);
    $acceptAction = app(AcceptInvitation::class);

    $result = $createAction->execute('user@aether.local');

    $differentUser = UserFactory::new()->create(['email' => 'different@aether.local']);

    expect(fn () => $acceptAction->execute($result['token'], $differentUser))
        ->toThrow(InvalidArgumentException::class);
});

it('revokes an invitation idempotently', function () {
    $createAction = app(CreateInvitation::class);
    $revokeAction = app(RevokeInvitation::class);

    $result = $createAction->execute('user@aether.local');
    $invitation = $result['invitation'];

    expect($invitation->isRevoked())->toBeFalse();

    $revokedInvitation = $revokeAction->execute($invitation);
    expect($revokedInvitation->isRevoked())->toBeTrue();

    // Idempotent call
    $revokedAgain = $revokeAction->execute($revokedInvitation);
    expect($revokedAgain->isRevoked())->toBeTrue();
});

it('runs aether:invite artisan command and displays sensitive token', function () {
    Artisan::call('aether:invite', ['email' => 'cli.user@aether.local']);

    $output = Artisan::output();

    expect($output)->toContain('cli.user@aether.local')
        ->and(Invitation::where('email', 'cli.user@aether.local')->exists())->toBeTrue();
});

<?php

use Database\Factories\InvitationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Socialite\Two\User as GoogleUser;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Actions\LinkGoogleIdentity;
use Platform\Identity\Actions\ResolveGoogleCallback;
use Platform\Identity\Actions\UnlinkGoogleIdentity;
use Platform\Identity\Exceptions\GoogleAuthException;
use Platform\Identity\Models\User;
use Platform\Identity\Models\UserIdentity;

uses(RefreshDatabase::class);

it('rolls back account creation and invitation consumption if the Google audit fails', function () {
    $token = str_repeat('i', 64);
    $invitation = InvitationFactory::new()->create(['email' => 'google@example.test', 'token_hash' => hash('sha256', $token)]);
    $this->mock(RecordAuditEntry::class, function ($mock): void {
        $mock->shouldReceive('execute')->once()->andThrow(new RuntimeException('Fallo de auditoría simulado.'));
    });
    $profile = (new GoogleUser)->map(['id' => 'rollback-subject', 'email' => 'google@example.test', 'name' => 'Usuario']);
    $profile->user = ['email_verified' => true];

    expect(fn () => app(ResolveGoogleCallback::class)->execute($profile, 'register', $token, null, null))
        ->toThrow(RuntimeException::class, 'Fallo de auditoría simulado.');

    expect(User::count())->toBe(0)->and(UserIdentity::count())->toBe(0)
        ->and($invitation->fresh()->isPending())->toBeTrue()->and(AuditEntry::count())->toBe(0);
});

it('rolls back linking or unlinking if the audit fails', function (string $operation) {
    $user = UserFactory::new()->create();
    if ($operation === 'unlink') {
        $user->identities()->create([
            'provider' => UserIdentity::PROVIDER_GOOGLE,
            'provider_subject' => 'rollback-subject',
            'linked_at' => now(),
        ]);
    }
    $this->mock(RecordAuditEntry::class, function ($mock): void {
        $mock->shouldReceive('execute')->once()->andThrow(new RuntimeException('Fallo de auditoría simulado.'));
    });

    expect(function () use ($operation, $user): void {
        if ($operation === 'link') {
            app(LinkGoogleIdentity::class)->execute($user, 'rollback-subject', 'google@example.test', $user->session_version);
        } else {
            app(UnlinkGoogleIdentity::class)->execute($user);
        }
    })->toThrow(RuntimeException::class, 'Fallo de auditoría simulado.');

    expect(UserIdentity::count())->toBe($operation === 'unlink' ? 1 : 0)->and(AuditEntry::count())->toBe(0);
})->with(['link', 'unlink']);

it('translates both real identity unique constraint violations after the preliminary check', function (string $operation, string $constraint) {
    $user = UserFactory::new()->create(['email' => 'local@example.test']);
    $competitor = UserFactory::new()->create();
    $token = str_repeat('i', 64);
    $invitation = InvitationFactory::new()->create(['email' => 'google@example.test', 'token_hash' => hash('sha256', $token)]);
    $profile = (new GoogleUser)->map(['id' => 'racing-subject', 'email' => 'google@example.test', 'name' => 'Usuario']);
    $profile->user = ['email_verified' => true];

    // Insertar un conflicto entre la comprobación y el INSERT ejercita los índices reales
    // y la traducción de QueryException; no simula la planificación de dos conexiones.
    // Registrar primero los eventos del modelo (incluido UUIDv7) en el dispatcher original.
    new UserIdentity;
    $dispatcher = UserIdentity::getEventDispatcher();
    UserIdentity::setEventDispatcher(clone $dispatcher);
    UserIdentity::creating(function (UserIdentity $identity) use ($competitor, $constraint): void {
        DB::table('user_identities')->insert([
            'id' => (string) Str::uuid7(),
            'user_id' => $constraint === 'subject' ? $competitor->id : $identity->user_id,
            'provider' => UserIdentity::PROVIDER_GOOGLE,
            'provider_subject' => $constraint === 'subject' ? $identity->provider_subject : 'another-racing-subject',
            'linked_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    try {
        try {
            if ($operation === 'link') {
                app(LinkGoogleIdentity::class)->execute($user, 'racing-subject', 'google@example.test', $user->session_version);
            } else {
                app(ResolveGoogleCallback::class)->execute($profile, 'register', $token, null, null);
            }
            $this->fail('Se esperaba el rechazo del conflicto de identidad.');
        } catch (GoogleAuthException $exception) {
            expect($exception->errorCode)->toBe('already_linked');
        }
    } finally {
        UserIdentity::setEventDispatcher($dispatcher);
    }

    expect(User::count())->toBe(2)->and(UserIdentity::count())->toBe(0)
        ->and($invitation->fresh()->isPending())->toBeTrue()->and(AuditEntry::count())->toBe(0);
})->with(['link', 'register'])->with(['subject', 'account']);

it('translates a real email uniqueness race and rolls back registration', function () {
    $token = str_repeat('i', 64);
    $invitation = InvitationFactory::new()->create(['email' => 'google@example.test', 'token_hash' => hash('sha256', $token)]);
    $profile = (new GoogleUser)->map(['id' => 'racing-subject', 'email' => 'google@example.test', 'name' => 'Usuario']);
    $profile->user = ['email_verified' => true];
    new User;
    $dispatcher = User::getEventDispatcher();
    User::setEventDispatcher(clone $dispatcher);
    User::creating(function (User $user): void {
        DB::table('users')->insert([
            'id' => (string) Str::uuid7(),
            'name' => 'Cuenta concurrente',
            'email' => $user->email,
            'status' => 'active',
            'role' => 'user',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    try {
        try {
            app(ResolveGoogleCallback::class)->execute($profile, 'register', $token, null, null);
            $this->fail('Se esperaba el rechazo del correo en uso.');
        } catch (GoogleAuthException $exception) {
            expect($exception->errorCode)->toBe('not_allowed');
        }
    } finally {
        User::setEventDispatcher($dispatcher);
    }

    expect(User::count())->toBe(0)->and(UserIdentity::count())->toBe(0)
        ->and($invitation->fresh()->isPending())->toBeTrue()->and(AuditEntry::count())->toBe(0);
});

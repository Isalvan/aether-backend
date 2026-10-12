<?php

use Database\Factories\UserFactory;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Actions\ChangePassword;
use Platform\Identity\Actions\CompletePasswordReset;
use Platform\Identity\Actions\IssuePasswordReset;
use Platform\Identity\Actions\RevokeOtherSessions;

uses(RefreshDatabase::class);

it('rolls back password actions and token changes when audit fails', function (string $operation) {
    $user = UserFactory::new()->create(['password' => 'old-secure-password']);
    $admin = UserFactory::new()->admin()->create();
    $issued = app(IssuePasswordReset::class)->execute($user, $admin);
    $oldHash = $user->getAuthPassword();
    $oldRememberToken = $user->remember_token;
    $oldToken = DB::table('password_reset_tokens')->where('email', $user->email)->value('token');
    $auditCount = AuditEntry::count();
    $this->mock(RecordAuditEntry::class, function ($mock) {
        $mock->shouldReceive('execute')->once()->andThrow(new RuntimeException('Fallo de auditoría simulado.'));
    });

    $execute = match ($operation) {
        'cambio' => fn () => app(ChangePassword::class)->execute($user, $user->session_version, 'new-secure-password', 'old-secure-password'),
        'sesiones' => fn () => app(RevokeOtherSessions::class)->execute($user, $user->session_version),
        'emisión' => fn () => app(IssuePasswordReset::class)->execute($user, $admin),
        'restablecimiento' => fn () => app(CompletePasswordReset::class)->execute($user->email, $issued['token'], 'reset-secure-password'),
    };
    expect($execute)->toThrow(RuntimeException::class, 'Fallo de auditoría simulado.');
    expect($user->fresh()->getAuthPassword())->toBe($oldHash)
        ->and($user->fresh()->remember_token)->toBe($oldRememberToken)
        ->and($user->fresh()->session_version)->toBe(0)
        ->and(DB::table('password_reset_tokens')->where('email', $user->email)->value('token'))->toBe($oldToken)
        ->and(AuditEntry::count())->toBe($auditCount);
})->with(['cambio', 'sesiones', 'emisión', 'restablecimiento']);

it('rejects a stale session under the account lock without mutation or audit', function (string $operation) {
    $user = UserFactory::new()->create(['password' => 'old-secure-password']);
    $admin = UserFactory::new()->admin()->create();
    app(IssuePasswordReset::class)->execute($user, $admin);
    $sessionVersion = $user->session_version;
    $oldHash = $user->getAuthPassword();
    $oldRememberToken = $user->remember_token;
    $oldToken = DB::table('password_reset_tokens')->where('email', $user->email)->value('token');
    $auditCount = AuditEntry::count();
    DB::table('users')->where('id', $user->id)->increment('session_version');
    $this->mock(RecordAuditEntry::class, function ($mock) {
        $mock->shouldNotReceive('execute');
    });

    $execute = match ($operation) {
        'cambio' => fn () => app(ChangePassword::class)->execute($user, $sessionVersion, 'new-secure-password', 'old-secure-password'),
        'sesiones' => fn () => app(RevokeOtherSessions::class)->execute($user, $sessionVersion),
    };

    expect($execute)->toThrow(AuthenticationException::class, 'Unauthenticated.');
    expect($user->fresh()->session_version)->toBe($sessionVersion + 1)
        ->and($user->fresh()->getAuthPassword())->toBe($oldHash)
        ->and($user->fresh()->remember_token)->toBe($oldRememberToken)
        ->and(DB::table('password_reset_tokens')->where('email', $user->email)->value('token'))->toBe($oldToken)
        ->and(AuditEntry::count())->toBe($auditCount);
})->with(['cambio', 'sesiones']);

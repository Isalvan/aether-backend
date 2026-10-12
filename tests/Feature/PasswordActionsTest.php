<?php

use Database\Factories\UserFactory;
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
        'cambio' => fn () => app(ChangePassword::class)->execute($user, 'new-secure-password', 'old-secure-password'),
        'sesiones' => fn () => app(RevokeOtherSessions::class)->execute($user),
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

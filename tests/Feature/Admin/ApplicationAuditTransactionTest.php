<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Applications\Actions\CreateApplication;
use Platform\Applications\Actions\GrantApplicationAccess;
use Platform\Applications\Actions\RevokeApplicationAccess;
use Platform\Applications\Actions\UpdateApplication;
use Platform\Applications\Models\Application;
use Platform\Applications\Models\UserApplication;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

it('rolls back the business write if audit fails', function (string $operation) {
    $actor = UserFactory::new()->admin()->create();
    $user = UserFactory::new()->create();
    $application = ApplicationFactory::new()->create(['name' => 'Original']);
    $assignment = $operation === 'revoke' ? UserApplicationFactory::new()->granted()->activated()->create([
        'user_id' => $user->id, 'application_id' => $application->id,
    ]) : null;
    $this->mock(RecordAuditEntry::class, function ($mock): void {
        $mock->shouldReceive('execute')->once()->andThrow(new RuntimeException('Fallo de auditoría simulado.'));
    });
    expect(function () use ($operation, $actor, $user, $application): void {
        switch ($operation) {
            case 'create':
                app(CreateApplication::class)->execute(['key' => 'rollback-app', 'name' => 'Rollback'], $actor);
                break;
            case 'update':
                app(UpdateApplication::class)->execute($application, ['name' => 'Modificada'], $actor);
                break;
            case 'grant':
                app(GrantApplicationAccess::class)->execute($application, $user, $actor);
                break;
            case 'revoke':
                app(RevokeApplicationAccess::class)->execute($application, $user, $actor);
                break;
        }
    })->toThrow(RuntimeException::class, 'Fallo de auditoría simulado.');
    expect(Application::count())->toBe(1)->and($application->fresh()->name)->toBe('Original')
        ->and(UserApplication::count())->toBe($operation === 'revoke' ? 1 : 0)->and(AuditEntry::count())->toBe(0);
    if ($assignment !== null) {
        expect($assignment->fresh()->granted_at->toISOString())->toBe($assignment->granted_at->toISOString())
            ->and($assignment->fresh()->activated_at->toISOString())->toBe($assignment->activated_at->toISOString());
    }
})->with(['create', 'update', 'grant', 'revoke']);

it('does not audit a semantically identical public configuration', function () {
    $actor = UserFactory::new()->admin()->create();
    $application = ApplicationFactory::new()->create(['public_config' => (object) ['theme' => 'blue', 'features' => ['charts']]]);
    app(UpdateApplication::class)->execute($application, ['public_config' => (object) ['features' => ['charts'], 'theme' => 'blue']], $actor);
    expect(AuditEntry::count())->toBe(0);
});

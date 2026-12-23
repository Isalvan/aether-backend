<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Applications\ApplicationAccess;
use Platform\Applications\Enums\ApplicationAvailability;
use Platform\Applications\Enums\ApplicationStatus;
use Platform\Applications\Models\UserApplication;

uses(RefreshDatabase::class);

dataset('application access matrix', function (): array {
    $cases = [];
    foreach (['active', 'development', 'disabled'] as $status) {
        foreach (['everyone', 'restricted'] as $availability) {
            foreach ([false, true] as $granted) {
                foreach ([false, true] as $activated) {
                    foreach ([false, true] as $mandatory) {
                        $cases[implode('-', [$status, $availability, (int) $granted, (int) $activated, (int) $mandatory])] = [
                            $status, $availability, $granted, $activated, $mandatory,
                        ];
                    }
                }
            }
        }
    }

    return $cases;
});

it('evaluates every combination consistently for a model and a catalog query', function (
    string $status,
    string $availability,
    bool $granted,
    bool $activated,
    bool $mandatory,
) {
    $user = UserFactory::new()->create();
    $application = ApplicationFactory::new()->create([
        'status' => ApplicationStatus::from($status),
        'availability' => ApplicationAvailability::from($availability),
        'is_mandatory' => $mandatory,
    ]);
    UserApplicationFactory::new()->create([
        'user_id' => $user->id,
        'application_id' => $application->id,
        'granted_at' => $granted ? now() : null,
        'activated_at' => $activated ? now() : null,
    ]);
    $available = ($status === 'active' && ($availability === 'everyone' || $granted))
        || ($status === 'development' && $granted);
    // Las abiertas a todas las cuentas no necesitan activarse (AETHER-ACCESO-1).
    $expectedActivated = $activated || (($mandatory || $availability === 'everyone') && $available);
    $access = app(ApplicationAccess::class);

    expect($access->state($user, $application))->toBe([
        'available' => $available,
        'activated' => $expectedActivated,
        'access' => $available && $expectedActivated,
    ])->and($access->hasAccess($user, $application))->toBe($available && $expectedActivated)
        ->and($access->availableFor($user)->whereKey($application->id)->exists())->toBe($available);
    $loaded = $access->catalogFor($user)->findOrFail($application->id);
    expect($access->state($user, $loaded))->toBe($access->state($user, $application));
})->with('application access matrix');

it('activates mandatory available applications implicitly without a row', function () {
    $user = UserFactory::new()->create();
    $application = ApplicationFactory::new()->everyone()->create(['is_mandatory' => true]);
    expect(app(ApplicationAccess::class)->state($user, $application))->toBe([
        'available' => true, 'activated' => true, 'access' => true,
    ])->and(UserApplication::count())->toBe(0);
});

it('does not reuse another user scoped eager loaded assignment', function () {
    $first = UserFactory::new()->create();
    $second = UserFactory::new()->create();
    $application = ApplicationFactory::new()->create(['status' => 'active']);
    UserApplicationFactory::new()->granted()->activated()->create(['application_id' => $application->id, 'user_id' => $second->id]);
    $access = app(ApplicationAccess::class);
    $loadedForFirst = $access->catalogFor($first)->findOrFail($application->id);
    expect($access->hasAccess($first, $loadedForFirst))->toBeFalse()
        ->and($access->hasAccess($second, $loadedForFirst))->toBeTrue();
});

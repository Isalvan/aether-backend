<?php

use Flowt\Subscriptions\Models\Subscription;
use Flowt\Subscriptions\SubscriptionMath;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('reproduce los doceavos y el único redondeo del ejemplo de referencia', function () {
    $annual = new Subscription(['total_amount_minor' => 10000, 'frequency' => 'annual']);
    $monthly = new Subscription(['total_amount_minor' => 999, 'frequency' => 'monthly']);
    expect(SubscriptionMath::twelfths($annual))->toBe(10000)
        ->and(SubscriptionMath::monthlyTotalMinor([$annual]))->toBe(833)
        ->and(SubscriptionMath::monthlyTotalMinor([$annual, $monthly]))->toBe(1832)
        ->and(SubscriptionMath::yearlyTotalMinor([$annual, $monthly]))->toBe(21988);
});

it('calcula las frecuencias y mi parte con enteros exactos', function (string $frequency, ?int $share, int $monthly, int $yearly) {
    $subscription = new Subscription(['total_amount_minor' => 10001, 'user_amount_minor' => $share, 'frequency' => $frequency]);
    expect(SubscriptionMath::monthlyTotalMinor([$subscription]))->toBe($monthly)
        ->and(SubscriptionMath::yearlyTotalMinor([$subscription]))->toBe($yearly);
})->with([
    ['quarterly', null, 3334, 40004], ['semiannual', null, 1667, 20002],
    ['annual', null, 833, 10001], ['monthly', null, 10001, 120012],
    ['monthly', 1000, 1000, 12000], ['annual', 0, 0, 0],
]);

it('no suma equivalentes mensuales previamente redondeados', function () {
    $a = new Subscription(['total_amount_minor' => 6, 'frequency' => 'annual']);
    $b = new Subscription(['total_amount_minor' => 6, 'frequency' => 'annual']);
    expect(SubscriptionMath::monthlyTotalMinor([$a]))->toBe(1)
        ->and(SubscriptionMath::monthlyTotalMinor([$b]))->toBe(1)
        ->and(SubscriptionMath::monthlyTotalMinor((function () use ($a, $b) {
            yield $a;
            yield $b;
        })()))->toBe(1)
        ->and(SubscriptionMath::monthlyTotalMinor([]))->toBe(0);
});

it('recorta el día y conserva el anclaje de meses del ciclo', function (string $start, string $frequency, int $day, string $from, bool $include, string $expected) {
    $subscription = new Subscription(['start_date' => $start, 'frequency' => $frequency, 'payment_day' => $day]);
    expect(SubscriptionMath::nextCharge($subscription, $from, $include))->toBe($expected);
})->with([
    ['2023-01-31', 'monthly', 31, '2023-02-01', true, '2023-02-28'],
    ['2024-01-31', 'monthly', 31, '2024-02-01', true, '2024-02-29'],
    ['2026-01-31', 'monthly', 31, '2026-04-01', true, '2026-04-30'],
    ['2026-01-31', 'quarterly', 31, '2026-02-01', true, '2026-04-30'],
    ['2026-01-15', 'monthly', 15, '2026-02-15', true, '2026-02-15'],
    ['2026-01-15', 'monthly', 15, '2026-02-15', false, '2026-03-15'],
    ['2027-01-15', 'monthly', 15, '2026-02-15', true, '2027-01-15'],
    ['2040-01-15', 'annual', 15, '2026-02-15', true, '2040-01-15'],
    ['2026-10-25', 'monthly', 20, '2026-10-13', true, '2026-11-20'],
    ['2026-10-25', 'monthly', 25, '2026-10-13', false, '2026-10-25'],
    ['2026-01-31', 'annual', 31, '2026-02-01', true, '2027-01-31'],
    ['2026-01-10', 'semiannual', 10, '2026-02-01', true, '2026-07-10'],
]);

it('considera la baja efectiva desde su fecha y respeta la desactivación', function () {
    $subscription = new Subscription(['is_active' => true, 'cancel_effective_date' => '2026-10-13']);
    expect(SubscriptionMath::isEffectivelyActive($subscription, '2026-10-12'))->toBeTrue()
        ->and(SubscriptionMath::isEffectivelyActive($subscription, '2026-10-13'))->toBeFalse();
    $subscription->cancel_effective_date = null;
    expect(SubscriptionMath::isEffectivelyActive($subscription, '2026-10-13'))->toBeTrue();
    $subscription->is_active = false;
    expect(SubscriptionMath::isEffectivelyActive($subscription, '2026-10-13'))->toBeFalse();
});

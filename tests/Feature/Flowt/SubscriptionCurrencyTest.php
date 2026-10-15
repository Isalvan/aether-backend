<?php

use Carbon\CarbonImmutable;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
    $this->body = ['name' => 'Servicio', 'total_amount_minor' => 1000, 'frequency' => 'monthly', 'category' => 'software'];
    $this->wallet = fn (string $currency): Wallet => Wallet::query()->where('user_id', $this->owner->id)
        ->where('wallet_type', 'subscriptions')->where('currency', $currency)->firstOrFail();
});

afterEach(function () {
    $this->travelBack();
});

it('mantiene una cartera de suscripciones por divisa y no mezcla importes', function () {
    $this->postJson('/api/v1/flowt/subscriptions', $this->body)->assertCreated();
    $usd = $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'currency' => 'USD', 'total_amount_minor' => 1200])
        ->assertCreated()->json('data');

    expect(Wallet::query()->where('user_id', $this->owner->id)->where('wallet_type', 'subscriptions')->count())->toBe(2)
        ->and(($this->wallet)('EUR')->fixed_allocation_minor)->toBe(1000)
        ->and(($this->wallet)('USD')->fixed_allocation_minor)->toBe(1200)
        ->and($usd['wallet_id'])->toBe(($this->wallet)('USD')->id);

    $this->patchJson('/api/v1/flowt/subscriptions/'.$usd['id'], ['total_amount_minor' => 3000])->assertOk();
    expect(($this->wallet)('USD')->fixed_allocation_minor)->toBe(3000)->and(($this->wallet)('USD')->goal_amount_minor)->toBe(3000)
        ->and(($this->wallet)('EUR')->fixed_allocation_minor)->toBe(1000);

    $this->deleteJson('/api/v1/flowt/subscriptions/'.$usd['id'])->assertNoContent();
    expect(($this->wallet)('USD')->fixed_allocation_minor)->toBe(0)->and(($this->wallet)('USD')->goal_amount_minor)->toBeNull()
        ->and(($this->wallet)('EUR')->fixed_allocation_minor)->toBe(1000);
});

it('devuelve los totales separados por divisa y los principales en la divisa base', function () {
    $this->postJson('/api/v1/flowt/subscriptions', $this->body)->assertCreated();
    $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'currency' => 'USD'])->assertCreated();

    $this->getJson('/api/v1/flowt/subscriptions')->assertOk()->assertJsonPath('meta', [
        'currency' => 'EUR', 'monthly_total_minor' => 1000, 'yearly_total_minor' => 12000, 'count_active' => 2,
        'totals' => [
            ['currency' => 'EUR', 'monthly_total_minor' => 1000, 'yearly_total_minor' => 12000, 'count_active' => 1],
            ['currency' => 'USD', 'monthly_total_minor' => 1000, 'yearly_total_minor' => 12000, 'count_active' => 1],
        ],
    ]);
});

it('la sincronización programada actualiza todas las divisas y no se detiene por una cuenta eliminada', function () {
    $this->postJson('/api/v1/flowt/subscriptions', $this->body)->assertCreated();
    $usd = $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'currency' => 'USD'])->assertCreated()->json('data.id');
    Subscription::query()->whereKey($usd)->update(['cancel_effective_date' => '2026-10-20']);

    // Otra cuenta con suscripciones, eliminada: su identificador ordena antes o después, no debe importar.
    $gone = flowtUser();
    Subscription::query()->create(['user_id' => $gone->id, 'name' => 'Vieja', 'total_amount_minor' => 500, 'currency' => 'EUR',
        'frequency' => 'monthly', 'category' => 'otros', 'start_date' => '2026-01-01', 'payment_day' => 1, 'color' => '#000000', 'is_active' => true]);
    $gone->delete();

    $this->travelTo(CarbonImmutable::parse('2026-10-21T12:00:00Z'));
    $this->artisan('flowt:subscriptions:sync')->assertSuccessful();

    expect(($this->wallet)('USD')->fixed_allocation_minor)->toBe(0)
        ->and(($this->wallet)('EUR')->fixed_allocation_minor)->toBe(1000)
        ->and(Wallet::query()->where('user_id', $gone->id)->count())->toBe(0);
});

it('no anuncia un próximo cobro que cae en la fecha de baja o después', function () {
    $id = $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'start_date' => '2026-01-01'])->assertCreated()
        ->assertJsonPath('data.next_charge_date', '2026-11-01')->json('data.id');
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['cancel_effective_date' => '2026-11-01'])->assertOk()
        ->assertJsonPath('data.effectively_active', true)->assertJsonPath('data.next_charge_date', null);
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['cancel_effective_date' => '2026-11-02'])->assertOk()
        ->assertJsonPath('data.next_charge_date', '2026-11-01');
});

<?php

use Carbon\CarbonImmutable;
use Flowt\Settings\Models\FlowtSettings;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Platform\Accounts\Models\UserPreference;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
    $this->body = ['name' => 'Servicio', 'total_amount_minor' => 999, 'frequency' => 'monthly', 'category' => 'software'];
});

afterEach(function () {
    $this->travelBack();
});

it('crea con divisa base, color, fecha y día por defecto y carga su cartera', function () {
    FlowtSettings::query()->create(['user_id' => $this->owner->id, 'base_currency' => 'USD']);
    $response = $this->postJson('/api/v1/flowt/subscriptions', $this->body)->assertCreated()
        ->assertJsonPath('data.currency', 'USD')->assertJsonPath('data.color', '#8b5cf6')
        ->assertJsonPath('data.start_date', '2026-10-13')->assertJsonPath('data.payment_day', 13)
        ->assertJsonPath('data.is_active', true)->assertJsonPath('data.effectively_active', true)
        ->assertJsonPath('data.user_amount_minor', null)->assertJsonPath('data.monthly_equivalent_minor', 999)
        ->assertJsonPath('data.next_charge_date', '2026-10-13')->assertJsonPath('data.wallet_name', 'Suscripciones');
    expect(Wallet::query()->whereKey($response->json('data.wallet_id'))->value('currency'))->toBe('USD');
    $this->getJson('/api/v1/flowt/subscriptions/'.$response->json('data.id'))->assertOk()->assertJsonPath('data.name', 'Servicio');
});

it('toma el día de pago de la fecha explícita de inicio', function () {
    $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'start_date' => '2027-01-31'])->assertCreated()
        ->assertJsonPath('data.payment_day', 31)->assertJsonPath('data.next_charge_date', '2027-01-31');
});

it('rechaza cada campo inválido sin persistir suscripción ni cartera', function (string $field, mixed $value) {
    $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, $field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Subscription::query()->count())->toBe(0)->and(Wallet::query()->count())->toBe(0);
})->with([
    ['name', ''], ['name', str_repeat('a', 101)],
    ['total_amount_minor', 12.5], ['total_amount_minor', '12.50'], ['total_amount_minor', '1250'],
    ['total_amount_minor', true], ['total_amount_minor', -1], ['total_amount_minor', 1000000000001],
    ['user_amount_minor', 1000], ['user_amount_minor', '10'], ['user_amount_minor', 1.5], ['user_amount_minor', -1],
    ['frequency', 'weekly'], ['category', 'food'], ['color', '#ABCDEF'], ['color', 'abcdef'],
    ['payment_day', 0], ['payment_day', 32], ['start_date', '2026-02-30'], ['start_date', '13/10/2026'],
    ['start_date', '0000-01-01'], ['start_date', '9999-12-31'],
    ['currency', 'eur'], ['currency', 'JPY'], ['is_active', 'yes'], ['wallet_id', 'invalid'],
    ['cancel_effective_date', '2026-10-14'],
]);

it('rechaza importes en notación exponencial del JSON original', function () {
    $this->call('POST', '/api/v1/flowt/subscriptions', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        '{"name":"Servicio","total_amount_minor":1e3,"frequency":"monthly","category":"software"}')
        ->assertUnprocessable()->assertJsonValidationErrors('total_amount_minor');
});

it('acepta cero y mi parte nula y devuelve totales enteros', function () {
    $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'total_amount_minor' => 0, 'user_amount_minor' => null])->assertCreated()
        ->assertJsonPath('data.monthly_equivalent_minor', 0);
    $this->getJson('/api/v1/flowt/subscriptions')->assertOk()->assertJsonPath('meta.monthly_total_minor', 0)
        ->assertJsonPath('meta.yearly_total_minor', 0)->assertJsonPath('meta.count_active', 1);
});

it('rechaza carteras ajenas, archivadas, eliminadas y de otra divisa', function (string $case) {
    $wallet = match ($case) {
        'foreign' => flowtWallet(flowtUser()),
        'archived' => flowtWallet($this->owner, ['is_active' => false]),
        'currency' => flowtWallet($this->owner, ['currency' => 'USD']),
        default => flowtWallet($this->owner),
    };
    if ($case === 'deleted') {
        $wallet->delete();
    }
    $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'wallet_id' => $wallet->id])->assertUnprocessable()->assertJsonValidationErrors('wallet_id');
    expect(Subscription::query()->count())->toBe(0);
})->with(['foreign', 'archived', 'deleted', 'currency']);

it('valida el estado combinado al editar y prohíbe el cambio de divisa', function () {
    $id = $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'user_amount_minor' => 500])->assertCreated()->json('data.id');
    $before = Subscription::query()->findOrFail($id)->getAttributes();
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['total_amount_minor' => 499])->assertUnprocessable()->assertJsonValidationErrors('user_amount_minor');
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['currency' => 'USD'])->assertUnprocessable()->assertJsonValidationErrors('currency');
    expect(Subscription::query()->findOrFail($id)->fresh()->getAttributes())->toBe($before);
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['currency' => 'EUR', 'user_amount_minor' => null])->assertOk()->assertJsonPath('data.user_amount_minor', null);
});

it('rechaza importe nulo y fechas fuera de rango al editar una suscripción', function (string $field, mixed $value) {
    $id = $this->postJson('/api/v1/flowt/subscriptions', $this->body)->assertCreated()->json('data.id');
    $before = Subscription::query()->findOrFail($id)->getAttributes();
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, [$field => $value])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Subscription::query()->findOrFail($id)->fresh()->getAttributes())->toBe($before);
})->with([
    ['total_amount_minor', null],
    ['start_date', '0000-01-01'],
    ['start_date', '9999-12-31'],
    ['cancel_effective_date', '0000-01-01'],
    ['cancel_effective_date', '9999-12-31'],
]);

it('calcula meta sobre todas las efectivamente activas aunque filtre inactive', function () {
    $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'name' => 'Anual', 'frequency' => 'annual', 'total_amount_minor' => 10000])->assertCreated();
    $this->postJson('/api/v1/flowt/subscriptions', $this->body)->assertCreated();
    $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'name' => 'Inactiva', 'is_active' => false])->assertCreated();
    foreach (['all' => 3, 'active' => 2, 'inactive' => 1] as $status => $count) {
        $this->getJson('/api/v1/flowt/subscriptions?status='.$status)->assertOk()->assertJsonCount($count, 'data')
            ->assertJsonPath('meta.monthly_total_minor', 1832)->assertJsonPath('meta.yearly_total_minor', 21988)->assertJsonPath('meta.count_active', 2);
    }
    $this->getJson('/api/v1/flowt/subscriptions?status=invalid')->assertUnprocessable()->assertJsonValidationErrors('status');
});

it('aplica la baja en el día local de Nueva York y no en el día UTC', function () {
    UserPreference::query()->create(['user_id' => $this->owner->id, 'timezone' => 'America/New_York', 'locale' => 'es-ES', 'theme' => 'system']);
    $this->travelTo(CarbonImmutable::parse('2026-10-14T00:30:00Z'));
    $id = $this->postJson('/api/v1/flowt/subscriptions', $this->body)->assertCreated()->assertJsonPath('data.start_date', '2026-10-13')->json('data.id');
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['cancel_effective_date' => '2026-10-14'])->assertOk()->assertJsonPath('data.effectively_active', true);
    $this->getJson('/api/v1/flowt/subscriptions?status=active')->assertOk()->assertJsonCount(1, 'data');
    $this->travelTo(CarbonImmutable::parse('2026-10-14T04:00:00Z'));
    $this->getJson('/api/v1/flowt/subscriptions/'.$id)->assertOk()->assertJsonPath('data.effectively_active', false)->assertJsonPath('data.next_charge_date', null);
    $this->getJson('/api/v1/flowt/subscriptions?status=inactive')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.count_active', 0);
});

it('ordena y limita los cobros y excluye bajas efectivas e inactivas', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-01T12:00:00Z'));
    $later = $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'name' => 'Posterior', 'start_date' => '2026-01-20'])->assertCreated()->json('data.id');
    $first = $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'name' => 'Primera', 'start_date' => '2026-01-05'])->assertCreated()->json('data.id');
    $cancelled = $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'name' => 'Baja', 'start_date' => '2026-01-10'])->assertCreated()->json('data.id');
    $this->patchJson('/api/v1/flowt/subscriptions/'.$cancelled, ['cancel_effective_date' => '2026-01-10'])->assertOk();
    $this->postJson('/api/v1/flowt/subscriptions', [...$this->body, 'name' => 'Inactiva', 'is_active' => false])->assertCreated();
    $this->getJson('/api/v1/flowt/subscriptions/upcoming')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.subscription_id', $first)->assertJsonPath('data.1.subscription_id', $later);
    $this->getJson('/api/v1/flowt/subscriptions/upcoming?days=10')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/flowt/subscriptions/upcoming?days=0')->assertUnprocessable()->assertJsonValidationErrors('days');
    $this->getJson('/api/v1/flowt/subscriptions/upcoming?days=367')->assertUnprocessable()->assertJsonValidationErrors('days');
    $this->getJson('/api/v1/flowt/subscriptions/upcoming?days=366')->assertOk()->assertJsonCount(24, 'data');
});

it('aísla lectura edición eliminación totales y cartera de otras cuentas', function () {
    $other = flowtUser();
    $foreign = Subscription::query()->create(['user_id' => $other->id, ...$this->body, 'currency' => 'EUR', 'start_date' => '2026-10-13', 'payment_day' => 13, 'color' => '#8b5cf6']);
    $foreignBefore = $foreign->fresh()->getAttributes();
    $wallet = flowtWallet($other, ['wallet_type' => 'subscriptions', 'allocation_type' => 'fixed', 'fixed_allocation_minor' => 123]);
    $before = $wallet->fresh()->getAttributes();
    $this->getJson('/api/v1/flowt/subscriptions/'.$foreign->id)->assertNotFound();
    $this->patchJson('/api/v1/flowt/subscriptions/'.$foreign->id, ['name' => 'Cambio'])->assertNotFound();
    $this->deleteJson('/api/v1/flowt/subscriptions/'.$foreign->id)->assertNotFound();
    $this->getJson('/api/v1/flowt/subscriptions')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.monthly_total_minor', 0);
    $this->getJson('/api/v1/flowt/subscriptions/upcoming')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson('/api/v1/flowt/subscriptions', $this->body)->assertCreated();
    expect($wallet->fresh()->getAttributes())->toBe($before)->and($foreign->fresh()->getAttributes())->toBe($foreignBefore);
});

it('audita alta baja y retirada de baja sin nombres ni importes', function () {
    $id = $this->postJson('/api/v1/flowt/subscriptions', $this->body)->assertCreated()->json('data.id');
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['cancel_effective_date' => '2026-11-01'])->assertOk();
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['cancel_effective_date' => '2026-11-01'])->assertOk();
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['cancel_effective_date' => null])->assertOk();
    $this->deleteJson('/api/v1/flowt/subscriptions/'.$id)->assertNoContent();
    $entries = AuditEntry::query()->where('target_id', $id)->orderBy('created_at')->orderBy('id')->get();
    expect($entries->pluck('action')->all())->toBe(['flowt.subscription.created', 'flowt.subscription.cancellation_scheduled', 'flowt.subscription.cancellation_removed', 'flowt.subscription.deleted']);
    foreach ($entries as $entry) {
        expect($entry->metadata)->toBe([])->and($entry->target_type)->toBe(Subscription::class)->and($entry->actor_user_id)->toBe($this->owner->id);
    }
    expect(Subscription::withTrashed()->findOrFail($id)->trashed())->toBeTrue();
});

it('rechaza nuevas suscripciones al alcanzar el límite sin afectar la cartera', function () {
    config(['flowt.max_subscriptions' => 1]);
    $this->postJson('/api/v1/flowt/subscriptions', $this->body)->assertCreated();
    $wallet = Wallet::query()->where('user_id', $this->owner->id)->firstOrFail();
    $before = $wallet->fresh()->getAttributes();
    $this->postJson('/api/v1/flowt/subscriptions', $this->body)->assertUnprocessable()->assertJsonValidationErrors('name');
    expect($wallet->fresh()->getAttributes())->toBe($before);
});

it('devuelve 404 para identificadores inexistentes o no UUID', function () {
    foreach ([(string) Str::uuid(), 'invalid'] as $id) {
        $this->getJson('/api/v1/flowt/subscriptions/'.$id)->assertNotFound();
        $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['name' => 'Cambio'])->assertNotFound();
        $this->deleteJson('/api/v1/flowt/subscriptions/'.$id)->assertNotFound();
    }
});

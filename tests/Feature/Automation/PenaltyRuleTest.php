<?php

use Automation\Penalties\Models\PenaltyRule;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Flowt\Contracts\WalletDirectory;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    $this->user = UserFactory::new()->create();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
});

it('devuelve una regla desactivada con diez euros por defecto sin persistir al consultar', function () {
    $this->getJson('/api/v1/automation/penalty-rule')->assertOk()
        ->assertJsonPath('data.enabled', false)->assertJsonPath('data.amount_minor', 1000)->assertJsonPath('data.currency', 'EUR')
        ->assertJsonPath('data.source_wallet_id', null)->assertJsonPath('data.target_wallet_id', null)
        ->assertJsonPath('data.activated_at', null)->assertJsonPath('data.activation_week_start', null);
    expect(PenaltyRule::query()->count())->toBe(0);
});

it('guarda la regla propia y fija el lunes local solo al activar', function () {
    $wallets = automationWallets($this->user);
    $this->putJson('/api/v1/automation/penalty-rule', ['enabled' => true, 'amount_minor' => 1234, 'currency' => 'EUR', ...$wallets])
        ->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.amount_minor', 1234)
        ->assertJsonPath('data.activation_week_start', '2026-10-12');
    $rule = PenaltyRule::query()->sole();
    $activation = $rule->activated_at->toISOString();
    $this->travelTo(CarbonImmutable::parse('2026-10-21T12:00:00Z'));
    $this->putJson('/api/v1/automation/penalty-rule', ['amount_minor' => 2000])->assertOk()
        ->assertJsonPath('data.activated_at', $activation)->assertJsonPath('data.activation_week_start', '2026-10-12');
    $this->putJson('/api/v1/automation/penalty-rule', ['enabled' => false])->assertOk();
    $this->putJson('/api/v1/automation/penalty-rule', ['enabled' => true])->assertOk()
        ->assertJsonPath('data.activation_week_start', '2026-10-19');
    expect(PenaltyRule::query()->count())->toBe(1);
});

it('valida origen y destino mediante el contrato y atribuye cada error a su campo', function (string $field, string $case) {
    $wallets = automationWallets($this->user);
    $id = match ($case) {
        'ajena' => flowtWallet(UserFactory::new()->create())->id,
        'inactiva' => flowtWallet($this->user, ['is_active' => false])->id,
        'otra divisa' => flowtWallet($this->user, ['currency' => 'USD'])->id,
        'iguales' => $wallets['source_wallet_id'],
        'iguales en mayúsculas' => strtoupper($wallets['source_wallet_id']),
        'inexistente' => (string) Str::uuid7(),
    };
    $wallets[$field] = $id;
    $this->putJson('/api/v1/automation/penalty-rule', ['enabled' => true, ...$wallets])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(PenaltyRule::query()->count())->toBe(0);
})->with([
    ['source_wallet_id', 'ajena'], ['target_wallet_id', 'ajena'],
    ['source_wallet_id', 'inactiva'], ['target_wallet_id', 'inactiva'],
    ['source_wallet_id', 'otra divisa'], ['target_wallet_id', 'otra divisa'],
    ['source_wallet_id', 'inexistente'], ['target_wallet_id', 'inexistente'],
    ['target_wallet_id', 'iguales'], ['target_wallet_id', 'iguales en mayúsculas'],
]);

it('puede sustituir el directorio sin que Automation consulte tablas de Flowt', function () {
    $wallets = ['source_wallet_id' => (string) Str::uuid7(), 'target_wallet_id' => (string) Str::uuid7()];
    $directory = Mockery::mock(WalletDirectory::class);
    foreach ($wallets as $id) {
        $directory->shouldReceive('findForUser')->once()->with($this->user->id, $id)->andReturn(['is_active' => true, 'currency' => 'EUR']);
    }
    $this->app->instance(WalletDirectory::class, $directory);
    $this->putJson('/api/v1/automation/penalty-rule', ['enabled' => true, ...$wallets])->assertOk();
    expect(Wallet::query()->count())->toBe(0);
});

it('exige carteras al activar pero permite configurar un importe sin activación', function () {
    $this->putJson('/api/v1/automation/penalty-rule', ['enabled' => true])->assertUnprocessable()
        ->assertJsonValidationErrors(['source_wallet_id', 'target_wallet_id']);
    $this->putJson('/api/v1/automation/penalty-rule', ['amount_minor' => 1])->assertOk()
        ->assertJsonPath('data.enabled', false)->assertJsonPath('data.amount_minor', 1);
    $this->putJson('/api/v1/automation/penalty-rule', ['amount_minor' => 100000])->assertOk();
    $this->putJson('/api/v1/automation/penalty-rule', ['source_wallet_id' => null, 'target_wallet_id' => null])->assertOk();
});

it('rechaza importes fuera de límites, divisas y ajustes vacíos', function (array $data, string $field) {
    $this->putJson('/api/v1/automation/penalty-rule', $data)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['amount_minor' => 0], 'amount_minor'], [['amount_minor' => -1], 'amount_minor'],
    [['amount_minor' => 100001], 'amount_minor'], [['amount_minor' => 1.5], 'amount_minor'],
    [['amount_minor' => null], 'amount_minor'], [['currency' => 'eur'], 'currency'],
    [['currency' => 'EURO'], 'currency'], [[], 'rule'], [['user_id' => 'ignorado'], 'rule'],
]);

it('permite desactivar aunque una cartera se haya borrado', function () {
    $rule = automationRule($this->user);
    Wallet::query()->findOrFail($rule->source_wallet_id)->delete();
    $this->putJson('/api/v1/automation/penalty-rule', ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
});

it('solo modifica la regla propia aunque un administrador envíe otra cuenta', function () {
    $other = UserFactory::new()->create();
    $otherRule = automationRule($other);
    $before = $otherRule->fresh()->getAttributes();
    $this->user->forceFill(['role' => 'admin'])->save();
    $this->putJson('/api/v1/automation/penalty-rule', ['user_id' => $other->id, 'amount_minor' => 2222])->assertOk();
    expect($otherRule->fresh()->getAttributes())->toEqual($before)
        ->and(PenaltyRule::query()->where('user_id', $this->user->id)->sole()->amount_minor)->toBe(2222);
});

it('protege los tres endpoints con la sesión de cuenta', function () {
    auth()->forgetGuards();
    auth()->logout();
    $this->getJson('/api/v1/automation/penalty-rule')->assertUnauthorized();
    $this->putJson('/api/v1/automation/penalty-rule', ['enabled' => false])->assertUnauthorized();
    $this->getJson('/api/v1/automation/penalties')->assertUnauthorized();
});

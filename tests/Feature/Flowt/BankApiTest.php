<?php

use Carbon\CarbonImmutable;
use Flowt\Settings\Models\FlowtSettings;
use Flowt\Transactions\Models\FinancialAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
});

it('crea con nombre normalizado, divisa base y campos internos protegidos', function () {
    FlowtSettings::query()->create(['user_id' => $this->user->id, 'base_currency' => 'GBP']);
    $other = flowtUser();
    $response = $this->postJson('/api/v1/flowt/banks', [
        'name' => '  Banco   Ágil  ', 'catalog_key' => 'banco_agil', 'user_id' => $other->id,
        'id' => '00000000-0000-7000-8000-000000000001', 'created_at' => '2000-01-01T00:00:00Z',
        'anchor_balance_minor' => 123, 'anchored_at' => '2000-01-01T00:00:00Z', 'is_active' => false,
    ])->assertCreated()->assertJsonPath('data.name', 'Banco Ágil')->assertJsonPath('data.currency', 'GBP')
        ->assertJsonPath('data.catalog_key', 'banco_agil')->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.estimated_balance_minor', null)->assertJsonPath('data.movements_since_anchor', 0);
    $bank = FinancialAccount::query()->findOrFail($response->json('data.id'));
    expect($bank->user_id)->toBe($this->user->id)->and($bank->id)->not->toBe('00000000-0000-7000-8000-000000000001')
        ->and($bank->created_at->year)->not->toBe(2000)->and($bank->anchor_balance_minor)->toBeNull();
    expect(AuditEntry::query()->where('action', 'flowt.bank.created')->sole()->metadata)->toBe([]);
});

it('rechaza duplicados normalizados en altas y renombrados', function () {
    $first = $this->postJson('/api/v1/flowt/banks', ['name' => 'Banco Ágil'])->assertCreated()->json('data.id');
    $second = $this->postJson('/api/v1/flowt/banks', ['name' => 'Otro'])->assertCreated()->json('data.id');
    $this->postJson('/api/v1/flowt/banks', ['name' => '  BANCO  agil '])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->patchJson('/api/v1/flowt/banks/'.$second, ['name' => 'banco ágIL'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->patchJson('/api/v1/flowt/banks/'.$first, ['name' => 'BANCO ÁGIL'])->assertOk();
    $other = flowtUser();
    FinancialAccount::query()->create(['user_id' => $other->id, 'name' => 'Disponible', 'currency' => 'EUR']);
    $this->postJson('/api/v1/flowt/banks', ['name' => 'Disponible', 'currency' => 'USD'])->assertCreated()->assertJsonPath('data.currency', 'USD');
});

it('limita a cincuenta bancos y libera plaza al eliminarlos', function () {
    $banks = [];
    for ($index = 0; $index < 50; $index++) {
        $banks[] = FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Banco '.$index, 'currency' => 'EUR']);
    }
    $this->postJson('/api/v1/flowt/banks', ['name' => 'Exceso'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->deleteJson('/api/v1/flowt/banks/'.$banks[0]->id)->assertNoContent();
    $this->postJson('/api/v1/flowt/banks', ['name' => $banks[0]->name])->assertCreated();
    expect(FinancialAccount::query()->where('user_id', $this->user->id)->count())->toBe(50);
});

it('permite reutilizar el nombre de un banco inactivo sin alterar su historia', function () {
    $inactive = FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Banco Ágil', 'currency' => 'EUR', 'is_active' => false]);
    $before = $inactive->fresh()->getAttributes();
    $id = $this->postJson('/api/v1/flowt/banks', ['name' => 'BANCO ÁGIL'])->assertCreated()->json('data.id');
    expect($id)->not->toBe($inactive->id)->and($inactive->fresh()->getAttributes())->toEqual($before);
    $this->getJson('/api/v1/flowt/banks')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
});

it('elimina lógicamente conservando el banco en los movimientos históricos', function () {
    $bankId = $this->postJson('/api/v1/flowt/banks', ['name' => 'Histórico'])->assertCreated()->json('data.id');
    $wallet = flowtWallet($this->user);
    $movement = flowtPosted($this->user, 'income', 100, [$wallet->id => 100], ['financial_account_id' => $bankId]);
    $this->deleteJson('/api/v1/flowt/banks/'.$bankId)->assertNoContent();
    $this->getJson('/api/v1/flowt/banks')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/flowt/transactions/'.$movement->id)->assertOk()->assertJsonPath('data.financial_account.id', $bankId);
    expect($movement->fresh()->financial_account_id)->toBe($bankId)
        ->and(FinancialAccount::withTrashed()->findOrFail($bankId)->trashed())->toBeTrue();
    $this->putJson('/api/v1/flowt/banks/'.$bankId.'/anchor', ['balance_minor' => 0])->assertNotFound();
});

it('guarda anclas en segundos enteros y acepta desfase nulo u omitido', function () {
    $bank = $this->postJson('/api/v1/flowt/banks', ['name' => 'Referencia'])->assertCreated()->json('data.id');
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00.654321Z'));
    try {
        $this->putJson('/api/v1/flowt/banks/'.$bank.'/anchor', ['balance_minor' => -100_000_000, 'offset_minor' => -25])
            ->assertOk()->assertJsonPath('data.anchor_balance_minor', -100_000_000)->assertJsonPath('data.last_offset_minor', -25)
            ->assertJsonPath('data.anchored_at', '2026-10-14T12:00:00.000000Z');
        $this->putJson('/api/v1/flowt/banks/'.$bank.'/anchor', ['balance_minor' => 10_000_000_000, 'offset_minor' => null])
            ->assertOk()->assertJsonPath('data.last_offset_minor', null)->assertJsonPath('data.estimated_balance_minor', 10_000_000_000);
        $this->putJson('/api/v1/flowt/banks/'.$bank.'/anchor', ['balance_minor' => 0])->assertOk()->assertJsonPath('data.last_offset_minor', null);
    } finally {
        $this->travelBack();
    }
    expect(FinancialAccount::query()->findOrFail($bank)->anchored_at->micro)->toBe(0);
});

it('valida nombre catálogo y divisa', function (array $body, string $field) {
    $this->postJson('/api/v1/flowt/banks', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [[], 'name'], [['name' => '   '], 'name'], [['name' => str_repeat('a', 41)], 'name'],
    [['name' => 'Banco', 'catalog_key' => 'Ágil'], 'catalog_key'], [['name' => 'Banco', 'catalog_key' => str_repeat('a', 81)], 'catalog_key'],
    [['name' => 'Banco', 'currency' => 'INVALID'], 'currency'],
]);

it('valida saldo y desfase del ancla sin modificarla', function (array $body, string $field) {
    $bank = FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Banco', 'currency' => 'EUR']);
    $before = $bank->fresh()->getAttributes();
    $this->putJson('/api/v1/flowt/banks/'.$bank->id.'/anchor', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect($bank->fresh()->getAttributes())->toEqual($before);
})->with([
    [[], 'balance_minor'], [['balance_minor' => -100_000_001], 'balance_minor'], [['balance_minor' => 10_000_000_001], 'balance_minor'],
    [['balance_minor' => '12'], 'balance_minor'], [['balance_minor' => 1.5], 'balance_minor'],
    [['balance_minor' => 0, 'offset_minor' => '12'], 'offset_minor'],
]);

<?php

use Flowt\Transactions\Models\FinancialAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
    $this->bank = FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Unicaja', 'currency' => 'EUR',
        'anchor_balance_minor' => 100000, 'anchored_at' => now()->subDay()]);
    $this->wallet = flowtWallet($this->user);
    $this->cash = flowtWallet($this->user, ['name' => 'Efectivo', 'wallet_type' => 'cash']);
});

function transferWithBank(object $test, string $from, string $to): void
{
    flowtPosted($test->user, 'transfer', 5000, [$from => -5000, $to => 5000],
        ['financial_account_id' => $test->bank->id, 'occurred_at' => now()->toISOString()]);
}

it('FLOWT-BANCOS-3: sacar 50 € en el cajero baja 50 € el saldo estimado del banco', function () {
    transferWithBank($this, $this->wallet->id, $this->cash->id);
    $this->getJson('/api/v1/flowt/banks')->assertOk()->assertJsonPath('data.0.estimated_balance_minor', 95000)
        ->assertJsonPath('data.0.movements_since_anchor', 1);
});

it('FLOWT-BANCOS-3: un traspaso que no es una retirada no toca el saldo del banco', function (bool $fromCash) {
    $other = flowtWallet($this->user, ['name' => 'Ahorro']);
    $fromCash
        ? transferWithBank($this, $this->cash->id, $this->wallet->id)
        : transferWithBank($this, $this->wallet->id, $other->id);
    $this->getJson('/api/v1/flowt/banks')->assertOk()->assertJsonPath('data.0.estimated_balance_minor', 100000)
        ->assertJsonPath('data.0.movements_since_anchor', 0);
})->with(['entre carteras' => false, 'ingreso de efectivo en el banco' => true]);

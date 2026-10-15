<?php

use Flowt\Transactions\Models\FinancialAccount;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
});

it('estima con el libro posterior al ancla y cuenta exactamente los movimientos admitidos', function () {
    $bank = FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Referencia', 'currency' => 'EUR',
        'anchor_balance_minor' => 1000, 'anchored_at' => '2026-10-01T12:00:00Z']);
    $wallet = flowtWallet($this->user);
    $second = flowtWallet($this->user);
    $cash = flowtWallet($this->user, ['wallet_type' => 'cash']);
    $attrs = ['financial_account_id' => $bank->id, 'occurred_at' => '2026-10-01T12:00:01Z'];
    flowtPosted($this->user, 'income', 900, [$wallet->id => 900], [...$attrs, 'occurred_at' => '2026-10-01T11:59:59Z']);
    flowtPosted($this->user, 'income', 800, [$wallet->id => 800], [...$attrs, 'occurred_at' => '2026-10-01T12:00:00Z']);
    flowtPosted($this->user, 'income', 200, [$wallet->id => 200], $attrs);
    flowtPosted($this->user, 'expense', 50, [$wallet->id => -50], $attrs);
    flowtPosted($this->user, 'expense', 25, [$cash->id => -25], $attrs);
    flowtPosted($this->user, 'income', 300, [$wallet->id => 300], $attrs)->forceFill(['status' => 'voided', 'voided_at' => now()])->save();
    flowtPosted($this->user, 'transfer', 20, [$wallet->id => -20, $second->id => 20], $attrs);
    flowtPosted($this->user, 'adjustment', 99, [$wallet->id => 99], $attrs);
    flowtPosted($this->user, 'income', 500, [$cash->id => 500], $attrs);
    flowtPosted($this->user, 'income', 100, [$cash->id => 40, $wallet->id => 60], $attrs);
    flowtPosted($this->user, 'income', 100, [$wallet->id => 60, $second->id => 40], $attrs);
    $inactive = flowtWallet($this->user, ['is_active' => false]);
    flowtPosted($this->user, 'income', 999, [$inactive->id => 999]);
    $usd = flowtWallet($this->user, ['currency' => 'USD']);
    flowtPosted($this->user, 'income', 999, [$usd->id => 999], ['currency' => 'USD']);
    FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Segundo', 'currency' => 'EUR',
        'anchor_balance_minor' => 2000, 'anchored_at' => '2026-10-01T12:00:00Z']);
    $this->getJson('/api/v1/flowt/banks')->assertOk()->assertJsonPath('data.0.estimated_balance_minor', 1225)
        ->assertJsonPath('data.0.movements_since_anchor', 4)->assertJsonPath('meta.total_estimated_minor', 3225)
        ->assertJsonPath('meta.wallets_total_minor', 2109)->assertJsonPath('meta.difference_minor', 1116)
        ->assertJsonPath('meta.missing_anchor_count', 0);
    FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Sin ancla', 'currency' => 'EUR']);
    $this->getJson('/api/v1/flowt/banks')->assertOk()->assertJsonPath('data.2.estimated_balance_minor', null)
        ->assertJsonPath('data.2.movements_since_anchor', 0)->assertJsonPath('meta.total_estimated_minor', 3225)
        ->assertJsonPath('meta.missing_anchor_count', 1)->assertJsonPath('meta.difference_minor', null);
});

it('devuelve metadatos exactos sin bancos y omite bancos inactivos o eliminados', function () {
    $wallet = flowtWallet($this->user);
    flowtPosted($this->user, 'expense', 75, [$wallet->id => -75]);
    FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Inactivo', 'currency' => 'EUR', 'is_active' => false]);
    $deleted = FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => 'Eliminado', 'currency' => 'EUR']);
    $deleted->delete();
    $this->getJson('/api/v1/flowt/banks')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total_estimated_minor', 0)
        ->assertJsonPath('meta.missing_anchor_count', 0)->assertJsonPath('meta.wallets_total_minor', -75)->assertJsonPath('meta.difference_minor', 75);
});

it('calcula cincuenta estimaciones en una sola consulta agregada sin N más uno', function () {
    $wallet = flowtWallet($this->user);
    $ids = [];
    for ($index = 0; $index < 50; $index++) {
        $bank = FinancialAccount::query()->create(['user_id' => $this->user->id, 'name' => sprintf('Banco %02d', $index), 'currency' => 'EUR',
            'anchor_balance_minor' => 100, 'anchored_at' => '2026-01-01T00:00:00Z']);
        $ids[] = $bank->id;
        flowtPosted($this->user, 'income', 1, [$wallet->id => 1], ['financial_account_id' => $bank->id]);
    }
    $queries = [];
    $active = true;
    DB::listen(function (QueryExecuted $query) use (&$queries, &$active): void {
        if ($active && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'flowt_')) {
            $queries[] = strtolower($query->sql);
        }
    });
    try {
        $response = $this->getJson('/api/v1/flowt/banks')->assertOk()->assertJsonCount(50, 'data')->assertJsonPath('meta.total_estimated_minor', 5050);
    } finally {
        $active = false;
    }
    expect(array_column($response->json('data'), 'id'))->toBe($ids)
        ->and(count($queries))->toBeLessThanOrEqual(6)
        ->and(count(array_filter($queries, fn (string $sql): bool => str_contains($sql, ' as delta_minor'))))->toBe(1);
});

it('no suma en un banco movimientos de otra divisa ni compara divisas distintas con las carteras', function () {
    $eur = $this->postJson('/api/v1/flowt/banks', ['name' => 'Banco euros'])->assertCreated()->json('data.id');
    $usd = $this->postJson('/api/v1/flowt/banks', ['name' => 'Banco dólares', 'currency' => 'USD'])->assertCreated()->json('data.id');
    $this->putJson("/api/v1/flowt/banks/{$eur}/anchor", ['balance_minor' => 100000])->assertOk();
    $this->putJson("/api/v1/flowt/banks/{$usd}/anchor", ['balance_minor' => 5000])->assertOk();
    $this->travel(5)->seconds();
    $usdWallet = flowtWallet($this->user, ['name' => 'Dólares', 'currency' => 'USD']);
    flowtPosted($this->user, 'income', 10000, [$usdWallet->id => 10000], ['currency' => 'USD', 'financial_account_id' => $eur]);

    $response = $this->getJson('/api/v1/flowt/banks')->assertOk();
    $banks = collect($response->json('data'))->keyBy('id');
    expect($banks[$eur]['estimated_balance_minor'])->toBe(100000)
        ->and($banks[$eur]['movements_since_anchor'])->toBe(0)
        ->and($response->json('meta.total_estimated_minor'))->toBe(100000);
});

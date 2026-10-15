<?php

use Flowt\Transactions\Models\TransactionCompensation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
});

it('filtra tipo contrario divisa estado y disponible antes de paginar', function (string $baseKind) {
    $otherKind = $baseKind === 'income' ? 'expense' : 'income';
    $sign = $baseKind === 'income' ? 1 : -1;
    $base = flowtPosted($this->owner, $baseKind, 1000, [$this->wallet->id => $sign * 1000]);
    $free = flowtPosted($this->owner, $otherKind, 500, [$this->wallet->id => -$sign * 500]);
    $partial = flowtPosted($this->owner, $otherKind, 500, [$this->wallet->id => -$sign * 500]);
    $exhausted = flowtPosted($this->owner, $otherKind, 100, [$this->wallet->id => -$sign * 100]);
    $this->postJson('/api/v1/flowt/transactions/'.$base->id.'/compensations', ['allocations' => [
        ['transaction_id' => $partial->id, 'amount_minor' => 200], ['transaction_id' => $exhausted->id, 'amount_minor' => 100],
    ]])->assertOk();
    flowtPosted($this->owner, $baseKind, 100, [$this->wallet->id => $sign * 100]);
    $voided = flowtPosted($this->owner, $otherKind, 100, [$this->wallet->id => -$sign * 100]);
    $this->postJson('/api/v1/flowt/transactions/'.$voided->id.'/void')->assertOk();
    flowtPosted($this->owner, $otherKind, 100, [$this->wallet->id => -$sign * 100], ['status' => 'pending']);
    $usdWallet = flowtWallet($this->owner, ['currency' => 'USD']);
    flowtPosted($this->owner, $otherKind, 100, [$usdWallet->id => -$sign * 100], ['currency' => 'USD']);
    flowtPosted($this->owner, 'transfer', 100, [$this->wallet->id => -100, flowtWallet($this->owner)->id => 100]);
    flowtPosted($this->owner, 'adjustment', 100, [$this->wallet->id => 100]);
    $foreign = flowtUser();
    $foreignWallet = flowtWallet($foreign);
    flowtPosted($foreign, $otherKind, 100, [$foreignWallet->id => -$sign * 100]);

    $path = '/api/v1/flowt/transactions?status=all&compensable_with='.$base->id;
    $response = $this->getJson($path)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2);
    expect(collect($response->json('data'))->pluck('id')->all())->toEqualCanonicalizing([$free->id, $partial->id]);
    $resources = collect($response->json('data'))->keyBy('id');
    expect($resources[$free->id]['net_amount_minor'])->toBe(500)->and($resources[$partial->id]['net_amount_minor'])->toBe(300);
    $first = $this->getJson($path.'&per_page=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2);
    $second = $this->getJson($path.'&per_page=1&page=2')->assertOk()->assertJsonCount(1, 'data');
    expect([$first->json('data.0.id'), $second->json('data.0.id')])->toEqualCanonicalizing([$free->id, $partial->id]);
    $this->getJson($path.'&kind='.$baseKind)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/flowt/transactions?status=voided&compensable_with='.$base->id)->assertOk()->assertJsonCount(0, 'data');
})->with(['income', 'expense']);

it('recupera en el filtro un movimiento agotado cuando se anula el otro lado', function () {
    $expense = flowtPosted($this->owner, 'expense', 100, [$this->wallet->id => -100]);
    $income = flowtPosted($this->owner, 'income', 100, [$this->wallet->id => 100]);
    $third = flowtPosted($this->owner, 'expense', 100, [$this->wallet->id => -100]);
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/compensations', [
        'allocations' => [['transaction_id' => $income->id, 'amount_minor' => 100]],
    ])->assertOk();
    $path = '/api/v1/flowt/transactions?compensable_with='.$third->id;
    $this->getJson($path)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/void')->assertOk();
    $this->getJson($path)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $income->id)
        ->assertJsonPath('data.0.compensated_minor', 0)->assertJsonPath('data.0.net_amount_minor', 100);
    expect(TransactionCompensation::query()->count())->toBe(1);
});

it('rechaza referencias inválidas ajenas o no contabilizadas sin revelar existencia', function (string $case) {
    $id = match ($case) {
        'malformed' => 'invalid',
        'missing' => (string) Str::uuid7(),
        'foreign' => flowtPosted($other = flowtUser(), 'income', 100, [flowtWallet($other)->id => 100])->id,
        'transfer' => flowtPosted($this->owner, 'transfer', 100, [$this->wallet->id => -100, flowtWallet($this->owner)->id => 100])->id,
        'adjustment' => flowtPosted($this->owner, 'adjustment', 100, [$this->wallet->id => 100])->id,
        default => flowtPosted($this->owner, 'income', 100, [$this->wallet->id => 100], ['status' => $case === 'voided' ? 'posted' : $case])->id,
    };
    if ($case === 'voided') {
        $this->postJson('/api/v1/flowt/transactions/'.$id.'/void')->assertOk();
    }
    $response = $this->getJson('/api/v1/flowt/transactions?compensable_with='.$id)
        ->assertUnprocessable()->assertJsonValidationErrors('compensable_with');
    if ($case !== 'malformed') {
        $missing = $this->getJson('/api/v1/flowt/transactions?compensable_with='.(string) Str::uuid7())->assertUnprocessable();
        expect($response->json())->toEqual($missing->json());
    }
})->with(['malformed', 'missing', 'foreign', 'transfer', 'adjustment', 'voided', 'pending']);

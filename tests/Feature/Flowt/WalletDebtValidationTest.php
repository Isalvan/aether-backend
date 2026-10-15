<?php

use Flowt\Wallets\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = flowtUser();
    $this->wallet = flowtWallet($this->user);
    Auth::forgetGuards();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
});

it('guarda los cuatro campos nuevos al crear y editar, admitiendo ceros y null', function () {
    $fields = ['top_up_source_wallet_id' => $this->wallet->id, 'top_up_target_minor' => 125,
        'extra_allocation_minor' => 80, 'extra_allocation_months' => [1, 6, 12]];
    $response = $this->postJson('/api/v1/flowt/wallets', ['name' => 'Nueva', ...$fields])->assertCreated()->assertJsonPath('data.debt', null);
    foreach ($fields as $field => $value) {
        $response->assertJsonPath('data.'.$field, $value);
    }
    $url = '/api/v1/flowt/wallets/'.$response->json('data.id');
    $this->patchJson($url, ['top_up_target_minor' => 0, 'extra_allocation_minor' => 0, 'extra_allocation_months' => []])->assertOk()
        ->assertJsonPath('data.top_up_target_minor', 0)->assertJsonPath('data.extra_allocation_minor', 0)->assertJsonPath('data.extra_allocation_months', []);
    $nulls = array_fill_keys(array_keys($fields), null);
    $response = $this->patchJson($url, $nulls)->assertOk();
    foreach ($nulls as $field => $value) {
        $response->assertJsonPath('data.'.$field, $value);
    }
    $wallet = Wallet::query()->findOrFail($response->json('data.id'));
    expect($wallet->top_up_source_wallet_id)->toBeNull()->and($wallet->top_up_target_minor)->toBeNull()
        ->and($wallet->extra_allocation_minor)->toBeNull()->and($wallet->extra_allocation_months)->toBeNull();
});

it('rechaza prestamistas ajenas, archivadas, eliminadas, de otra divisa e inexistentes en alta y edición', function (string $case, bool $create) {
    $lender = flowtWallet($case === 'foreign' ? flowtUser() : $this->user, ['is_active' => $case !== 'archived', 'currency' => $case === 'currency' ? 'USD' : 'EUR']);
    if ($case === 'deleted') {
        $lender->delete();
    }
    $source = $case === 'missing' ? (string) Str::uuid7() : $lender->id;
    $before = $this->wallet->fresh()->getAttributes();
    $body = ['name' => 'No guardar', 'top_up_source_wallet_id' => $source];
    $response = $create ? $this->postJson('/api/v1/flowt/wallets', $body) : $this->patchJson('/api/v1/flowt/wallets/'.$this->wallet->id, $body);
    $response->assertUnprocessable()->assertJsonValidationErrors('top_up_source_wallet_id')
        ->assertJsonPath('message', 'Elige otra cartera propia, activa y de la misma divisa.');
    expect($this->wallet->fresh()->getAttributes())->toEqual($before)
        ->and(Wallet::query()->where('name', 'No guardar')->exists())->toBeFalse();
})->with(['foreign', 'archived', 'deleted', 'currency', 'missing'])->with([false, true]);

it('rechaza la propia cartera como prestamista aunque se envíe su UUID en mayúsculas', function () {
    $this->patchJson('/api/v1/flowt/wallets/'.$this->wallet->id, ['top_up_source_wallet_id' => strtoupper($this->wallet->id)])
        ->assertUnprocessable()->assertJsonValidationErrors('top_up_source_wallet_id');
});

it('valida importes enteros y listas de meses sin repetir en alta y edición', function (string $field, mixed $value, string $error, bool $create) {
    $body = ['name' => 'No guardar', $field => $value];
    $before = $this->wallet->fresh()->getAttributes();
    $response = $create ? $this->postJson('/api/v1/flowt/wallets', $body) : $this->patchJson('/api/v1/flowt/wallets/'.$this->wallet->id, $body);
    $response->assertUnprocessable()->assertJsonValidationErrors($error);
    expect($this->wallet->fresh()->getAttributes())->toEqual($before);
})->with([
    ['top_up_target_minor', -1, 'top_up_target_minor'],
    ['top_up_target_minor', 1.5, 'top_up_target_minor'],
    ['top_up_target_minor', '125', 'top_up_target_minor'],
    ['top_up_target_minor', true, 'top_up_target_minor'],
    ['top_up_target_minor', 1_000_000_000_001, 'top_up_target_minor'],
    ['extra_allocation_minor', -1, 'extra_allocation_minor'],
    ['extra_allocation_minor', 1.5, 'extra_allocation_minor'],
    ['extra_allocation_minor', '125', 'extra_allocation_minor'],
    ['extra_allocation_minor', 1_000_000_000_001, 'extra_allocation_minor'],
    ['extra_allocation_months', [0], 'extra_allocation_months.0'],
    ['extra_allocation_months', [13], 'extra_allocation_months.0'],
    ['extra_allocation_months', [10, 10], 'extra_allocation_months.0'],
    ['extra_allocation_months', ['10'], 'extra_allocation_months.0'],
    ['extra_allocation_months', [1.5], 'extra_allocation_months.0'],
    ['extra_allocation_months', ['octubre'], 'extra_allocation_months.0'],
    ['extra_allocation_months', ['month' => 10], 'extra_allocation_months'],
    ['extra_allocation_months', '10', 'extra_allocation_months'],
    ['top_up_source_wallet_id', 'invalid', 'top_up_source_wallet_id'],
])->with([false, true]);

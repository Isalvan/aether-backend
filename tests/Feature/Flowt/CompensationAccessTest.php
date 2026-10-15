<?php

use Flowt\Transactions\Models\TransactionCompensation;
use Flowt\Transactions\TransactionCompensations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

it('exige sesión en los endpoints de compensaciones', function (string $method, string $suffix) {
    $this->json($method, '/api/v1/flowt/transactions/00000000-0000-7000-8000-000000000001/compensations'.$suffix)->assertUnauthorized();
})->with([['POST', ''], ['DELETE', '/00000000-0000-7000-8000-000000000002']]);

it('exige acceso a Flowt en los endpoints de compensaciones', function (string $method, string $suffix) {
    $user = userWithoutFlowt();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->json($method, '/api/v1/flowt/transactions/00000000-0000-7000-8000-000000000001/compensations'.$suffix)->assertForbidden();
})->with([['POST', ''], ['DELETE', '/00000000-0000-7000-8000-000000000002']]);

it('restringe ambos parámetros de ruta a UUID', function (string $method, string $base, string $suffix) {
    $user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->json($method, '/api/v1/flowt/transactions/'.$base.'/compensations'.$suffix)->assertNotFound();
})->with([
    ['POST', 'invalid', ''],
    ['DELETE', 'invalid', '/00000000-0000-7000-8000-000000000002'],
    ['DELETE', '00000000-0000-7000-8000-000000000001', '/invalid'],
]);

it('oculta movimientos ajenos en ambas rutas y en allocations incluso para administradores', function (string $role) {
    $owner = flowtUser(['role' => $role]);
    $wallet = flowtWallet($owner);
    $expense = flowtPosted($owner, 'expense', 1000, [$wallet->id => -1000]);
    $income = flowtPosted($owner, 'income', 1000, [$wallet->id => 1000]);
    $foreign = flowtUser();
    $foreignWallet = flowtWallet($foreign);
    $foreignIncome = flowtPosted($foreign, 'income', 1000, [$foreignWallet->id => 1000]);
    $foreignExpense = flowtPosted($foreign, 'expense', 1000, [$foreignWallet->id => -1000]);
    $link = TransactionCompensation::query()->create([
        'user_id' => $foreign->id, 'income_transaction_id' => $foreignIncome->id,
        'expense_transaction_id' => $foreignExpense->id, 'amount_minor' => 1000,
    ]);
    $beforeIncome = $foreignIncome->fresh()->getAttributes();
    $beforeExpense = $foreignExpense->fresh()->getAttributes();
    $beforeLink = $link->fresh()->getAttributes();
    Auth::forgetGuards();
    $this->actingAs($owner, 'web')->withSession(['session_version' => $owner->session_version]);
    $missing = (string) Str::uuid7();
    $foreignResponse = $this->postJson('/api/v1/flowt/transactions/'.$foreignExpense->id.'/compensations', [])->assertNotFound();
    $missingResponse = $this->postJson('/api/v1/flowt/transactions/'.$missing.'/compensations', [])->assertNotFound();
    expect($foreignResponse->json())->toEqual($missingResponse->json());
    foreach ([[$foreignExpense->id, $foreignIncome->id], [$expense->id, $foreignIncome->id], [$missing, $foreignIncome->id], [$expense->id, $missing]] as [$base, $other]) {
        $this->deleteJson('/api/v1/flowt/transactions/'.$base.'/compensations/'.$other)->assertNotFound();
    }
    $responses = [];
    foreach ([$foreignIncome->id, $missing] as $id) {
        $responses[] = $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/compensations', ['allocations' => [
            ['transaction_id' => $income->id, 'amount_minor' => 100], ['transaction_id' => $id, 'amount_minor' => 100],
        ]])->assertUnprocessable()->assertJsonValidationErrors('allocations.1.transaction_id');
    }
    expect($responses[0]->json())->toEqual($responses[1]->json())
        ->and($link->fresh()->getAttributes())->toEqual($beforeLink)
        ->and($foreignIncome->fresh()->getAttributes())->toEqual($beforeIncome)
        ->and($foreignExpense->fresh()->getAttributes())->toEqual($beforeExpense)
        ->and(TransactionCompensation::query()->count())->toBe(1)->and(AuditEntry::query()->count())->toBe(0);
    $list = $this->getJson('/api/v1/flowt/transactions')->assertOk()->assertJsonCount(2, 'data')->json('data');
    foreach ($list as $resource) {
        expect($resource['compensated_minor'])->toBe(0)->and($resource['net_amount_minor'])->toBe(1000)->and($resource['compensations'])->toBe([]);
    }
    $this->getJson('/api/v1/flowt/transactions?compensable_with='.$expense->id)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $income->id)->assertJsonPath('data.0.net_amount_minor', 1000);
})->with(['user', 'admin']);

it('defiende la lectura de enlaces con propietario o extremos ajenos aunque una fila mal formada exista', function () {
    $owner = flowtUser();
    $wallet = flowtWallet($owner);
    $expense = flowtPosted($owner, 'expense', 1000, [$wallet->id => -1000]);
    $income = flowtPosted($owner, 'income', 1000, [$wallet->id => 1000]);
    $foreign = flowtUser();
    $foreignWallet = flowtWallet($foreign);
    $foreignIncome = flowtPosted($foreign, 'income', 1000, [$foreignWallet->id => 1000]);
    TransactionCompensation::query()->create([
        'user_id' => $foreign->id, 'income_transaction_id' => $income->id,
        'expense_transaction_id' => $expense->id, 'amount_minor' => 1000,
    ]);
    TransactionCompensation::query()->create([
        'user_id' => $owner->id, 'income_transaction_id' => $foreignIncome->id,
        'expense_transaction_id' => $expense->id, 'amount_minor' => 1000,
    ]);
    Auth::forgetGuards();
    $this->actingAs($owner, 'web')->withSession(['session_version' => $owner->session_version]);
    foreach ([$expense, $income] as $movement) {
        $this->getJson('/api/v1/flowt/transactions/'.$movement->id)->assertOk()
            ->assertJsonPath('data.compensated_minor', 0)->assertJsonPath('data.net_amount_minor', 1000)->assertJsonPath('data.compensations', []);
    }
    $this->getJson('/api/v1/flowt/transactions?compensable_with='.$expense->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $income->id);
    $this->getJson('/api/v1/flowt/transactions?compensable_with='.$income->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $expense->id);
    $data = app(TransactionCompensations::class)->forTransactions($owner->id, [$expense, $income, $foreignIncome]);
    expect($data)->not->toHaveKey($foreignIncome->id)->and($data[$expense->id]['available_minor'])->toBe(1000);
});

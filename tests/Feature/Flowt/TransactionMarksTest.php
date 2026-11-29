<?php

use Flowt\Categories\Models\Category;
use Flowt\Receipts\Models\Receipt;
use Flowt\Transactions\Models\TransactionDismissal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
});

it('devuelve el código de la categoría y la sugerencia del lector sin pisar la categoría', function () {
    $food = Category::query()->whereNull('user_id')->where('code', 'alimentacion')->sole();
    $expense = flowtPosted($this->owner, 'expense', 1200, [$this->wallet->id => -1200], [
        'suggested_category_id' => $food->id, 'suggested_category_confidence' => 'alta',
    ]);
    $this->getJson('/api/v1/flowt/transactions/'.$expense->id)->assertOk()
        ->assertJsonPath('data.category', null)
        ->assertJsonPath('data.suggested_category', ['id' => $food->id, 'code' => 'alimentacion', 'label' => 'Alimentación', 'confidence' => 'alta']);
    $this->patchJson('/api/v1/flowt/transactions/'.$expense->id, ['category_id' => $food->id])->assertOk()
        ->assertJsonPath('data.category', ['id' => $food->id, 'code' => 'alimentacion', 'label' => 'Alimentación']);
});

it('marca ingresos y gastos internos al crear y al editar, pero no transferencias', function () {
    $other = flowtWallet($this->owner, ['name' => 'Otra']);
    $created = $this->postJson('/api/v1/flowt/transactions', [
        'kind' => 'income', 'concept' => 'Desde mi otra cuenta', 'amount_minor' => 5000, 'wallet_id' => $this->wallet->id, 'is_internal' => true,
    ])->assertCreated()->assertJsonPath('data.is_internal', true)->json('data.id');
    $this->patchJson('/api/v1/flowt/transactions/'.$created, ['is_internal' => false])->assertOk()->assertJsonPath('data.is_internal', false);
    $this->postJson('/api/v1/flowt/transactions', [
        'kind' => 'transfer', 'concept' => 'Traspaso', 'amount_minor' => 100, 'from_wallet_id' => $this->wallet->id, 'to_wallet_id' => $other->id, 'is_internal' => true,
    ])->assertUnprocessable()->assertJsonValidationErrors('is_internal');
    $transfer = flowtPosted($this->owner, 'transfer', 100, [$this->wallet->id => -100, $other->id => 100]);
    $this->patchJson('/api/v1/flowt/transactions/'.$transfer->id, ['is_internal' => true])->assertUnprocessable()->assertJsonValidationErrors('is_internal');
});

it('incluye el ticket con quién ha pagado en el movimiento y en el listado', function () {
    $expense = flowtPosted($this->owner, 'expense', 3000, [$this->wallet->id => -3000]);
    Receipt::query()->create([
        'user_id' => $this->owner->id, 'transaction_id' => $expense->id, 'merchant' => 'Restaurante',
        'lines' => [['description' => 'Menú', 'quantity' => 2, 'amount_minor' => 3000, 'people' => []]],
        'people' => [['name' => 'Yo', 'is_me' => true, 'amount_minor' => 1500], ['name' => 'Ana', 'is_me' => false, 'amount_minor' => 1500]],
    ]);
    $income = flowtPosted($this->owner, 'income', 1500, [$this->wallet->id => 1500], ['concept' => 'Bizum de Ana']);
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/compensations', ['allocations' => [['transaction_id' => $income->id, 'amount_minor' => 1500]]])->assertSuccessful();

    $this->getJson('/api/v1/flowt/transactions/'.$expense->id)->assertOk()
        ->assertJsonPath('data.receipt.merchant', 'Restaurante')->assertJsonPath('data.receipt.people.1.paid', true)->assertJsonPath('data.receipt.people.0.paid', false);
    $list = $this->getJson('/api/v1/flowt/transactions')->assertOk()->json('data');
    expect(collect($list)->firstWhere('id', $expense->id)['receipt']['total_minor'])->toBe(3000)
        ->and(collect($list)->firstWhere('id', $income->id)['receipt'])->toBeNull();
});

it('descarta duplicados en las dos direcciones de forma idempotente', function () {
    $a = flowtPosted($this->owner, 'expense', 999, [$this->wallet->id => -999]);
    $b = flowtPosted($this->owner, 'expense', 999, [$this->wallet->id => -999]);
    $url = '/api/v1/flowt/transactions/'.$a->id.'/duplicates/'.$b->id.'/dismiss';
    $this->postJson($url)->assertNoContent();
    $this->postJson($url)->assertNoContent();
    $this->getJson('/api/v1/flowt/transactions/'.$a->id)->assertJsonPath('data.dismissed_duplicate_ids', [$b->id]);
    $this->getJson('/api/v1/flowt/transactions/'.$b->id)->assertJsonPath('data.dismissed_duplicate_ids', [$a->id]);
    expect(TransactionDismissal::query()->count())->toBe(2);
    $this->postJson('/api/v1/flowt/transactions/'.$a->id.'/duplicates/'.$a->id.'/dismiss')->assertUnprocessable();

    $stranger = flowtUser();
    $foreign = flowtPosted($stranger, 'expense', 999, [flowtWallet($stranger)->id => -999]);
    $this->postJson('/api/v1/flowt/transactions/'.$a->id.'/duplicates/'.$foreign->id.'/dismiss')->assertNotFound();
});

it('descarta propuestas de compensación de un ingreso y guarda como mucho 200', function () {
    $income = flowtPosted($this->owner, 'income', 2000, [$this->wallet->id => 2000]);
    $expense = flowtPosted($this->owner, 'expense', 2000, [$this->wallet->id => -2000]);
    $this->postJson('/api/v1/flowt/transactions/'.$income->id.'/compensation-proposals/'.$expense->id.'/dismiss')->assertNoContent();
    $this->getJson('/api/v1/flowt/transactions/'.$income->id)->assertJsonPath('data.dismissed_compensation_ids', [$expense->id]);
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/compensation-proposals/'.$income->id.'/dismiss')->assertUnprocessable()->assertJsonValidationErrors('transaction');

    // La más antigua sale cuando entra la número 201.
    TransactionDismissal::query()->update(['created_at' => now()->subDays(2)]);
    foreach (range(1, 199) as $n) {
        TransactionDismissal::query()->create([
            'user_id' => $this->owner->id, 'kind' => 'compensation', 'transaction_id' => $income->id,
            'other_transaction_id' => flowtPosted($this->owner, 'expense', 100, [$this->wallet->id => -100])->id,
        ])->forceFill(['created_at' => now()->subDay()])->save();
    }
    $newest = flowtPosted($this->owner, 'expense', 100, [$this->wallet->id => -100]);
    $this->postJson('/api/v1/flowt/transactions/'.$income->id.'/compensation-proposals/'.$newest->id.'/dismiss')->assertNoContent();
    $ids = $this->getJson('/api/v1/flowt/transactions/'.$income->id)->json('data.dismissed_compensation_ids');
    expect($ids)->toHaveCount(200)->not->toContain($expense->id)->and(end($ids))->toBe($newest->id);
});

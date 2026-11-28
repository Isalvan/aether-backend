<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner);
    $this->expense = flowtPosted($this->owner, 'expense', 3000, [$this->wallet->id => -3000], ['concept' => 'Mercadona', 'occurred_at' => '2026-11-10T12:00:00Z']);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
    // Yo 10,00 €, Ana 10,00 €, Luis 10,00 €.
    $this->putJson('/api/v1/flowt/transactions/'.$this->expense->id.'/receipt', [
        'merchant' => 'Mercadona', 'lines' => [['description' => 'Compra', 'amount_minor' => 3000]],
        'people' => [['name' => 'Yo', 'is_me' => true], ['name' => 'Ana'], ['name' => 'Luis']],
    ])->assertOk();
});

function receiptIncome($test, int $amount, string $concept, string $date)
{
    return flowtPosted($test->owner, 'income', $amount, [$test->wallet->id => $amount], ['concept' => $concept, 'occurred_at' => $date]);
}

function receiptPayments($test): array
{
    return $test->getJson('/api/v1/flowt/transactions/'.$test->expense->id.'/receipt/payments')->assertOk()->json('data');
}

it('propone el Bizum de vuelta y sube la confianza si nombra a la persona', function () {
    $ana = receiptIncome($this, 1000, 'Bizum de ANA García', '2026-11-13T09:00:00Z');
    $anonymous = receiptIncome($this, 1000, 'Bizum recibido', '2026-11-12T09:00:00Z');
    $payments = receiptPayments($this);

    expect($payments)->toHaveCount(2)
        ->and($payments[0])->toMatchArray(['person' => 1, 'name' => 'Ana', 'confidence' => 'high', 'reason' => 'Parte de Ana del ticket de Mercadona'])
        ->and($payments[0]['transaction']['id'])->toBe($ana->id)
        ->and($payments[1])->toMatchArray(['person' => 1, 'confidence' => 'low'])
        ->and($payments[1]['transaction']['id'])->toBe($anonymous->id);
});

it('descarta importes distintos, fuera de plazo, anteriores al gasto y gastos', function () {
    receiptIncome($this, 999, 'Bizum Ana', '2026-11-12T09:00:00Z');
    receiptIncome($this, 1000, 'Bizum Ana', '2026-12-20T09:00:00Z');
    receiptIncome($this, 1000, 'Bizum Ana', '2026-11-08T09:00:00Z');
    flowtPosted($this->owner, 'expense', 1000, [$this->wallet->id => -1000], ['concept' => 'Ana', 'occurred_at' => '2026-11-12T09:00:00Z']);
    expect(receiptPayments($this))->toBe([]);
});

it('marca como pagada a la persona compensada y deja de proponerla', function () {
    $ana = receiptIncome($this, 1000, 'Bizum Ana', '2026-11-12T09:00:00Z');
    $luis = receiptIncome($this, 1000, 'Bizum Luis', '2026-11-14T09:00:00Z');
    $this->postJson('/api/v1/flowt/transactions/'.$this->expense->id.'/compensations', [
        'allocations' => [['transaction_id' => $ana->id, 'amount_minor' => 1000]],
    ])->assertSuccessful();

    $this->getJson('/api/v1/flowt/transactions/'.$this->expense->id.'/receipt')->assertOk()
        ->assertJsonPath('data.people.0.paid', false)->assertJsonPath('data.people.1.paid', true)->assertJsonPath('data.people.2.paid', false);
    $payments = receiptPayments($this);
    expect($payments)->toHaveCount(1)
        ->and($payments[0])->toMatchArray(['person' => 2, 'name' => 'Luis', 'confidence' => 'high'])
        ->and($payments[0]['transaction']['id'])->toBe($luis->id);
});

it('con un solo importe pendiente la confianza es media', function () {
    $this->putJson('/api/v1/flowt/transactions/'.$this->expense->id.'/receipt', [
        'merchant' => 'Mercadona', 'lines' => [['description' => 'A', 'amount_minor' => 2000, 'people' => [0]], ['description' => 'B', 'amount_minor' => 1000, 'people' => [1]]],
        'people' => [['name' => 'Yo', 'is_me' => true], ['name' => 'Ana']],
    ])->assertOk();
    receiptIncome($this, 1000, 'Transferencia', '2026-11-11T09:00:00Z');
    expect(receiptPayments($this)[0])->toMatchArray(['person' => 1, 'confidence' => 'medium']);
});

it('no muestra pagos de un ticket ajeno', function () {
    $intruder = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($intruder, 'web')->withSession(['session_version' => $intruder->session_version]);
    $this->getJson('/api/v1/flowt/transactions/'.$this->expense->id.'/receipt/payments')->assertNotFound();
});

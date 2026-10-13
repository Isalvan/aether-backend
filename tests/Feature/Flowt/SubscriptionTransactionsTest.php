<?php

use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
    $this->subscription = Subscription::query()->create([
        'user_id' => $this->owner->id, 'name' => 'Servicio', 'total_amount_minor' => 999, 'currency' => 'EUR',
        'frequency' => 'monthly', 'category' => 'software', 'color' => '#8b5cf6', 'start_date' => '2026-01-01', 'payment_day' => 1,
    ]);
    $this->body = ['kind' => 'expense', 'concept' => 'Cuota', 'amount_minor' => 999, 'wallet_id' => $this->wallet->id];
});

it('enlaza un gasto devuelve la suscripción y permite filtrar sin perder el enlace al borrar', function () {
    $response = $this->postJson('/api/v1/flowt/transactions', [...$this->body, 'subscription_id' => $this->subscription->id])->assertCreated()
        ->assertJsonPath('data.subscription.id', $this->subscription->id)->assertJsonPath('data.subscription.name', 'Servicio');
    $id = $response->json('data.id');
    $this->postJson('/api/v1/flowt/transactions', $this->body)->assertCreated()->assertJsonPath('data.subscription', null);
    $this->getJson('/api/v1/flowt/transactions?subscription_id='.$this->subscription->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    $this->deleteJson('/api/v1/flowt/subscriptions/'.$this->subscription->id)->assertNoContent();
    expect(Transaction::query()->findOrFail($id)->subscription_id)->toBe($this->subscription->id);
    $this->getJson('/api/v1/flowt/transactions/'.$id)->assertOk()->assertJsonPath('data.subscription.id', $this->subscription->id)->assertJsonPath('data.subscription.name', 'Servicio');
    $this->getJson('/api/v1/flowt/transactions?subscription_id='.$this->subscription->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.subscription.name', 'Servicio');
    $this->postJson('/api/v1/flowt/transactions', [...$this->body, 'subscription_id' => $this->subscription->id])->assertUnprocessable()->assertJsonValidationErrors('subscription_id');
});

it('edita y retira el enlace sin cambiar asientos ni saldo', function () {
    $id = $this->postJson('/api/v1/flowt/transactions', $this->body)->assertCreated()->json('data.id');
    $before = Transaction::query()->findOrFail($id)->entries()->get()->map->getAttributes()->all();
    $this->patchJson('/api/v1/flowt/transactions/'.$id, ['subscription_id' => $this->subscription->id])->assertOk()->assertJsonPath('data.subscription.id', $this->subscription->id);
    $this->patchJson('/api/v1/flowt/transactions/'.$id, ['subscription_id' => null])->assertOk()->assertJsonPath('data.subscription', null);
    expect(Transaction::query()->findOrFail($id)->entries()->get()->map->getAttributes()->all())->toBe($before)
        ->and(app(WalletBalances::class)->forWallet($this->owner->id, $this->wallet->id))->toBe(-999);
});

it('rechaza enlaces en ingresos y transferencias tanto al crear como al editar', function (string $kind) {
    $body = [...$this->body, 'kind' => $kind];
    if ($kind === 'transfer') {
        unset($body['wallet_id']);
        $body['from_wallet_id'] = $this->wallet->id;
        $body['to_wallet_id'] = flowtWallet($this->owner)->id;
    }
    $this->postJson('/api/v1/flowt/transactions', [...$body, 'subscription_id' => $this->subscription->id])->assertUnprocessable()->assertJsonValidationErrors('subscription_id');
    expect(Transaction::query()->count())->toBe(0);
    $id = $this->postJson('/api/v1/flowt/transactions', $body)->assertCreated()->json('data.id');
    $before = Transaction::query()->findOrFail($id)->fresh()->getAttributes();
    $this->patchJson('/api/v1/flowt/transactions/'.$id, ['subscription_id' => $this->subscription->id])->assertUnprocessable()->assertJsonValidationErrors('subscription_id');
    expect(Transaction::query()->findOrFail($id)->fresh()->getAttributes())->toBe($before);
})->with(['income', 'transfer']);

it('rechaza suscripción ajena igual que inexistente al crear y editar', function () {
    $other = flowtUser();
    $foreign = $this->subscription->replicate();
    $foreign->user_id = $other->id;
    $foreign->save();
    $missing = (string) Str::uuid();
    $responses = [];
    foreach ([$foreign->id, $missing] as $subscriptionId) {
        $responses[] = $this->postJson('/api/v1/flowt/transactions', [...$this->body, 'subscription_id' => $subscriptionId])->assertUnprocessable()->assertJsonValidationErrors('subscription_id')->json();
    }
    expect($responses[0])->toEqual($responses[1]);
    $id = $this->postJson('/api/v1/flowt/transactions', $this->body)->assertCreated()->json('data.id');
    $a = $this->patchJson('/api/v1/flowt/transactions/'.$id, ['subscription_id' => $foreign->id])->assertUnprocessable()->json();
    $b = $this->patchJson('/api/v1/flowt/transactions/'.$id, ['subscription_id' => $missing])->assertUnprocessable()->json();
    expect($a)->toEqual($b);
    $this->getJson('/api/v1/flowt/transactions?subscription_id='.$foreign->id)->assertOk()->assertJsonCount(0, 'data');
});

it('mantiene la suscripción eliminada al editar otros campos y rechaza volver a asignarla', function () {
    $id = $this->postJson('/api/v1/flowt/transactions', [...$this->body, 'subscription_id' => $this->subscription->id])->assertCreated()->json('data.id');
    $this->subscription->delete();
    $this->patchJson('/api/v1/flowt/transactions/'.$id, ['notes' => 'Nota'])->assertOk()->assertJsonPath('data.subscription.id', $this->subscription->id);
    $this->patchJson('/api/v1/flowt/transactions/'.$id, ['subscription_id' => $this->subscription->id])->assertUnprocessable()->assertJsonValidationErrors('subscription_id');
});

it('carga las suscripciones del listado en una sola consulta de lote', function () {
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/flowt/transactions', [...$this->body, 'subscription_id' => $this->subscription->id])->assertCreated();
    }
    $connection = Transaction::query()->getConnection();
    $connection->enableQueryLog();
    $connection->flushQueryLog();
    try {
        $this->getJson('/api/v1/flowt/transactions')->assertOk()->assertJsonCount(5, 'data');
        $queries = collect($connection->getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'flowt_subscriptions'));
        expect($queries)->toHaveCount(1);
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
});

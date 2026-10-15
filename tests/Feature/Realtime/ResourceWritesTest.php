<?php

use Flowt\Settings\Models\FlowtSettings;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Actions\RecordTransaction;
use Flowt\Transactions\Models\FinancialAccount;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Platform\Notifications\Actions\SendNotification;
use Platform\Realtime\Actions\NotifyChange;
use Platform\Realtime\Events\ResourceChanged;

uses(DatabaseMigrations::class);

/** @param list<string> $ids */
function assertRealtimeChange(string $userId, string $resource, string $action, array $ids, string $app = 'flowt'): void
{
    $matching = Event::dispatched(ResourceChanged::class, fn (ResourceChanged $event): bool => $event->broadcastOn()[0]->name === 'private-users.'.$userId
        && $event->app === $app && $event->resource === $resource && $event->action === $action);
    expect($matching)->toHaveCount(1);
    $expectedIds = $ids;
    $actualIds = $matching->first()[0]->ids;
    sort($expectedIds);
    sort($actualIds);
    expect($actualIds)->toBe($expectedIds);
}

beforeEach(function () {
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
    $this->withoutMiddleware(ThrottleRequests::class);
    Event::fake([ResourceChanged::class]);
});

it('avisa del movimiento creado y de sus carteras y banco sin datos financieros', function () {
    $bank = FinancialAccount::query()->create(['user_id' => $this->owner->id, 'name' => 'Banco sintético', 'currency' => 'EUR']);
    $response = $this->postJson('/api/v1/flowt/transactions', [
        'kind' => 'income', 'concept' => 'Concepto privado sintético', 'amount_minor' => 1250,
        'wallet_id' => $this->wallet->id, 'financial_account_id' => $bank->id,
    ])->assertCreated();
    assertRealtimeChange($this->owner->id, 'transactions', 'created', [$response->json('data.id')]);
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$this->wallet->id]);
    assertRealtimeChange($this->owner->id, 'banks', 'updated', [$bank->id]);
    Event::assertDispatched(ResourceChanged::class, 3);
    foreach (Event::dispatched(ResourceChanged::class) as [$event]) {
        expect(array_keys($event->broadcastWith()))->toBe(['app', 'resource', 'action', 'ids'])
            ->and(json_encode($event->broadcastWith()))->not->toContain('Concepto privado', 'Banco sintético');
    }
});

it('avisa una sola vez al anular y no vuelve a avisar de la anulación repetida', function () {
    $otherWallet = flowtWallet($this->owner);
    $transaction = flowtPosted($this->owner, 'transfer', 100, [$this->wallet->id => -100, $otherWallet->id => 100]);
    $this->postJson('/api/v1/flowt/transactions/'.$transaction->id.'/void')->assertOk();
    assertRealtimeChange($this->owner->id, 'transactions', 'voided', [$transaction->id]);
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$this->wallet->id, $otherWallet->id]);
    Event::assertDispatched(ResourceChanged::class, 2);
    $this->postJson('/api/v1/flowt/transactions/'.$transaction->id.'/void')->assertOk();
    Event::assertDispatched(ResourceChanged::class, 2);
});

it('al corregir une las carteras antiguas y nuevas y avisa de ambos movimientos', function () {
    $otherWallet = flowtWallet($this->owner);
    $bank = FinancialAccount::query()->create(['user_id' => $this->owner->id, 'name' => 'Banco sintético', 'currency' => 'EUR']);
    $original = flowtPosted($this->owner, 'income', 100, [$this->wallet->id => 100], ['financial_account_id' => $bank->id]);
    $response = $this->postJson('/api/v1/flowt/transactions/'.$original->id.'/correct', [
        'kind' => 'income', 'concept' => 'Corrección sintética', 'amount_minor' => 200, 'wallet_id' => $otherWallet->id,
    ])->assertCreated();
    assertRealtimeChange($this->owner->id, 'transactions', 'voided', [$original->id]);
    assertRealtimeChange($this->owner->id, 'transactions', 'created', [$response->json('data.id')]);
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$this->wallet->id, $otherWallet->id]);
    assertRealtimeChange($this->owner->id, 'banks', 'updated', [$bank->id]);
    Event::assertDispatched(ResourceChanged::class, 4);
});

it('al editar invalida el banco anterior y el nuevo junto con la cartera', function () {
    $banks = collect(['Banco uno', 'Banco dos'])->map(fn (string $name): FinancialAccount => FinancialAccount::query()->create(['user_id' => $this->owner->id, 'name' => $name, 'currency' => 'EUR']));
    $transaction = flowtPosted($this->owner, 'income', 100, [$this->wallet->id => 100], ['financial_account_id' => $banks[0]->id]);
    $this->patchJson('/api/v1/flowt/transactions/'.$transaction->id, ['financial_account_id' => $banks[1]->id])->assertOk();
    assertRealtimeChange($this->owner->id, 'transactions', 'updated', [$transaction->id]);
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$this->wallet->id]);
    assertRealtimeChange($this->owner->id, 'banks', 'updated', $banks->pluck('id')->all());
});

it('avisa de ambos lados y sus carteras al crear y quitar una compensación', function () {
    $otherWallet = flowtWallet($this->owner);
    $income = flowtPosted($this->owner, 'income', 100, [$this->wallet->id => 100]);
    $expense = flowtPosted($this->owner, 'expense', 100, [$otherWallet->id => -100]);
    $path = '/api/v1/flowt/transactions/'.$income->id.'/compensations';
    $this->postJson($path, ['allocations' => [['transaction_id' => $expense->id, 'amount_minor' => 50]]])->assertOk();
    assertRealtimeChange($this->owner->id, 'transactions', 'updated', [$income->id, $expense->id]);
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$this->wallet->id, $otherWallet->id]);
    Event::fake([ResourceChanged::class]);
    $this->deleteJson($path.'/'.$expense->id)->assertOk();
    assertRealtimeChange($this->owner->id, 'transactions', 'updated', [$income->id, $expense->id]);
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$this->wallet->id, $otherWallet->id]);
});

it('avisa al crear editar ordenar y eliminar carteras', function () {
    $id = $this->postJson('/api/v1/flowt/wallets', ['name' => 'Nueva'])->assertCreated()->json('data.id');
    assertRealtimeChange($this->owner->id, 'wallets', 'created', [$id]);
    Event::fake([ResourceChanged::class]);
    $this->patchJson('/api/v1/flowt/wallets/'.$id, ['name' => 'Editada'])->assertOk();
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$id]);
    Event::fake([ResourceChanged::class]);
    $this->putJson('/api/v1/flowt/wallets/order', ['wallet_ids' => [$id, $this->wallet->id]])->assertOk();
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$id, $this->wallet->id]);
    Event::fake([ResourceChanged::class]);
    $this->deleteJson('/api/v1/flowt/wallets/'.$id)->assertNoContent();
    assertRealtimeChange($this->owner->id, 'wallets', 'deleted', [$id]);
});

it('cubre subsanaciones devoluciones y ajustes mediante la contabilización común', function () {
    $borrower = flowtWallet($this->owner, [
        'top_up_target_minor' => 100, 'top_up_source_wallet_id' => $this->wallet->id,
    ]);
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/top-up')->assertCreated();
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$borrower->id, $this->wallet->id]);
    Event::assertDispatched(ResourceChanged::class, fn (ResourceChanged $event): bool => $event->resource === 'transactions' && $event->action === 'created');
    Event::assertDispatched(ResourceChanged::class, 2);
    Event::fake([ResourceChanged::class]);
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/debt/settle')->assertCreated();
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$borrower->id, $this->wallet->id]);
    Event::assertDispatched(ResourceChanged::class, 2);
    Event::fake([ResourceChanged::class]);
    $this->postJson('/api/v1/flowt/wallets/'.$borrower->id.'/reconcile', ['delta_minor' => 50])->assertCreated();
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$borrower->id]);
    Event::assertDispatched(ResourceChanged::class, 2);
});

it('avisa al crear editar anclar y eliminar bancos', function () {
    $id = $this->postJson('/api/v1/flowt/banks', ['name' => 'Banco sintético'])->assertCreated()->json('data.id');
    assertRealtimeChange($this->owner->id, 'banks', 'created', [$id]);
    Event::fake([ResourceChanged::class]);
    $this->patchJson('/api/v1/flowt/banks/'.$id, ['name' => 'Banco editado'])->assertOk();
    assertRealtimeChange($this->owner->id, 'banks', 'updated', [$id]);
    Event::fake([ResourceChanged::class]);
    $this->putJson('/api/v1/flowt/banks/'.$id.'/anchor', ['balance_minor' => 100])->assertOk();
    assertRealtimeChange($this->owner->id, 'banks', 'updated', [$id]);
    Event::fake([ResourceChanged::class]);
    $this->deleteJson('/api/v1/flowt/banks/'.$id)->assertNoContent();
    assertRealtimeChange($this->owner->id, 'banks', 'deleted', [$id]);
});

it('avisa de suscripciones y de la cartera que se crea y recalcula', function () {
    $id = $this->postJson('/api/v1/flowt/subscriptions', [
        'name' => 'Servicio sintético', 'total_amount_minor' => 1000, 'frequency' => 'monthly', 'category' => 'otros',
    ])->assertCreated()->json('data.id');
    $wallet = Wallet::query()->where('user_id', $this->owner->id)->where('wallet_type', 'subscriptions')->firstOrFail();
    assertRealtimeChange($this->owner->id, 'subscriptions', 'created', [$id]);
    assertRealtimeChange($this->owner->id, 'wallets', 'created', [$wallet->id]);
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$wallet->id]);
    Event::fake([ResourceChanged::class]);
    $this->patchJson('/api/v1/flowt/subscriptions/'.$id, ['total_amount_minor' => 2000])->assertOk();
    assertRealtimeChange($this->owner->id, 'subscriptions', 'updated', [$id]);
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$wallet->id]);
    Event::fake([ResourceChanged::class]);
    $this->deleteJson('/api/v1/flowt/subscriptions/'.$id)->assertNoContent();
    assertRealtimeChange($this->owner->id, 'subscriptions', 'deleted', [$id]);
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$wallet->id]);
});

it('avisa del recálculo programado sin esperar a una petición HTTP', function () {
    $wallet = flowtWallet($this->owner, ['wallet_type' => 'subscriptions', 'allocation_type' => 'fixed', 'fixed_allocation_minor' => 1000]);
    Subscription::query()->create([
        'user_id' => $this->owner->id, 'name' => 'Servicio sintético', 'currency' => 'EUR',
        'total_amount_minor' => 1000, 'frequency' => 'monthly', 'category' => 'otros',
        'start_date' => '2026-01-01', 'payment_day' => 1, 'color' => '#123abc', 'wallet_id' => $wallet->id,
        'cancel_effective_date' => '2026-01-02',
    ]);
    $this->artisan('flowt:subscriptions:sync')->assertSuccessful();
    assertRealtimeChange($this->owner->id, 'wallets', 'updated', [$wallet->id]);
});

it('avisa al crear editar y eliminar categorías', function () {
    $id = $this->postJson('/api/v1/flowt/categories', ['label' => 'Sintética', 'kind' => 'both'])->assertCreated()->json('data.id');
    assertRealtimeChange($this->owner->id, 'categories', 'created', [$id]);
    Event::fake([ResourceChanged::class]);
    $this->patchJson('/api/v1/flowt/categories/'.$id, ['label' => 'Editada'])->assertOk();
    assertRealtimeChange($this->owner->id, 'categories', 'updated', [$id]);
    Event::fake([ResourceChanged::class]);
    $this->deleteJson('/api/v1/flowt/categories/'.$id)->assertNoContent();
    assertRealtimeChange($this->owner->id, 'categories', 'deleted', [$id]);
});

it('avisa de ajustes y cambios de PIN sin incluir el PIN ni su hash', function () {
    $this->putJson('/api/v1/flowt/settings', ['weekly_hours' => 40])->assertOk();
    assertRealtimeChange($this->owner->id, 'settings', 'updated', [$this->owner->id]);
    Event::fake([ResourceChanged::class]);
    $this->putJson('/api/v1/flowt/settings/pin', ['pin' => '1234'])->assertNoContent();
    assertRealtimeChange($this->owner->id, 'settings', 'updated', [$this->owner->id]);
    $hash = FlowtSettings::forUser($this->owner->id)->privacy_pin_hash;
    foreach (Event::dispatched(ResourceChanged::class) as [$event]) {
        expect($event->broadcastWith())->toBe(['app' => 'flowt', 'resource' => 'settings', 'action' => 'updated', 'ids' => [$this->owner->id]])
            ->and(json_encode($event->broadcastWith()))->not->toContain($hash);
    }
    Event::fake([ResourceChanged::class]);
    $this->deleteJson('/api/v1/flowt/settings/pin', ['current_pin' => '1234'])->assertNoContent();
    assertRealtimeChange($this->owner->id, 'settings', 'updated', [$this->owner->id]);
});

it('avisa de una notificación solo al destinatario después del commit', function () {
    $recipient = flowtUser();
    DB::beginTransaction();
    $notification = app(SendNotification::class)->execute($recipient->id, 'platform.test', 'Título sintético', 'Cuerpo sintético');
    app(NotifyChange::class)->flush();
    Event::assertNotDispatched(ResourceChanged::class);
    DB::commit();
    app(NotifyChange::class)->flush();
    assertRealtimeChange($recipient->id, 'notifications', 'created', [$notification->id], 'platform');
    Event::assertDispatched(ResourceChanged::class, 1);
});

it('no avisa de escrituras reales revertidas ni de accesos ajenos', function () {
    DB::beginTransaction();
    app(RecordTransaction::class)->execute($this->owner->id, ['kind' => 'income', 'concept' => 'Sintético', 'amount_minor' => 100], [
        ['wallet_id' => $this->wallet->id, 'amount_minor' => 100, 'wallet_field' => 'wallet_id'],
    ]);
    app(SendNotification::class)->execute($this->owner->id, 'platform.test', 'Título sintético', 'Cuerpo sintético');
    DB::rollBack();
    app(NotifyChange::class)->flush();
    Event::assertNotDispatched(ResourceChanged::class);
    $other = flowtUser();
    $wallet = flowtWallet($other);
    $this->patchJson('/api/v1/flowt/wallets/'.$wallet->id, ['name' => 'Cambio ajeno'])->assertNotFound();
    Event::assertNotDispatched(ResourceChanged::class);
});

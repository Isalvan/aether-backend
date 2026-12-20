<?php

use Flowt\Wallets\Actions\WalletMutation;
use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Enums\UserRole;

uses(RefreshDatabase::class);

beforeEach(function () {
    Auth::forgetGuards();
});

it('bloquea el usuario antes que las carteras al retirar efectivo y crear su cartera', function () {
    $user = flowtUser();
    $source = flowtWallet($user, ['wallet_type' => 'primary']);
    flowtPosted($user, 'income', 1000, [$source->id => 1000]);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);

    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/from "(users|flowt_wallets)".*for (?:no key )?update$/i', $query->sql, $match) === 1) {
            $locks[] = $match[1];
        }
    });

    $this->postJson('/api/v1/flowt/wallets/'.$source->id.'/cash-withdrawal', ['amount_minor' => 400, 'concept' => 'Cajero'])
        ->assertCreated()->assertJsonPath('data.wallet.wallet_type', 'cash')->assertJsonPath('data.wallet.balance_minor', 400);
    expect(array_values(array_unique($locks)))->toBe(['users', 'flowt_wallets']);
});

it('creates a wallet with the configured defaults', function () {
    $user = flowtUser();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);

    $this->postJson('/api/v1/flowt/wallets', ['name' => 'Ahorro'])->assertCreated()
        ->assertJsonPath('data.name', 'Ahorro')->assertJsonPath('data.currency', config('flowt.currencies')[0])
        ->assertJsonPath('data.wallet_type', 'standard')->assertJsonPath('data.allocation_type', 'none')
        ->assertJsonPath('data.fixed_allocation_minor', null)->assertJsonPath('data.allocation_basis_points', null)
        ->assertJsonPath('data.goal_amount_minor', null)->assertJsonPath('data.cap_at_goal', false)
        ->assertJsonPath('data.is_active', true)->assertJsonPath('data.sort_order', 0)->assertJsonPath('data.balance_minor', 0)
        ->assertJsonStructure(['data' => ['id', 'created_at', 'updated_at']]);
});

it('creates each allocation type at the end', function (array $allocation) {
    $user = flowtUser();
    flowtWallet($user, ['sort_order' => 3]);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->postJson('/api/v1/flowt/wallets', ['name' => 'Nueva', ...$allocation])->assertCreated()
        ->assertJsonPath('data.allocation_type', $allocation['allocation_type'])->assertJsonPath('data.sort_order', 4);
})->with([
    'fija' => [['allocation_type' => 'fixed', 'fixed_allocation_minor' => 1250]],
    'porcentaje' => [['allocation_type' => 'percentage', 'allocation_basis_points' => 10000]],
    'resto' => [['allocation_type' => 'remainder']],
    'ninguna' => [['allocation_type' => 'none']],
]);

it('rejects invalid wallet fields without persisting or auditing', function (array $fields, string $field) {
    $user = flowtUser();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->postJson('/api/v1/flowt/wallets', ['name' => 'Nueva', ...$fields])->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Wallet::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'like', 'flowt.wallet.%')->count())->toBe(0);
})->with([
    'nombre vacío' => [['name' => ''], 'name'],
    'nombre largo' => [['name' => str_repeat('a', 101)], 'name'],
    'divisa' => [['currency' => 'JPY'], 'currency'],
    'tipo' => [['wallet_type' => 'unknown'], 'wallet_type'],
    'aportación' => [['allocation_type' => 'unknown'], 'allocation_type'],
    'fija sin importe' => [['allocation_type' => 'fixed'], 'fixed_allocation_minor'],
    'porcentaje sin puntos' => [['allocation_type' => 'percentage'], 'allocation_basis_points'],
    'fija con puntos' => [['allocation_type' => 'fixed', 'fixed_allocation_minor' => 1, 'allocation_basis_points' => 1], 'allocation_basis_points'],
    'porcentaje con fijo' => [['allocation_type' => 'percentage', 'allocation_basis_points' => 1, 'fixed_allocation_minor' => 1], 'fixed_allocation_minor'],
    'none con fijo' => [['fixed_allocation_minor' => 1], 'fixed_allocation_minor'],
    'resto con puntos' => [['allocation_type' => 'remainder', 'allocation_basis_points' => 1], 'allocation_basis_points'],
    'puntos negativos' => [['allocation_type' => 'percentage', 'allocation_basis_points' => -1], 'allocation_basis_points'],
    'puntos altos' => [['allocation_type' => 'percentage', 'allocation_basis_points' => 10001], 'allocation_basis_points'],
    'puntos decimales' => [['allocation_type' => 'percentage', 'allocation_basis_points' => 1.5], 'allocation_basis_points'],
    'fijo decimal' => [['allocation_type' => 'fixed', 'fixed_allocation_minor' => 12.5], 'fixed_allocation_minor'],
    'fijo negativo' => [['allocation_type' => 'fixed', 'fixed_allocation_minor' => -1], 'fixed_allocation_minor'],
    'fijo cadena' => [['allocation_type' => 'fixed', 'fixed_allocation_minor' => '1250'], 'fixed_allocation_minor'],
    'fijo máximo' => [['allocation_type' => 'fixed', 'fixed_allocation_minor' => 1000000000001], 'fixed_allocation_minor'],
    'objetivo decimal' => [['goal_amount_minor' => 1.5], 'goal_amount_minor'],
    'objetivo negativo' => [['goal_amount_minor' => -1], 'goal_amount_minor'],
    'objetivo máximo' => [['goal_amount_minor' => 1000000000001], 'goal_amount_minor'],
    'tope inválido' => [['cap_at_goal' => 'yes'], 'cap_at_goal'],
]);

it('allows zero allocation and goal amounts', function () {
    $user = flowtUser();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->postJson('/api/v1/flowt/wallets', ['name' => 'Cero', 'allocation_type' => 'fixed', 'fixed_allocation_minor' => 0, 'goal_amount_minor' => 0])->assertCreated();
    $this->postJson('/api/v1/flowt/wallets', ['name' => 'Cero', 'allocation_type' => 'percentage', 'allocation_basis_points' => 0])->assertCreated();
});

it('translates a database uniqueness violation and rolls the entire mutation back', function () {
    $user = flowtUser();
    $primary = flowtWallet($user, ['wallet_type' => 'primary']);
    expect(fn () => app(WalletMutation::class)->execute($user, function () use ($user, $primary) {
        $primary->update(['name' => 'No guardar']);

        return flowtWallet($user, ['wallet_type' => 'primary']);
    }))->toThrow(WalletException::class, 'Ya existe una cartera activa de este tipo en la divisa.');
    expect($primary->fresh()->name)->toBe('Cartera')
        ->and(Wallet::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('enforces active special types by currency including restoration', function (string $type) {
    $user = flowtUser();
    $first = flowtWallet($user, ['wallet_type' => $type]);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    if ($type === 'subscriptions') {
        $this->postJson('/api/v1/flowt/wallets', ['name' => 'Segunda', 'wallet_type' => $type])->assertUnprocessable()->assertJsonValidationErrors('wallet_type');
    }
    $this->postJson('/api/v1/flowt/wallets', ['name' => 'USD', 'wallet_type' => $type, 'currency' => 'USD'])->assertCreated();
    $this->patchJson('/api/v1/flowt/wallets/'.$first->id, ['is_active' => false])->assertOk();
    $this->postJson('/api/v1/flowt/wallets', ['name' => 'Segunda', 'wallet_type' => $type])->assertCreated();
    $this->patchJson('/api/v1/flowt/wallets/'.$first->id, ['is_active' => true])->assertUnprocessable()->assertJsonValidationErrors('wallet_type');
    expect($first->fresh()->is_active)->toBeFalse();
})->with(['primary', 'subscriptions']);

it('updates fields while keeping currency immutable and validating the merged allocation', function () {
    $user = flowtUser();
    $wallet = flowtWallet($user, ['allocation_type' => 'fixed', 'fixed_allocation_minor' => 10]);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $url = '/api/v1/flowt/wallets/'.$wallet->id;
    $this->patchJson($url, ['currency' => 'USD'])->assertUnprocessable()->assertJsonValidationErrors('currency');
    $this->patchJson($url, ['allocation_type' => 'percentage', 'allocation_basis_points' => 20])->assertUnprocessable()->assertJsonValidationErrors('fixed_allocation_minor');
    $this->patchJson($url, ['currency' => 'EUR', 'name' => 'Editada', 'allocation_type' => 'percentage', 'fixed_allocation_minor' => null, 'allocation_basis_points' => 20, 'goal_amount_minor' => 500, 'cap_at_goal' => true])
        ->assertOk()->assertJsonPath('data.name', 'Editada')->assertJsonPath('data.allocation_basis_points', 20)->assertJsonPath('data.cap_at_goal', true);
});

it('lists and shows posted balances with inactive filtering and totals by currency', function () {
    $user = flowtUser();
    $main = flowtWallet($user);
    $inactive = flowtWallet($user, ['is_active' => false, 'sort_order' => 1]);
    $usd = flowtWallet($user, ['currency' => 'USD', 'sort_order' => 2]);
    flowtPosted($user, 'income', 1250, [$main->id => 1250]);
    flowtPosted($user, 'expense', 200, [$main->id => -200]);
    flowtPosted($user, 'income', 300, [$inactive->id => 300]);
    flowtPosted($user, 'income', 500, [$usd->id => 500], ['currency' => 'USD']);
    $voided = flowtPosted($user, 'expense', 900, [$main->id => -900]);
    $voided->forceFill(['status' => 'voided', 'voided_at' => now()])->save();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->getJson('/api/v1/flowt/wallets')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.balance_minor', 1050)
        ->assertJsonPath('meta.totals', [['currency' => 'EUR', 'balance_minor' => 1050], ['currency' => 'USD', 'balance_minor' => 500]]);
    $this->getJson('/api/v1/flowt/wallets?include_inactive=false')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/flowt/wallets?include_inactive=true')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.totals.0.balance_minor', 1350);
    $this->getJson('/api/v1/flowt/wallets/'.$main->id)->assertOk()->assertJsonPath('data.balance_minor', 1050);
    $this->patchJson('/api/v1/flowt/wallets/'.$main->id, ['is_active' => false])->assertOk()->assertJsonPath('data.balance_minor', 1050);
});

it('uses one grouped balance query for the entire list', function () {
    $user = flowtUser();
    flowtWallet($user);
    flowtWallet($user);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        if (str_contains($query->sql, 'flowt_transaction_entries')) {
            $queries[] = $query->sql;
        }
    });
    $this->getJson('/api/v1/flowt/wallets')->assertOk()->assertJsonCount(2, 'data');
    expect($queries)->toHaveCount(1);
});

it('deletes only wallets without history and hides deleted wallets', function (bool $voided) {
    $user = flowtUser();
    $empty = flowtWallet($user);
    $history = flowtWallet($user);
    $transaction = flowtPosted($user, 'income', 100, [$history->id => 100]);
    if ($voided) {
        $transaction->forceFill(['status' => 'voided', 'voided_at' => now()])->save();
    }
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->deleteJson('/api/v1/flowt/wallets/'.$empty->id)->assertNoContent();
    $this->getJson('/api/v1/flowt/wallets')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $history->id);
    $this->deleteJson('/api/v1/flowt/wallets/'.$history->id)->assertConflict()->assertExactJson(['message' => 'La cartera tiene movimientos y no se puede eliminar. Puedes archivarla.']);
    expect(Wallet::query()->whereKey($empty->id)->exists())->toBeFalse()
        ->and(Wallet::withTrashed()->findOrFail($empty->id)->trashed())->toBeTrue()
        ->and($history->fresh())->not->toBeNull();
    $missing = $this->getJson('/api/v1/flowt/wallets/'.Str::uuid7())->assertNotFound()->json();
    $this->getJson('/api/v1/flowt/wallets/'.$empty->id)->assertNotFound()->assertExactJson($missing);
    $this->patchJson('/api/v1/flowt/wallets/'.$empty->id, ['name' => 'Cambio'])->assertNotFound()->assertExactJson($missing);
    $this->deleteJson('/api/v1/flowt/wallets/'.$empty->id)->assertNotFound()->assertExactJson($missing);
})->with([false, true]);

it('enforces the limit including archived wallets but excluding deleted wallets', function () {
    config(['flowt.max_wallets' => 2]);
    $user = flowtUser();
    $wallet = flowtWallet($user);
    flowtWallet($user, ['is_active' => false]);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->postJson('/api/v1/flowt/wallets', ['name' => 'Tercera'])->assertUnprocessable();
    $this->deleteJson('/api/v1/flowt/wallets/'.$wallet->id)->assertNoContent();
    $this->postJson('/api/v1/flowt/wallets', ['name' => 'Nueva'])->assertCreated();
});

it('audits creation archive restoration and deletion exactly once without private metadata', function () {
    $user = flowtUser();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $id = $this->postJson('/api/v1/flowt/wallets', ['name' => 'Nombre privado', 'goal_amount_minor' => 1250])->assertCreated()->json('data.id');
    $url = '/api/v1/flowt/wallets/'.$id;
    $this->patchJson($url, ['name' => 'Otro nombre'])->assertOk();
    $this->patchJson($url, ['is_active' => false])->assertOk();
    $this->patchJson($url, ['is_active' => false])->assertOk();
    $this->patchJson($url, ['is_active' => true])->assertOk();
    $this->deleteJson($url)->assertNoContent();
    $entries = AuditEntry::query()->where('target_id', $id)->get();
    expect($entries->pluck('action')->all())->toBe(['flowt.wallet.created', 'flowt.wallet.archived', 'flowt.wallet.restored', 'flowt.wallet.deleted']);
    foreach ($entries as $entry) {
        expect($entry->actor_user_id)->toBe($user->id)->and($entry->target_type)->toBe((new Wallet)->getMorphClass())->and($entry->metadata)->toBe([]);
    }
});

it('isolates wallets for ordinary accounts and administrators with Flowt access', function (bool $admin) {
    $user = flowtUser($admin ? ['role' => UserRole::ADMIN] : []);
    $other = flowtUser();
    $own = flowtWallet($user);
    $foreign = flowtWallet($other, ['name' => 'Ajena', 'sort_order' => 7]);
    flowtPosted($other, 'income', 100, [$foreign->id => 100]);
    $before = $foreign->fresh()->getAttributes();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->getJson('/api/v1/flowt/wallets?include_inactive=true')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
    $missing = $this->getJson('/api/v1/flowt/wallets/'.Str::uuid7())->assertNotFound()->json();
    $this->getJson('/api/v1/flowt/wallets/'.$foreign->id)->assertNotFound()->assertExactJson($missing);
    $this->patchJson('/api/v1/flowt/wallets/'.$foreign->id, ['name' => 'Cambio'])->assertNotFound()->assertExactJson($missing);
    $this->deleteJson('/api/v1/flowt/wallets/'.$foreign->id)->assertNotFound()->assertExactJson($missing);
    $this->putJson('/api/v1/flowt/wallets/order', ['wallet_ids' => [$own->id, $foreign->id]])->assertUnprocessable()->assertJsonValidationErrors('wallet_ids');
    expect($foreign->fresh()->getAttributes())->toEqual($before);
})->with([false, true]);

it('requires a session for every wallet endpoint', function (string $method, string $path, array $body) {
    $this->json($method, '/api/v1/flowt/'.$path, $body)->assertUnauthorized();
})->with([
    ['GET', 'wallets', []], ['POST', 'wallets', ['name' => 'Nueva']],
    ['GET', 'wallets/00000000-0000-7000-8000-000000000001', []],
    ['PATCH', 'wallets/00000000-0000-7000-8000-000000000001', ['name' => 'Cambio']],
    ['DELETE', 'wallets/00000000-0000-7000-8000-000000000001', []], ['PUT', 'wallets/order', ['wallet_ids' => []]],
]);

it('denies all wallet endpoints without Flowt even to administrators', function (bool $admin) {
    $user = userWithoutFlowt($admin ? ['role' => UserRole::ADMIN] : []);
    $wallet = flowtWallet($user);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->getJson('/api/v1/flowt/wallets')->assertForbidden();
    $this->postJson('/api/v1/flowt/wallets', ['name' => 'Nueva'])->assertForbidden();
    $this->getJson('/api/v1/flowt/wallets/'.$wallet->id)->assertForbidden();
    $this->patchJson('/api/v1/flowt/wallets/'.$wallet->id, ['name' => 'Cambio'])->assertForbidden();
    $this->deleteJson('/api/v1/flowt/wallets/'.$wallet->id)->assertForbidden();
    $this->putJson('/api/v1/flowt/wallets/order', ['wallet_ids' => [$wallet->id]])->assertForbidden();
})->with([false, true]);

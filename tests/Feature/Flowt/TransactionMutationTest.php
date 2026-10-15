<?php

use Flowt\Categories\Models\Category;
use Flowt\Transactions\Models\TransactionEntry;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner);
    $this->movement = flowtPosted($this->owner, 'income', 1250, [$this->wallet->id => 1250]);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
});

it('edita todos los campos permitidos sin cambiar asientos, saldo ni auditoría', function () {
    $category = Category::query()->create(['user_id' => $this->owner->id, 'label' => 'Propia', 'kind' => 'both']);
    $entries = TransactionEntry::query()->get()->toArray();
    $auditCount = AuditEntry::query()->count();
    $this->patchJson('/api/v1/flowt/transactions/'.$this->movement->id, [
        'concept' => '  Concepto editado  ', 'category_id' => $category->id,
        'notes' => 'Notas editadas', 'occurred_at' => '2026-01-02T10:30:00-05:00',
    ])->assertOk()->assertJsonPath('data.concept', 'Concepto editado')
        ->assertJsonPath('data.category.id', $category->id)->assertJsonPath('data.notes', 'Notas editadas')
        ->assertJsonPath('data.occurred_at', '2026-01-02T15:30:00.000000Z');

    expect(TransactionEntry::query()->get()->toArray())->toEqual($entries)
        ->and(app(WalletBalances::class)->forWallet($this->owner->id, $this->wallet->id))->toBe(1250)
        ->and(AuditEntry::query()->count())->toBe($auditCount);
    $this->patchJson('/api/v1/flowt/transactions/'.$this->movement->id, ['category_id' => null, 'notes' => null])
        ->assertOk()->assertJsonPath('data.category', null)->assertJsonPath('data.notes', null);
});

it('rechaza cada campo financiero incluso cuando se manda null', function (string $field, bool $null) {
    $value = match ($field) {
        'amount_minor' => 1250, 'kind' => 'income', 'currency' => 'EUR', 'source' => 'manual',
        'status' => 'posted', 'entries' => [], default => $this->wallet->id,
    };
    $before = $this->movement->fresh()->getAttributes();
    $this->patchJson('/api/v1/flowt/transactions/'.$this->movement->id, [$field => $null ? null : $value])
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    expect($this->movement->fresh()->getAttributes())->toEqual($before)
        ->and(TransactionEntry::query()->count())->toBe(1)
        ->and(app(WalletBalances::class)->forWallet($this->owner->id, $this->wallet->id))->toBe(1250);
})->with(['amount_minor', 'kind', 'entries', 'wallet_id', 'from_wallet_id', 'to_wallet_id', 'currency', 'source', 'status', 'user_id', 'voided_at', 'posted_at'])
    ->with([false, true]);

it('valida la categoría y fecha al editar sin cambios parciales', function (string $case) {
    $body = ['concept' => 'No debe cambiar'];
    $field = 'category_id';
    if ($case === 'future') {
        $field = 'occurred_at';
        $body[$field] = now()->addDays(2)->toISOString();
    } else {
        $other = flowtUser();
        $category = Category::query()->create([
            'user_id' => $case === 'foreign' ? $other->id : $this->owner->id,
            'label' => 'No aplicable', 'kind' => $case === 'incompatible' ? 'expense' : 'income',
        ]);
        if ($case === 'deleted') {
            $category->delete();
        }
        $body[$field] = $case === 'missing' ? (string) Str::uuid7() : $category->id;
    }
    $this->patchJson('/api/v1/flowt/transactions/'.$this->movement->id, $body)
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect($this->movement->fresh()->concept)->toBe('Movimiento de prueba')
        ->and($this->movement->fresh()->category_id)->toBeNull();
})->with(['foreign', 'missing', 'deleted', 'incompatible', 'future']);

it('anula una sola vez, restaura el saldo y conserva sus asientos', function () {
    flowtPosted($this->owner, 'income', 300, [$this->wallet->id => 300]);
    $before = TransactionEntry::query()->get()->toArray();
    $path = '/api/v1/flowt/transactions/'.$this->movement->id;
    $first = $this->postJson($path.'/void')->assertOk()->assertJsonPath('data.status', 'voided');
    expect($first->json('data.voided_at'))->not->toBeNull();
    $this->travel(2)->minutes();
    try {
        $this->postJson($path.'/void')->assertOk()->assertJsonPath('data.voided_at', $first->json('data.voided_at'));
    } finally {
        $this->travelBack();
    }

    expect(app(WalletBalances::class)->forWallet($this->owner->id, $this->wallet->id))->toBe(300)
        ->and(TransactionEntry::query()->get()->toArray())->toEqual($before);
    $audits = AuditEntry::query()->where('action', 'flowt.transaction.voided')->get();
    expect($audits)->toHaveCount(1);
    $audit = $audits->first();
    expect($audit->target_id)->toBe($this->movement->id)->and($audit->target_type)->toBe($this->movement->getMorphClass())
        ->and($audit->actor_user_id)->toBe($this->owner->id)->and($audit->metadata)->toBe([]);
    $this->patchJson($path, ['concept' => 'Prohibido'])->assertConflict();
    expect($this->movement->fresh()->concept)->toBe('Movimiento de prueba');
    $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'voided');
    $this->getJson('/api/v1/flowt/transactions')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/flowt/transactions?status=voided')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->movement->id);
    $this->getJson('/api/v1/flowt/transactions?status=all')->assertOk()->assertJsonCount(2, 'data');
});

it('anular un gasto o transferencia recupera todos los saldos anteriores', function (string $kind) {
    $otherWallet = flowtWallet($this->owner);
    $before = app(WalletBalances::class)->forWallet($this->owner->id, $this->wallet->id);
    $entries = $kind === 'expense' ? [$this->wallet->id => -100] : [$this->wallet->id => -100, $otherWallet->id => 100];
    $movement = flowtPosted($this->owner, $kind, 100, $entries);
    $this->postJson('/api/v1/flowt/transactions/'.$movement->id.'/void')->assertOk();
    expect(app(WalletBalances::class)->forWallet($this->owner->id, $this->wallet->id))->toBe($before)
        ->and(app(WalletBalances::class)->forWallet($this->owner->id, $otherWallet->id))->toBe(0);
})->with(['expense', 'transfer']);

it('no añade una categoría a una transferencia al editar', function () {
    $otherWallet = flowtWallet($this->owner);
    $transfer = flowtPosted($this->owner, 'transfer', 100, [$this->wallet->id => -100, $otherWallet->id => 100]);
    $category = Category::query()->create(['user_id' => $this->owner->id, 'label' => 'Ambos', 'kind' => 'both']);
    $this->patchJson('/api/v1/flowt/transactions/'.$transfer->id, ['category_id' => $category->id])
        ->assertUnprocessable()->assertJsonValidationErrors('category_id');
    $this->patchJson('/api/v1/flowt/transactions/'.$transfer->id, ['category_id' => null, 'concept' => 'Transferencia editada'])
        ->assertOk()->assertJsonPath('data.category', null);
});

it('conserva la categoría eliminada en el recurso histórico', function () {
    $category = Category::query()->create(['user_id' => $this->owner->id, 'label' => 'Histórica', 'kind' => 'income']);
    $this->movement->update(['category_id' => $category->id]);
    $category->delete();
    $this->getJson('/api/v1/flowt/transactions/'.$this->movement->id)->assertOk()->assertJsonPath('data.category.label', 'Histórica');
    $this->getJson('/api/v1/flowt/transactions')->assertOk()->assertJsonPath('data.0.category.id', $category->id);
});

it('devuelve el mismo 404 en recursos ajenos e inexistentes sin alterar los ajenos', function (string $operation) {
    $other = flowtUser();
    $wallet = flowtWallet($other);
    $foreign = flowtPosted($other, 'income', 200, [$wallet->id => 200]);
    $before = $foreign->fresh()->getAttributes();
    $entries = $foreign->entries->toArray();
    $missingId = (string) Str::uuid7();
    $responses = [];
    foreach ([$foreign->id, $missingId] as $id) {
        $path = '/api/v1/flowt/transactions/'.$id;
        $responses[] = match ($operation) {
            'show' => $this->getJson($path)->assertNotFound(),
            'update' => $this->patchJson($path, ['concept' => 'Intrusión', 'amount_minor' => null])->assertNotFound(),
            'void' => $this->postJson($path.'/void')->assertNotFound(),
        };
    }
    expect($responses[0]->json())->toEqual($responses[1]->json())
        ->and($foreign->fresh()->getAttributes())->toEqual($before)
        ->and($foreign->fresh()->entries->toArray())->toEqual($entries)
        ->and(AuditEntry::query()->where('action', 'flowt.transaction.voided')->count())->toBe(0);
})->with(['show', 'update', 'void']);

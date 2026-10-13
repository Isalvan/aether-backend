<?php

use Flowt\Categories\Models\Category;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionEntry;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner, ['name' => 'Origen']);
    $this->otherWallet = flowtWallet($this->owner, ['name' => 'Destino']);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
});

it('contabiliza un ingreso, devuelve el recurso y deriva el saldo exacto', function () {
    $category = Category::query()->create(['user_id' => $this->owner->id, 'label' => 'Ingreso propio', 'kind' => 'income']);
    $response = $this->postJson('/api/v1/flowt/transactions', [
        'kind' => 'income', 'concept' => '  Nómina  ', 'amount_minor' => 1250,
        'wallet_id' => $this->wallet->id, 'category_id' => $category->id, 'notes' => 'Nota',
        'occurred_at' => '2026-01-10T12:00:00+01:00',
    ])->assertCreated()->assertJsonPath('data.concept', 'Nómina')->assertJsonPath('data.source', 'manual')
        ->assertJsonPath('data.currency', 'EUR')->assertJsonPath('data.amount_minor', 1250)
        ->assertJsonPath('data.occurred_at', '2026-01-10T11:00:00.000000Z')
        ->assertJsonPath('data.category.id', $category->id)->assertJsonPath('data.entries.0.amount_minor', 1250)
        ->assertJsonPath('data.entries.0.wallet_name', 'Origen')->assertJsonPath('data.voided_at', null);

    expect(app(WalletBalances::class)->forWallet($this->owner->id, $this->wallet->id))->toBe(1250);
    $this->getJson('/api/v1/flowt/transactions/'.$response->json('data.id'))->assertOk()
        ->assertJsonPath('data.entries.0.wallet_id', $this->wallet->id);
    expect(Transaction::query()->count())->toBe(1)->and(TransactionEntry::query()->count())->toBe(1);
});

it('reparte un ingreso o gasto sin perder unidades mínimas', function (string $kind, int $sign) {
    $this->postJson('/api/v1/flowt/transactions', [
        'kind' => $kind, 'concept' => 'Reparto', 'amount_minor' => 1251,
        'entries' => [
            ['wallet_id' => $this->wallet->id, 'amount_minor' => 750],
            ['wallet_id' => $this->otherWallet->id, 'amount_minor' => 501],
        ],
    ])->assertCreated()->assertJsonCount(2, 'data.entries');

    $balances = app(WalletBalances::class);
    expect($balances->forWallet($this->owner->id, $this->wallet->id))->toBe($sign * 750)
        ->and($balances->forWallet($this->owner->id, $this->otherWallet->id))->toBe($sign * 501)
        ->and((int) TransactionEntry::query()->sum('amount_minor'))->toBe($sign * 1251);
})->with(['income' => ['income', 1], 'expense' => ['expense', -1]]);

it('contabiliza un gasto en negativo incluso sin saldo previo', function () {
    $this->postJson('/api/v1/flowt/transactions', [
        'kind' => 'expense', 'concept' => 'Compra', 'amount_minor' => 1250, 'wallet_id' => $this->wallet->id,
    ])->assertCreated()->assertJsonPath('data.entries.0.amount_minor', -1250);

    expect(app(WalletBalances::class)->forWallet($this->owner->id, $this->wallet->id))->toBe(-1250);
});

it('transfiere con dos asientos opuestos y saldo agregado constante', function () {
    flowtPosted($this->owner, 'income', 2000, [$this->wallet->id => 2000]);
    $response = $this->postJson('/api/v1/flowt/transactions', [
        'kind' => 'transfer', 'concept' => 'Ahorro', 'amount_minor' => 1250,
        'from_wallet_id' => $this->wallet->id, 'to_wallet_id' => $this->otherWallet->id,
    ])->assertCreated()->assertJsonPath('data.category', null)->assertJsonCount(2, 'data.entries');

    $amounts = collect($response->json('data.entries'))->pluck('amount_minor', 'wallet_id');
    expect($amounts[$this->wallet->id])->toBe(-1250)->and($amounts[$this->otherWallet->id])->toBe(1250);
    $balances = app(WalletBalances::class)->forUser($this->owner->id);
    expect($balances[$this->wallet->id])->toBe(750)->and($balances[$this->otherWallet->id])->toBe(1250)
        ->and(array_sum($balances))->toBe(2000);
});

it('rechaza cada forma de contabilización inválida sin dejar filas', function (string $case, string $field) {
    $body = ['kind' => 'income', 'concept' => 'Prueba', 'amount_minor' => 100, 'wallet_id' => $this->wallet->id];
    switch ($case) {
        case 'sum':
            unset($body['wallet_id']);
            $body['entries'] = [['wallet_id' => $this->wallet->id, 'amount_minor' => 99]];
            break;
        case 'duplicate':
            unset($body['wallet_id']);
            $body['entries'] = [
                ['wallet_id' => $this->wallet->id, 'amount_minor' => 50],
                ['wallet_id' => strtoupper($this->wallet->id), 'amount_minor' => 50],
            ];
            break;
        case 'both':
            $body['entries'] = [['wallet_id' => $this->otherWallet->id, 'amount_minor' => 100]];
            break;
        case 'neither':
            unset($body['wallet_id']);
            break;
        case 'too-many':
            unset($body['wallet_id']);
            $body['amount_minor'] = 21;
            $body['entries'] = array_map(fn () => ['wallet_id' => flowtWallet($this->owner)->id, 'amount_minor' => 1], range(1, 21));
            break;
        case 'transfer-same':
        case 'transfer-category':
        case 'transfer-wallet':
        case 'transfer-entries':
        case 'currencies':
            $body = ['kind' => 'transfer', 'concept' => 'Prueba', 'amount_minor' => 100,
                'from_wallet_id' => $this->wallet->id, 'to_wallet_id' => $this->otherWallet->id];
            if ($case === 'transfer-same') {
                $body['to_wallet_id'] = strtoupper($this->wallet->id);
            } elseif ($case === 'transfer-category') {
                $body['category_id'] = null;
            } elseif ($case === 'transfer-wallet') {
                $body['wallet_id'] = $this->wallet->id;
            } elseif ($case === 'transfer-entries') {
                $body['entries'] = [];
            } else {
                $this->otherWallet->update(['currency' => 'USD']);
            }
            break;
        case 'archived':
            $this->wallet->update(['is_active' => false]);
            break;
        case 'deleted-wallet':
            $this->wallet->delete();
            break;
        case 'wrong-category':
        case 'deleted-category':
            $category = Category::query()->create(['user_id' => $this->owner->id, 'label' => 'Prueba', 'kind' => $case === 'wrong-category' ? 'expense' : 'income']);
            $body['category_id'] = $category->id;
            if ($case === 'deleted-category') {
                $category->delete();
            }
            break;
        case 'adjustment':
            $body['kind'] = 'adjustment';
            break;
        case 'future':
            $body['occurred_at'] = now()->addDays(2)->toISOString();
            break;
        case 'without-zone':
            $body['occurred_at'] = '2026-01-10T12:00:00';
            break;
        case 'invalid-date':
            $body['occurred_at'] = '2026-02-30T12:00:00Z';
            break;
        case 'zero':
            $body['amount_minor'] = 0;
            break;
        case 'over-maximum':
            $body['amount_minor'] = (int) config('flowt.max_amount_minor') + 1;
            break;
        case 'entry-zero':
        case 'entry-negative':
        case 'entry-over-maximum':
            unset($body['wallet_id']);
            $body['entries'] = [['wallet_id' => $this->wallet->id, 'amount_minor' => match ($case) {
                'entry-zero' => 0, 'entry-negative' => -100, default => (int) config('flowt.max_amount_minor') + 1,
            }]];
            break;
        case 'control':
            $body['concept'] = "\nPrueba";
            break;
        case 'empty-concept':
            $body['concept'] = '   ';
            break;
        case 'client-currency':
            $body['currency'] = 'USD';
            break;
    }

    $this->postJson('/api/v1/flowt/transactions', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Transaction::query()->count())->toBe(0)->and(TransactionEntry::query()->count())->toBe(0);
})->with([
    'suma inexacta' => ['sum', 'entries'], 'cartera repetida' => ['duplicate', 'entries.0.wallet_id'],
    'ambas formas' => ['both', 'wallet_id'], 'ninguna forma' => ['neither', 'wallet_id'],
    '21 asientos' => ['too-many', 'entries'], 'misma cartera' => ['transfer-same', 'to_wallet_id'],
    'categoría en transferencia' => ['transfer-category', 'category_id'],
    'wallet_id en transferencia' => ['transfer-wallet', 'wallet_id'], 'entries en transferencia' => ['transfer-entries', 'entries'],
    'divisas distintas' => ['currencies', 'to_wallet_id'], 'cartera archivada' => ['archived', 'wallet_id'],
    'cartera eliminada' => ['deleted-wallet', 'wallet_id'], 'categoría incompatible' => ['wrong-category', 'category_id'],
    'categoría eliminada' => ['deleted-category', 'category_id'], 'ajuste' => ['adjustment', 'kind'],
    'fecha futura' => ['future', 'occurred_at'], 'fecha sin zona' => ['without-zone', 'occurred_at'],
    'fecha inexistente' => ['invalid-date', 'occurred_at'], 'importe cero' => ['zero', 'amount_minor'],
    'importe excesivo' => ['over-maximum', 'amount_minor'], 'asiento cero' => ['entry-zero', 'entries.0.amount_minor'],
    'asiento negativo' => ['entry-negative', 'entries.0.amount_minor'], 'asiento excesivo' => ['entry-over-maximum', 'entries.0.amount_minor'],
    'control periférico' => ['control', 'concept'], 'concepto vacío' => ['empty-concept', 'concept'], 'divisa enviada' => ['client-currency', 'currency'],
]);

it('solo acepta números JSON enteros en cabecera y asientos', function (string $literal, bool $entry) {
    $walletId = $this->wallet->id;
    $body = $entry
        ? '{"kind":"income","concept":"Prueba","amount_minor":100,"entries":[{"wallet_id":"'.$walletId.'","amount_minor":'.$literal.'}]}'
        : '{"kind":"income","concept":"Prueba","wallet_id":"'.$walletId.'","amount_minor":'.$literal.'}';

    $this->call('POST', '/api/v1/flowt/transactions', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], $body)->assertUnprocessable()->assertJsonValidationErrors($entry ? 'entries.0.amount_minor' : 'amount_minor');
    expect(Transaction::query()->count())->toBe(0)->and(TransactionEntry::query()->count())->toBe(0);
})->with([
    'fracción' => '12.5', 'decimal en texto' => '"12.50"', 'coma en texto' => '"12,50"',
    'exponente' => '1e3', 'texto vacío' => '""', 'true' => 'true', 'false' => 'false',
    'entero en texto' => '"1250"', 'fuera de int64' => '9223372036854775808',
    'float integral' => '100.0', 'null' => 'null', 'negativo' => '-100',
])->with([false, true]);

it('oculta por igual identificadores ajenos e inexistentes enviados en el cuerpo', function (string $field) {
    $other = flowtUser();
    $foreign = $field === 'category_id'
        ? Category::query()->create(['user_id' => $other->id, 'label' => 'Privada', 'kind' => 'income'])->id
        : flowtWallet($other)->id;
    $body = ['kind' => 'income', 'concept' => 'Prueba', 'amount_minor' => 100, 'wallet_id' => $this->wallet->id];
    $body[$field] = $foreign;
    $foreignResponse = $this->postJson('/api/v1/flowt/transactions', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
    $body[$field] = (string) Str::uuid7();
    $missingResponse = $this->postJson('/api/v1/flowt/transactions', $body)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect($foreignResponse->json())->toEqual($missingResponse->json())
        ->and(Transaction::query()->count())->toBe(0)->and(TransactionEntry::query()->count())->toBe(0);
})->with(['wallet_id', 'category_id']);

it('acepta el máximo configurado y veinte asientos exactos', function () {
    $maximum = (int) config('flowt.max_amount_minor');
    $entries = [];
    for ($index = 0; $index < 20; $index++) {
        $entries[] = ['wallet_id' => flowtWallet($this->owner)->id, 'amount_minor' => intdiv($maximum, 20)];
    }
    $entries[0]['amount_minor'] += $maximum % 20;
    $this->postJson('/api/v1/flowt/transactions', [
        'kind' => 'income', 'concept' => 'Máximo', 'amount_minor' => $maximum, 'entries' => $entries,
    ])->assertCreated()->assertJsonCount(20, 'data.entries')->assertJsonPath('data.amount_minor', $maximum);

    expect(array_sum(app(WalletBalances::class)->forUser($this->owner->id)))->toBe($maximum);
});

it('permite una categoría del sistema compatible sin modificarla', function () {
    $category = Category::query()->whereNull('user_id')->where('kind', 'income')->firstOrFail();
    $before = $category->fresh()->getAttributes();
    $this->postJson('/api/v1/flowt/transactions', [
        'kind' => 'income', 'concept' => 'Ingreso', 'amount_minor' => 100, 'wallet_id' => $this->wallet->id,
        'category_id' => $category->id, 'occurred_at' => '2026-01-01T12:00Z',
    ])->assertCreated()->assertJsonPath('data.category.id', $category->id)
        ->assertJsonPath('data.occurred_at', '2026-01-01T12:00:00.000000Z');
    expect($category->fresh()->getAttributes())->toEqual($before);
});

it('oculta carteras ajenas también en repartos y ambos extremos de una transferencia', function (string $form, string $field) {
    $foreignWallet = flowtWallet(flowtUser());
    $responses = [];
    foreach ([$foreignWallet->id, (string) Str::uuid7()] as $walletId) {
        $body = ['kind' => $form === 'entries' ? 'income' : 'transfer', 'concept' => 'Prueba', 'amount_minor' => 100];
        if ($form === 'entries') {
            $body['entries'] = [['wallet_id' => $walletId, 'amount_minor' => 100]];
        } else {
            $body['from_wallet_id'] = $form === 'from' ? $walletId : $this->wallet->id;
            $body['to_wallet_id'] = $form === 'to' ? $walletId : $this->wallet->id;
        }
        $responses[] = $this->postJson('/api/v1/flowt/transactions', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    expect($responses[0]->json())->toEqual($responses[1]->json())
        ->and(Transaction::query()->count())->toBe(0)->and(TransactionEntry::query()->count())->toBe(0);
})->with([['entries', 'entries.0.wallet_id'], ['from', 'from_wallet_id'], ['to', 'to_wallet_id']]);

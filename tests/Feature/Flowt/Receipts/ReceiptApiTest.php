<?php

use Flowt\Receipts\Models\Receipt;
use Flowt\Transactions\Models\TransactionEntry;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner);
    $this->expense = flowtPosted($this->owner, 'expense', 2345, [$this->wallet->id => -2345], ['concept' => 'Mercadona']);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
    $this->body = [
        'merchant' => '  Mercadona  ', 'scanned' => true,
        'lines' => [
            ['description' => 'Leche entera 6x1L', 'quantity' => 1, 'amount_minor' => 594, 'people' => [0]],
            ['description' => 'Pizza', 'amount_minor' => 1200, 'people' => [1, 2]],
            ['description' => 'Pan', 'quantity' => 0.5, 'amount_minor' => 600],
        ],
        'people' => [['name' => 'Yo', 'is_me' => true], ['name' => 'Ana'], ['name' => 'Luis']],
    ];
});

function receiptUrl(string $id): string
{
    return '/api/v1/flowt/transactions/'.$id.'/receipt';
}

it('guarda el ticket con el reparto exacto sobre el importe del gasto sin tocar saldos', function () {
    $entries = TransactionEntry::query()->get()->toArray();
    $response = $this->putJson(receiptUrl($this->expense->id), $this->body)->assertOk()
        ->assertJsonPath('data.merchant', 'Mercadona')->assertJsonPath('data.total_minor', 2345)
        ->assertJsonPath('data.lines_total_minor', 2394)->assertJsonPath('data.difference_minor', -49)
        ->assertJsonPath('data.lines.2.quantity', 0.5)->assertJsonPath('data.lines.2.people', [])
        ->assertJsonPath('data.people.0.is_me', true)->assertJsonPath('data.people.1.is_me', false);

    $people = $response->json('data.people');
    expect(array_sum(array_column($people, 'amount_minor')))->toBe(2345)
        ->and(array_column($people, 'amount_minor'))->toBe([778, 784, 783])
        ->and($response->json('data.scanned_at'))->not->toBeNull()
        ->and(TransactionEntry::query()->get()->toArray())->toEqual($entries)
        ->and(app(WalletBalances::class)->forWallet($this->owner->id, $this->wallet->id))->toBe(-2345)
        ->and($this->expense->fresh()->amount_minor)->toBe(2345);

    $this->getJson(receiptUrl($this->expense->id))->assertOk()->assertJsonPath('data.people', $people);
});

it('sustituye el ticket, conserva la fecha de escaneo y permite quitar el reparto', function () {
    $this->putJson(receiptUrl($this->expense->id), $this->body)->assertOk();
    $scannedAt = Receipt::query()->sole()->scanned_at;
    $this->travel(5)->minutes();
    $this->putJson(receiptUrl($this->expense->id), ['merchant' => 'Lidl', 'lines' => [['description' => 'Todo', 'amount_minor' => 2345]]])
        ->assertOk()->assertJsonPath('data.merchant', 'Lidl')->assertJsonPath('data.people', null)
        ->assertJsonPath('data.difference_minor', 0)->assertJsonPath('data.scanned_at', $scannedAt->utc()->toISOString());
    expect(Receipt::query()->count())->toBe(1);
});

it('borra el ticket de forma idempotente', function () {
    $this->putJson(receiptUrl($this->expense->id), $this->body)->assertOk();
    $this->deleteJson(receiptUrl($this->expense->id))->assertNoContent();
    $this->deleteJson(receiptUrl($this->expense->id))->assertNoContent();
    $this->getJson(receiptUrl($this->expense->id))->assertNotFound();
    expect(Receipt::query()->count())->toBe(0);
});

it('solo admite gastos contabilizados', function () {
    $income = flowtPosted($this->owner, 'income', 2345, [$this->wallet->id => 2345]);
    $this->putJson(receiptUrl($income->id), $this->body)->assertUnprocessable()->assertJsonValidationErrors('transaction');
    $voided = flowtPosted($this->owner, 'expense', 100, [$this->wallet->id => -100]);
    DB::table('flowt_transactions')->where('id', $voided->id)->update(['status' => 'voided', 'voided_at' => now()]);
    $this->putJson(receiptUrl($voided->id), $this->body)->assertConflict();
    expect(Receipt::query()->count())->toBe(0);
});

it('valida el ticket sin guardar nada', function (Closure $change, string $field) {
    $body = $this->body;
    $change($body);
    $this->putJson(receiptUrl($this->expense->id), $body)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Receipt::query()->count())->toBe(0);
})->with([
    'sin comercio' => [fn (array &$b) => $b['merchant'] = ' ', 'merchant'],
    'comercio largo' => [fn (array &$b) => $b['merchant'] = str_repeat('a', 121), 'merchant'],
    'sin líneas' => [fn (array &$b) => $b['lines'] = [], 'lines'],
    '151 líneas' => [fn (array &$b) => $b['lines'] = array_fill(0, 151, ['description' => 'x', 'amount_minor' => 1]), 'lines'],
    'importe como texto' => [fn (array &$b) => $b['lines'][0]['amount_minor'] = '594', 'lines.0.amount_minor'],
    'importe enorme' => [fn (array &$b) => $b['lines'][0]['amount_minor'] = 1_000_001, 'lines.0.amount_minor'],
    'clave desconocida' => [fn (array &$b) => $b['lines'][0]['price'] = 1, 'lines.0'],
    'persona inexistente' => [fn (array &$b) => $b['lines'][0]['people'] = [3], 'lines.0.people'],
    'persona nula' => [fn (array &$b) => $b['lines'][0]['people'] = [null], 'lines.0.people.0'],
    'personas sin people' => [function (array &$b) {
        unset($b['people']);
    }, 'lines.0.people'],
    '13 personas' => [fn (array &$b) => $b['people'] = array_map(fn (int $i): array => ['name' => "P{$i}"], range(1, 13)), 'people'],
    'nombres repetidos' => [fn (array &$b) => $b['people'][2]['name'] = 'ana', 'people.2.name'],
    'dos yo' => [fn (array &$b) => $b['people'][1]['is_me'] = true, 'people'],
]);

it('calcula un reparto de prueba sin guardar nada', function () {
    $this->postJson('/api/v1/flowt/receipts/split', [
        'total_minor' => 900, 'lines' => [['amount_minor' => 800, 'people' => [0]], ['amount_minor' => 200, 'people' => [1]]],
        'people' => [['name' => 'Yo', 'is_me' => true], ['name' => 'Ana']],
    ])->assertOk()->assertJsonPath('data.difference_minor', -100)
        ->assertJsonPath('data.people', [['name' => 'Yo', 'is_me' => true, 'amount_minor' => 720], ['name' => 'Ana', 'is_me' => false, 'amount_minor' => 180]]);
    $this->postJson('/api/v1/flowt/receipts/split', ['total_minor' => 0, 'lines' => [['amount_minor' => 1]], 'people' => [['name' => 'Yo']]])
        ->assertUnprocessable()->assertJsonValidationErrors('total_minor');
    $this->postJson('/api/v1/flowt/receipts/split', [
        'total_minor' => 900, 'lines' => [['amount_minor' => 900, 'people' => [null]]],
        'people' => [['name' => 'Yo']],
    ])->assertUnprocessable()->assertJsonValidationErrors('lines.0.people.0');
    expect(Receipt::query()->count())->toBe(0);
});

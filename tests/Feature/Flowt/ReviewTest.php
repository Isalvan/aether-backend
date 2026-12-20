<?php

use Flowt\Categories\Models\Category;
use Flowt\Reviews\Models\ReviewHistory;
use Flowt\Reviews\Models\ReviewJob;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\WalletBalances;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    $this->main = flowtWallet($this->owner, ['name' => 'Principal', 'wallet_type' => 'primary']);
    $this->food = flowtWallet($this->owner, ['name' => 'Comida']);
    $this->category = Category::query()->whereNull('user_id')->where('code', 'alimentacion')->sole();
    flowtPosted($this->owner, 'income', 100000, [$this->main->id => 50000, $this->food->id => 50000]);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
});

function reviewExpense($test, int $amount = 2000, array $attributes = []): Transaction
{
    $expense = flowtPosted($test->owner, 'expense', $amount, [$test->main->id => -$amount], ['concept' => 'MERCADONA 123', 'source' => 'email', ...$attributes]);
    ReviewJob::query()->create(['user_id' => $test->owner->id, 'transaction_id' => $expense->id]);

    return $expense;
}

function reviewProposal($test, Transaction $expense, array $changes = []): array
{
    $version = $test->getJson('/api/v1/flowt/transactions/'.$expense->id.'/review')->assertOk()->json('data.version');
    $revision = $test->getJson('/api/v1/flowt/reviews/configuration')->assertOk()->json('data.configuration.revision');

    return ['expected_version' => $version, 'configuration_revision' => $revision, 'operation_id' => 'op-'.$expense->id,
        'reason' => 'El correo es de un supermercado.', 'evidence' => [['source' => 'gmail', 'reference' => 'correo', 'summary' => 'Compra en Mercadona']], ...$changes];
}

it('aplica una revisión con categoría y cartera de la categoría, la registra y la deshace', function () {
    $this->putJson('/api/v1/flowt/reviews/category-wallets/'.$this->category->id, ['wallet_id' => $this->food->id])->assertOk()
        ->assertJsonPath('data.category_wallets.'.$this->category->id, $this->food->id)->assertJsonPath('data.revision', 1);
    $expense = reviewExpense($this);
    $this->getJson('/api/v1/flowt/reviews/pending')->assertOk()->assertJsonPath('data.items.0.transaction.id', $expense->id);

    $proposal = reviewProposal($this, $expense, ['name' => 'Mercadona', 'category_id' => $this->category->id]);
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review/preview', ['proposal' => $proposal])->assertOk()
        ->assertJsonPath('data.changes.wallet_id', $this->food->id)->assertJsonPath('data.changes.concept', 'Mercadona');
    $applied = $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review', ['proposal' => $proposal])->assertOk()->json('data');
    // Reintento idéntico: mismo resultado; con otros datos y el mismo operation_id, conflicto.
    expect($this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review', ['proposal' => $proposal])->assertOk()->json('data.review_id'))->toBe($applied['review_id']);
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review', ['proposal' => [...$proposal, 'name' => 'Otro']])->assertStatus(409)
        ->assertJsonPath('reason', 'operation_conflict');

    $this->getJson('/api/v1/flowt/transactions/'.$expense->id)->assertOk()
        ->assertJsonPath('data.concept', 'Mercadona')->assertJsonPath('data.category.code', 'alimentacion')
        ->assertJsonPath('data.entries', [['wallet_id' => $this->food->id, 'wallet_name' => 'Comida', 'amount_minor' => -2000]])
        ->assertJsonPath('data.review.provenance.category_id.source', 'automatic');
    $balances = app(WalletBalances::class)->forUser($this->owner->id);
    expect($balances[$this->main->id])->toBe(50000)->and($balances[$this->food->id])->toBe(48000);
    $this->getJson('/api/v1/flowt/reviews/pending')->assertOk()->assertJsonPath('data.items', []);
    $this->getJson('/api/v1/flowt/reviews/history')->assertOk()->assertJsonPath('data.items.0.id', $applied['review_id'])
        ->assertJsonPath('data.items.0.wallet_move.to', $this->food->id);

    $this->postJson('/api/v1/flowt/reviews/'.$applied['review_id'].'/revert')->assertOk()->assertJsonPath('data.reverted', true);
    $this->getJson('/api/v1/flowt/transactions/'.$expense->id)->assertOk()
        ->assertJsonPath('data.concept', 'MERCADONA 123')->assertJsonPath('data.category', null)
        ->assertJsonPath('data.entries.0.wallet_id', $this->main->id)
        ->assertJsonPath('data.review.protected_fields', ['category_id', 'concept', 'wallet_id']);
    expect(app(WalletBalances::class)->forUser($this->owner->id)[$this->main->id])->toBe(48000);
});

it('rechaza deshacer si el movimiento raíz se editó o anuló tras la revisión', function (string $mutation) {
    $this->putJson('/api/v1/flowt/reviews/category-wallets/'.$this->category->id, ['wallet_id' => $this->food->id])->assertOk();
    $expense = reviewExpense($this);
    $proposal = reviewProposal($this, $expense, ['name' => 'Mercadona', 'category_id' => $this->category->id]);
    $applied = $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review', ['proposal' => $proposal])->assertOk()->json('data');

    if ($mutation === 'edited') {
        DB::table('flowt_transactions')->where('id', $expense->id)->update(['concept' => 'Mercadona editado']);
    } else {
        DB::table('flowt_transactions')->where('id', $expense->id)->update(['status' => Transaction::STATUS_VOIDED, 'voided_at' => now()->utc()]);
    }
    $balancesBefore = app(WalletBalances::class)->forUser($this->owner->id);

    $this->postJson('/api/v1/flowt/reviews/'.$applied['review_id'].'/revert')
        ->assertStatus(409)
        ->assertJsonPath('reason', 'revert_conflict');

    expect(ReviewHistory::query()->findOrFail($applied['review_id'])->reverted)->toBeFalse()
        ->and(app(WalletBalances::class)->forUser($this->owner->id))->toBe($balancesBefore);
})->with(['edited', 'voided']);

it('rechaza la reasignación cuando el excedente volvería a la cartera destino', function (string $allocationType, int $goal) {
    $this->main->update(['allocation_type' => $allocationType]);
    $this->food->update(['cap_at_goal' => true, 'goal_amount_minor' => $goal]);
    $expense = flowtPosted($this->owner, 'expense', 2000, [$this->food->id => -2000], ['source' => 'email']);
    ReviewJob::query()->create(['user_id' => $this->owner->id, 'transaction_id' => $expense->id]);
    $this->putJson('/api/v1/flowt/reviews/category-wallets/'.$this->category->id, ['wallet_id' => $this->main->id])->assertOk();
    $proposal = reviewProposal($this, $expense, ['category_id' => $this->category->id]);
    $url = '/api/v1/flowt/transactions/'.$expense->id;

    $this->postJson($url.'/review/preview', ['proposal' => $proposal])->assertUnprocessable()
        ->assertJsonPath('reason', 'unallocated_overflow')->assertJsonValidationErrors('wallet_id');
    $this->postJson($url.'/review', ['proposal' => $proposal])->assertUnprocessable()
        ->assertJsonPath('reason', 'unallocated_overflow');
    $this->postJson($url.'/edit', ['wallet_id' => $this->main->id])->assertUnprocessable()
        ->assertJsonPath('reason', 'unallocated_overflow');

    $this->assertDatabaseCount('flowt_review_history', 0);
    expect($expense->entries()->count())->toBe(1)
        ->and($expense->fresh()->category_id)->toBeNull();
})->with([
    'excedente total a la principal' => ['none', 48000],
    'excedente parcial a la cartera de resto' => ['remainder', 49000],
]);

it('rechaza un destino en otra divisa antes de insertar asientos', function () {
    $dollars = flowtWallet($this->owner, ['currency' => 'USD']);
    $expense = reviewExpense($this);
    $this->putJson('/api/v1/flowt/reviews/category-wallets/'.$this->category->id, ['wallet_id' => $dollars->id])->assertOk();
    $proposal = reviewProposal($this, $expense, ['category_id' => $this->category->id]);
    $url = '/api/v1/flowt/transactions/'.$expense->id;

    $this->postJson($url.'/review/preview', ['proposal' => $proposal])->assertUnprocessable()->assertJsonPath('reason', 'currency_conflict');
    $this->postJson($url.'/review', ['proposal' => $proposal])->assertUnprocessable()->assertJsonValidationErrors('wallet_id');
    $this->postJson($url.'/edit', ['wallet_id' => $dollars->id])->assertUnprocessable()->assertJsonValidationErrors('wallet_id');
    expect($expense->entries()->count())->toBe(1);
});

it('envía el excedente solo a una cartera de la divisa del movimiento y permite revertir', function () {
    $this->main->update(['cap_at_goal' => true, 'goal_amount_minor' => 49000]);
    flowtWallet($this->owner, ['allocation_type' => 'remainder', 'currency' => 'USD']);
    $rest = flowtWallet($this->owner, ['allocation_type' => 'remainder', 'sort_order' => 1]);
    $expense = reviewExpense($this);
    $this->putJson('/api/v1/flowt/reviews/category-wallets/'.$this->category->id, ['wallet_id' => $this->food->id])->assertOk();
    $proposal = reviewProposal($this, $expense, ['category_id' => $this->category->id]);
    $url = '/api/v1/flowt/transactions/'.$expense->id;

    $this->postJson($url.'/review/preview', ['proposal' => $proposal])->assertOk()
        ->assertJsonPath('data.wallet_deltas.'.$rest->id, 1000);
    $reviewId = $this->postJson($url.'/review', ['proposal' => $proposal])->assertOk()
        ->assertJsonPath('data.changes.wallet_id', $this->food->id)->json('data.review_id');
    expect(app(WalletBalances::class)->forWallet($this->owner->id, $rest->id))->toBe(1000);

    $this->postJson('/api/v1/flowt/reviews/'.$reviewId.'/revert')->assertOk()->assertJsonPath('data.reverted', true);
    expect(app(WalletBalances::class)->forWallet($this->owner->id, $rest->id))->toBe(0);
});

it('resta del gasto agrupado por cartera el abono de una reasignación', function () {
    $this->main->update(['cap_at_goal' => true, 'goal_amount_minor' => 49000]);
    $rest = flowtWallet($this->owner, ['allocation_type' => 'remainder']);
    $expense = reviewExpense($this, 2000, ['occurred_at' => '2026-03-10T12:00:00Z']);
    $url = '/api/v1/flowt/transactions/'.$expense->id;
    $this->postJson($url.'/edit', ['wallet_id' => $this->food->id])->assertOk();

    $refund = flowtPosted($this->owner, 'income', 1001, [$this->main->id => 1001], ['occurred_at' => '2026-03-11T12:00:00Z']);
    $this->postJson($url.'/compensations', [
        'allocations' => [['transaction_id' => $refund->id, 'amount_minor' => 1001]],
    ])->assertOk();

    $summaryUrl = '/api/v1/flowt/transactions/summary?group_by=wallet';
    foreach (['' => [2000, 1000], '&from=2026-03-10&to=2026-03-10' => [999, 499]] as $query => [$total, $overflow]) {
        $summary = $this->getJson($summaryUrl.$query)->assertOk()->assertJsonPath('data.totals.0.expense_minor', $total)->json('data');
        $groups = collect($summary['groups'])->keyBy('key');
        expect($groups[$this->food->id]['expense_minor'])->toBe($total)
            ->and($groups[$this->main->id]['expense_minor'])->toBe($overflow)
            ->and($groups[$rest->id]['expense_minor'])->toBe(-$overflow)
            ->and($groups->sum('expense_minor'))->toBe($total);
    }
});

it('respeta la versión, la configuración y las decisiones del usuario', function () {
    $expense = reviewExpense($this);
    $proposal = reviewProposal($this, $expense, ['category_id' => $this->category->id]);
    $this->patchJson('/api/v1/flowt/transactions/'.$expense->id, ['notes' => 'nota'])->assertOk();
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review', ['proposal' => $proposal])->assertStatus(409)->assertJsonPath('reason', 'version_conflict');

    $this->patchJson('/api/v1/flowt/transactions/'.$expense->id, ['category_id' => $this->category->id])->assertOk()
        ->assertJsonPath('data.review.provenance.category_id.source', 'manual');
    $other = Category::query()->whereNull('user_id')->where('kind', 'expense')->where('code', '!=', 'alimentacion')->firstOrFail();
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review', ['proposal' => reviewProposal($this, $expense, ['category_id' => $other->id])])
        ->assertStatus(409)->assertJsonPath('reason', 'manual_field')->assertJsonValidationErrors('category_id');

    $stale = reviewProposal($this, $expense, ['name' => 'Mercadona']);
    $this->putJson('/api/v1/flowt/reviews/category-wallets/'.$this->category->id, ['wallet_id' => $this->food->id])->assertOk();
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review', ['proposal' => $stale])->assertStatus(409)->assertJsonPath('reason', 'configuration_conflict');
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review', ['proposal' => [...reviewProposal($this, $expense), 'amount_minor' => 1]])
        ->assertUnprocessable()->assertJsonPath('reason', 'forbidden_fields');
});

it('bloquea usuario, carteras y movimientos en el mismo orden al aplicar, editar y revertir una revisión', function () {
    $reviewed = reviewExpense($this);
    $edited = reviewExpense($this);
    $url = '/api/v1/flowt/transactions/';
    $proposal = reviewProposal($this, $reviewed, ['name' => 'Compra revisada']);

    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/from "(users|flowt_wallets|flowt_transactions)".*for (?:no key )?update$/i', $query->sql, $match) === 1) {
            $locks[] = $match[1];
        }
    });

    $expected = ['users', 'flowt_wallets', 'flowt_transactions'];
    $applied = $this->postJson($url.$reviewed->id.'/review', ['proposal' => $proposal])->assertOk()->json('data');
    expect(array_values(array_unique($locks)))->toBe($expected);
    $locks = [];
    $this->postJson($url.$edited->id.'/edit', ['name' => 'Compra editada'])->assertOk();
    expect(array_values(array_unique($locks)))->toBe($expected);
    $locks = [];
    $this->postJson('/api/v1/flowt/reviews/'.$applied['review_id'].'/revert')->assertOk()->assertJsonPath('data.reverted', true);
    expect(array_values(array_unique($locks)))->toBe($expected);
});

it('aplaza con espera creciente y pasa al usuario al tercer intento', function () {
    $expense = reviewExpense($this);
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review/defer', ['state' => 'waiting_evidence', 'reason' => 'Falta el correo'])->assertOk()
        ->assertJsonPath('data.state', 'waiting_evidence')->assertJsonPath('data.attempts', 1);
    $this->getJson('/api/v1/flowt/reviews/pending')->assertOk()->assertJsonPath('data.items', []);
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review/defer', ['state' => 'retryable_error', 'reason' => 'x'])->assertOk();
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review/defer', ['state' => 'retryable_error', 'reason' => 'x'])->assertOk()
        ->assertJsonPath('data.state', 'needs_user_input');
    $this->getJson('/api/v1/flowt/reviews/questions')->assertOk()->assertJsonPath('data.errors.0.transaction_id', $expense->id);
});

it('guarda una pregunta agrupada y la respuesta reabre sus revisiones', function () {
    $first = reviewExpense($this);
    $second = reviewExpense($this, 3000);
    $body = ['question_id' => 'pregunta-1', 'transaction_ids' => [$first->id, $second->id], 'question' => '¿Son la misma compra?'];
    $id = $this->postJson('/api/v1/flowt/reviews/questions', $body)->assertOk()->assertJsonPath('data.state', 'open')->json('data.question_id');
    expect($this->postJson('/api/v1/flowt/reviews/questions', $body)->assertOk()->json('data.question_id'))->toBe($id);
    $this->postJson('/api/v1/flowt/reviews/questions', [...$body, 'question' => 'Otra'])->assertStatus(409);
    $this->getJson('/api/v1/flowt/reviews/questions')->assertOk()->assertJsonPath('data.items.0.id', $id);

    $this->postJson('/api/v1/flowt/reviews/questions/answer', ['question_id' => 'pregunta-1', 'answer' => 'No'])->assertOk()->assertJsonPath('data.state', 'resolved');
    $this->getJson('/api/v1/flowt/reviews/pending')->assertOk()->assertJsonCount(2, 'data.items')->assertJsonPath('data.items.0.user_answer', 'No');
});

it('edita como decisión del usuario y lleva el gasto a la cartera de su categoría', function () {
    $this->putJson('/api/v1/flowt/reviews/category-wallets/'.$this->category->id, ['wallet_id' => $this->food->id])->assertOk();
    $expense = flowtPosted($this->owner, 'expense', 1500, [$this->main->id => -1500]);
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/edit', ['category_id' => $this->category->id])->assertOk()
        ->assertJsonPath('data.changes.wallet_id', $this->food->id);
    $this->getJson('/api/v1/flowt/transactions/'.$expense->id)->assertOk()
        ->assertJsonPath('data.entries.0.wallet_id', $this->food->id)
        ->assertJsonPath('data.review.provenance.category_id.source', 'manual')
        ->assertJsonPath('data.review.provenance.wallet_id.source_detail', 'user_category_mapping');
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/edit', ['wallet_id' => $this->main->id])->assertOk();
    $this->getJson('/api/v1/flowt/transactions/'.$expense->id)->assertOk()->assertJsonPath('data.entries.0.wallet_id', $this->main->id)
        ->assertJsonPath('data.review.provenance.wallet_id.source', 'manual');
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/edit', [])->assertUnprocessable();

    // Un gasto nuevo sin cartera con esa categoría sale de la cartera asignada.
    $this->postJson('/api/v1/flowt/transactions', ['kind' => 'expense', 'concept' => 'Fruta', 'amount_minor' => 700, 'category_id' => $this->category->id])
        ->assertCreated()->assertJsonPath('data.entries.0.wallet_id', $this->food->id);
    $this->putJson('/api/v1/flowt/reviews/category-wallets/'.$this->category->id, ['wallet_id' => null])->assertOk()
        ->assertJsonPath('data.category_wallets', []);
});

it('no deja ver ni tocar revisiones ajenas', function () {
    $stranger = flowtUser();
    $wallet = flowtWallet($stranger, ['wallet_type' => 'primary']);
    $foreign = flowtPosted($stranger, 'expense', 100, [$wallet->id => -100]);
    ReviewJob::query()->create(['user_id' => $stranger->id, 'transaction_id' => $foreign->id]);
    $this->getJson('/api/v1/flowt/transactions/'.$foreign->id.'/review')->assertNotFound();
    $this->postJson('/api/v1/flowt/transactions/'.$foreign->id.'/review/defer', ['state' => 'retryable_error', 'reason' => 'x'])->assertNotFound();
    $this->getJson('/api/v1/flowt/reviews/pending')->assertOk()->assertJsonPath('data.items', []);
});

it('expone la revisión por MCP con el contrato del Worker', function () {
    $expense = reviewExpense($this);
    $read = mcpToken($this->owner);
    $write = mcpToken($this->owner, write: true);
    expect(mcpJson(mcpTool($read, 'list_pending_reviews'))['items'][0]['transaction']['id'])->toBe($expense->id);
    $context = mcpJson(mcpTool($read, 'get_movement_context', ['movement_id' => $expense->id]));
    $revision = mcpJson(mcpTool($read, 'get_finance_configuration'))['configuration']['revision'];
    $proposal = ['expected_version' => $context['version'], 'configuration_revision' => $revision, 'operation_id' => 'mcp-1', 'reason' => 'Supermercado', 'category' => 'alimentacion'];
    expect(mcpJson(mcpTool($read, 'preview_review', ['movement_id' => $expense->id, 'proposal' => $proposal]))['changes']['category_id'])->toBe($this->category->id)
        ->and(mcpTool($read, 'apply_review', ['movement_id' => $expense->id, 'proposal' => $proposal])->json('error'))->not->toBeNull();
    $review = mcpJson(mcpTool($write, 'apply_review', ['movement_id' => $expense->id, 'proposal' => $proposal]));
    expect(mcpJson(mcpTool($read, 'get_review_history'))['items'][0]['id'])->toBe($review['review_id']);
    expect(mcpJson(mcpTool($write, 'revert_review', ['review_id' => $review['review_id']]))['reverted'])->toBeTrue();
    expect(mcpJson(mcpTool($write, 'set_category_hucha', ['category' => 'alimentacion', 'hucha_id' => $this->food->id]))['configuration']['revision'])->toBe(1);
    expect(mcpJson(mcpTool($write, 'update_movement', ['movement_id' => $expense->id, 'name' => 'Mercadona']))['movement']['concepto'])->toBe('Mercadona');
});

it('rechaza un identificador de operación de más de 200 caracteres', function () {
    $expense = reviewExpense($this);
    $proposal = reviewProposal($this, $expense, ['operation_id' => str_repeat('a', 201)]);

    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review/preview', ['proposal' => $proposal])->assertStatus(422)
        ->assertJsonPath('reason', 'invalid_operation');
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review', ['proposal' => $proposal])->assertStatus(422)
        ->assertJsonPath('reason', 'invalid_operation');
});

it('responde 422 y no aplica nada si la suscripción nueva supera el límite', function () {
    config(['flowt.max_subscriptions' => 0]);
    $month = now()->startOfMonth()->addDays(9);
    $expense = reviewExpense($this, 1299, ['occurred_at' => $month->copy()->subMonth()]);
    $older = collect([2, 3])->map(fn (int $back) => flowtPosted($this->owner, 'expense', 1299, [$this->main->id => -1299],
        ['concept' => 'NETFLIX', 'occurred_at' => $month->copy()->subMonths($back)])->id)->all();
    $proposal = reviewProposal($this, $expense, ['new_subscription' => [
        'name' => 'Netflix', 'amount_minor' => 1299, 'frequency' => 'monthly', 'day' => 10,
        'anchor_date' => $month->copy()->subMonth()->toDateString(), 'evidence_transaction_ids' => [$expense->id, ...$older],
        'reason' => 'Cobro mensual del mismo importe.',
    ]]);

    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/review', ['proposal' => $proposal])->assertStatus(422)
        ->assertJsonPath('reason', 'invalid_subscription');
    expect($expense->fresh()->review_version)->toBe($expense->review_version);
});

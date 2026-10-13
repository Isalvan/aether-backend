<?php

use Flowt\Categories\Models\Category;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Accounts\Models\UserPreference;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
});

it('ordena por fecha e id descendentes y pagina con el formato común', function () {
    $old = flowtPosted($this->owner, 'income', 100, [$this->wallet->id => 100], ['occurred_at' => '2026-01-01T00:00:00Z']);
    $sameDay = [];
    for ($index = 0; $index < 2; $index++) {
        $sameDay[] = flowtPosted($this->owner, 'income', 100, [$this->wallet->id => 100], ['occurred_at' => '2026-01-02T00:00:00Z'])->id;
    }
    rsort($sameDay, SORT_STRING);
    $response = $this->getJson('/api/v1/flowt/transactions?per_page=1')->assertOk()->assertJsonCount(1, 'data');
    expect($response->json('meta'))->toEqual(['current_page' => 1, 'per_page' => 1, 'total' => 3, 'last_page' => 3]);
    $response->assertJsonPath('data.0.id', $sameDay[0]);
    $this->getJson('/api/v1/flowt/transactions?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $sameDay[1]);
    $this->getJson('/api/v1/flowt/transactions?per_page=1&page=3')->assertOk()->assertJsonPath('data.0.id', $old->id);
    $this->getJson('/api/v1/flowt/transactions?page=99')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/flowt/transactions')->assertOk()->assertJsonPath('meta.per_page', 25);
});

it('aplica cada filtro y su combinación a los movimientos de la cuenta', function () {
    $otherWallet = flowtWallet($this->owner);
    $category = Category::query()->create(['user_id' => $this->owner->id, 'label' => 'Gastos', 'kind' => 'expense']);
    $income = flowtPosted($this->owner, 'income', 100, [$this->wallet->id => 100], ['concept' => 'Salario', 'occurred_at' => '2026-01-01T12:00:00Z']);
    $expense = flowtPosted($this->owner, 'expense', 50, [$otherWallet->id => -50], [
        'concept' => 'Compra especial', 'category_id' => $category->id, 'occurred_at' => '2026-01-02T12:00:00Z',
    ]);
    $transfer = flowtPosted($this->owner, 'transfer', 10, [$this->wallet->id => -10, $otherWallet->id => 10], ['occurred_at' => '2026-01-03T12:00:00Z']);

    $this->getJson('/api/v1/flowt/transactions?kind=income')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $income->id);
    $this->getJson('/api/v1/flowt/transactions?kind=expense')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $expense->id);
    $this->getJson('/api/v1/flowt/transactions?kind=transfer')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $transfer->id);
    $this->getJson('/api/v1/flowt/transactions?wallet_id='.$this->wallet->id)->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $transfer->id)->assertJsonPath('data.1.id', $income->id);
    $this->getJson('/api/v1/flowt/transactions?category_id='.$category->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $expense->id);
    $this->getJson('/api/v1/flowt/transactions?category_id=none')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/flowt/transactions?from=2026-01-02')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/flowt/transactions?to=2026-01-02')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/flowt/transactions?search=ESPECIAL')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $expense->id);
    $query = http_build_query(['kind' => 'expense', 'status' => 'posted', 'wallet_id' => $otherWallet->id,
        'category_id' => $category->id, 'from' => '2026-01-02', 'to' => '2026-01-02', 'search' => 'especial']);
    $this->getJson('/api/v1/flowt/transactions?'.$query)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $expense->id);
});

it('convierte los dos límites locales de Nueva York a UTC de forma inclusiva', function () {
    UserPreference::query()->create(['user_id' => $this->owner->id, 'timezone' => 'America/New_York', 'locale' => 'es-ES', 'theme' => 'system']);
    $start = flowtPosted($this->owner, 'income', 1, [$this->wallet->id => 1], ['occurred_at' => '2026-01-09T05:00:00Z']);
    $previousLocalDay = flowtPosted($this->owner, 'income', 1, [$this->wallet->id => 1], ['occurred_at' => '2026-01-10T03:30:00Z']);
    $end = flowtPosted($this->owner, 'income', 1, [$this->wallet->id => 1], ['occurred_at' => '2026-01-10T04:59:59Z']);
    $next = flowtPosted($this->owner, 'income', 1, [$this->wallet->id => 1], ['occurred_at' => '2026-01-10T05:00:00Z']);
    flowtPosted($this->owner, 'income', 1, [$this->wallet->id => 1], ['occurred_at' => '2026-01-09T04:59:59Z']);

    $this->getJson('/api/v1/flowt/transactions?from=2026-01-09&to=2026-01-09')->assertOk()->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.id', $end->id)->assertJsonPath('data.1.id', $previousLocalDay->id)->assertJsonPath('data.2.id', $start->id);
    $this->getJson('/api/v1/flowt/transactions?from=2026-01-10')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $next->id);
    $this->getJson('/api/v1/flowt/transactions?to=2026-01-09')->assertOk()->assertJsonCount(4, 'data');
});

it('respeta el día de veintitrés horas al cambiar a horario de verano', function () {
    UserPreference::query()->create(['user_id' => $this->owner->id, 'timezone' => 'America/New_York', 'locale' => 'es-ES', 'theme' => 'system']);
    flowtPosted($this->owner, 'income', 1, [$this->wallet->id => 1], ['occurred_at' => '2026-03-08T05:00:00Z']);
    flowtPosted($this->owner, 'income', 1, [$this->wallet->id => 1], ['occurred_at' => '2026-03-09T03:59:59Z']);
    flowtPosted($this->owner, 'income', 1, [$this->wallet->id => 1], ['occurred_at' => '2026-03-09T04:00:00Z']);
    $this->getJson('/api/v1/flowt/transactions?from=2026-03-08&to=2026-03-08')->assertOk()->assertJsonCount(2, 'data');
});

it('busca porcentajes, guiones bajos y barras como caracteres literales', function (string $needle, string $concept, string $decoy) {
    $movement = flowtPosted($this->owner, 'income', 1, [$this->wallet->id => 1], ['concept' => $concept]);
    flowtPosted($this->owner, 'income', 1, [$this->wallet->id => 1], ['concept' => $decoy]);
    $this->getJson('/api/v1/flowt/transactions?'.http_build_query(['search' => $needle]))->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $movement->id);
})->with([
    'porcentaje' => ['%', 'Descuento 20%', 'Descuento 200'],
    'guion bajo' => ['_', 'Clave_A', 'ClaveXA'],
    'barra' => ['\\', 'Clave\\A', 'ClaveXA'],
    'combinados' => ['%_', 'Literal %_ aquí', 'Literal AB aquí'],
]);

it('aísla listados y filtros incluso si la cuenta es administradora', function (string $role) {
    $this->owner->update(['role' => $role]);
    $other = flowtUser();
    $foreignWallet = flowtWallet($other);
    $foreignCategory = Category::query()->create(['user_id' => $other->id, 'label' => 'Privada', 'kind' => 'income']);
    $mine = flowtPosted($this->owner, 'income', 1, [$this->wallet->id => 1]);
    flowtPosted($other, 'income', 100, [$foreignWallet->id => 100], ['category_id' => $foreignCategory->id]);
    $this->getJson('/api/v1/flowt/transactions')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id);
    $this->getJson('/api/v1/flowt/transactions?status=all&wallet_id='.$foreignWallet->id)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/flowt/transactions?category_id='.$foreignCategory->id)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/flowt/transactions?wallet_id='.(string) Str::uuid7())->assertOk()->assertJsonCount(0, 'data');
})->with(['user', 'admin']);

it('carga asientos, carteras y categorías con un número constante de consultas', function () {
    $category = Category::query()->create(['user_id' => $this->owner->id, 'label' => 'Propia', 'kind' => 'income']);
    for ($index = 0; $index < 8; $index++) {
        $wallet = flowtWallet($this->owner);
        flowtPosted($this->owner, 'income', 1, [$wallet->id => 1], ['category_id' => $category->id]);
    }
    $queries = [];
    $active = true;
    DB::listen(function (QueryExecuted $query) use (&$queries, &$active): void {
        if ($active && str_starts_with(strtolower($query->sql), 'select')) {
            $queries[] = strtolower($query->sql);
        }
    });
    try {
        $this->getJson('/api/v1/flowt/transactions')->assertOk()->assertJsonCount(8, 'data');
    } finally {
        $active = false;
    }
    foreach (['flowt_transaction_entries', 'flowt_wallets', 'flowt_categories'] as $table) {
        expect(count(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "'.$table.'"'))))->toBe(1);
    }
});

it('rechaza filtros inválidos con 422', function (array $filter) {
    $this->getJson('/api/v1/flowt/transactions?'.http_build_query($filter))->assertUnprocessable()->assertJsonValidationErrors(array_key_last($filter));
})->with([
    [['kind' => 'invalid']], [['status' => 'pending']], [['wallet_id' => 'invalid']], [['category_id' => 'invalid']],
    [['from' => '2026-02-30']], [['to' => '2026-13-01']], [['from' => '2026-01-02', 'to' => '2026-01-01']],
    [['search' => str_repeat('a', 101)]], [['page' => 0]], [['per_page' => 101]],
]);

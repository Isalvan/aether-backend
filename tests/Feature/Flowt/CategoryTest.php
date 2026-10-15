<?php

use Flowt\Categories\Actions\CategoryMutation;
use Flowt\Categories\Exceptions\CategoryException;
use Flowt\Categories\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Platform\Identity\Enums\UserRole;

uses(RefreshDatabase::class);

beforeEach(function () {
    Auth::forgetGuards();
});

it('lists the eighteen system categories followed by the own categories and filters kind', function () {
    $user = flowtUser();
    $expense = Category::query()->create(['user_id' => $user->id, 'label' => 'Z gasto', 'kind' => 'expense']);
    $income = Category::query()->create(['user_id' => $user->id, 'label' => 'A ingreso', 'kind' => 'income']);
    $both = Category::query()->create(['user_id' => $user->id, 'label' => 'B común', 'kind' => 'both']);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $response = $this->getJson('/api/v1/flowt/categories')->assertOk()->assertJsonCount(21, 'data');
    expect(array_column(array_slice($response->json('data'), 0, 18), 'is_system'))->toBe(array_fill(0, 18, true));
    $response->assertJsonPath('data.18.id', $income->id)->assertJsonPath('data.19.id', $both->id)->assertJsonPath('data.20.id', $expense->id);
    $expenses = $this->getJson('/api/v1/flowt/categories?kind=expense')->assertOk()->assertJsonCount(13, 'data')->json('data');
    expect(array_column($expenses, 'id'))->toContain($expense->id, $both->id)->not->toContain($income->id);
    $incomes = $this->getJson('/api/v1/flowt/categories?kind=income')->assertOk()->assertJsonCount(9, 'data')->json('data');
    expect(array_column($incomes, 'id'))->toContain($income->id, $both->id)->not->toContain($expense->id);
    $this->getJson('/api/v1/flowt/categories?kind=both')->assertUnprocessable()->assertJsonValidationErrors('kind');
});

it('creates trimmed custom categories and rejects case insensitive duplicates', function () {
    $user = flowtUser();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $created = $this->postJson('/api/v1/flowt/categories', ['label' => '  Viajes  ', 'kind' => 'both'])->assertCreated()
        ->assertJsonPath('data.label', 'Viajes')->assertJsonPath('data.code', null)->assertJsonPath('data.is_system', false);
    $id = $created->json('data.id');
    $this->postJson('/api/v1/flowt/categories', ['label' => '  vIAJES ', 'kind' => 'income'])->assertUnprocessable()->assertJsonValidationErrors('label');
    $this->patchJson('/api/v1/flowt/categories/'.$id, ['label' => '  Vacaciones  ', 'kind' => 'expense'])->assertOk()->assertJsonPath('data.label', 'Vacaciones')->assertJsonPath('data.kind', 'expense');
    $this->patchJson('/api/v1/flowt/categories/'.$id, ['label' => 'vacaciones'])->assertOk();
    $second = $this->postJson('/api/v1/flowt/categories', ['label' => 'Otros', 'kind' => 'both'])->assertCreated()->json('data.id');
    $this->patchJson('/api/v1/flowt/categories/'.$second, ['label' => 'VACACIONES'])->assertUnprocessable()->assertJsonValidationErrors('label');
    expect(Category::query()->where('user_id', $user->id)->count())->toBe(2);
});

it('rejects invalid category input', function (array $body, string $field) {
    $user = flowtUser();
    $category = Category::query()->create(['user_id' => $user->id, 'label' => 'Original', 'kind' => 'both']);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->postJson('/api/v1/flowt/categories', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->patchJson('/api/v1/flowt/categories/'.$category->id, $body)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect($category->fresh()->label)->toBe('Original')->and(Category::query()->where('user_id', $user->id)->count())->toBe(1);
})->with([
    'vacía' => [['label' => '', 'kind' => 'both'], 'label'],
    'espacios' => [['label' => '   ', 'kind' => 'both'], 'label'],
    'larga' => [['label' => str_repeat('a', 51), 'kind' => 'both'], 'label'],
    'control' => [['label' => "Una\x01etiqueta", 'kind' => 'both'], 'label'],
    'salto' => [['label' => "Una\netiqueta", 'kind' => 'both'], 'label'],
    'tipo' => [['label' => 'Etiqueta', 'kind' => 'transfer'], 'kind'],
    'nulo' => [['label' => null, 'kind' => 'both'], 'label'],
]);

it('translates the case insensitive database unique index and rolls back', function () {
    $user = flowtUser();
    $category = Category::query()->create(['user_id' => $user->id, 'label' => 'Viajes', 'kind' => 'both']);
    expect(fn () => app(CategoryMutation::class)->execute($user, function () use ($user, $category) {
        $category->update(['kind' => 'income']);

        return Category::query()->create(['user_id' => $user->id, 'label' => 'VIAJES', 'kind' => 'expense']);
    }))->toThrow(CategoryException::class, 'Ya existe una categoría con esta etiqueta.');
    expect($category->fresh()->kind)->toBe('both')
        ->and(Category::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('prevents a kind change for categories used in posted or voided transactions', function (bool $voided) {
    $user = flowtUser();
    $wallet = flowtWallet($user);
    $category = Category::query()->create(['user_id' => $user->id, 'label' => 'Usada', 'kind' => 'expense']);
    $transaction = flowtPosted($user, 'expense', 100, [$wallet->id => -100], ['category_id' => $category->id]);
    if ($voided) {
        $transaction->forceFill(['status' => 'voided', 'voided_at' => now()])->save();
    }
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $url = '/api/v1/flowt/categories/'.$category->id;
    $this->patchJson($url, ['label' => 'No guardar', 'kind' => 'income'])->assertUnprocessable()->assertJsonValidationErrors('kind');
    expect($category->fresh()->label)->toBe('Usada')->and($category->fresh()->kind)->toBe('expense');
    $this->patchJson($url, ['label' => 'Renombrada', 'kind' => 'expense'])->assertOk();
    $this->deleteJson($url)->assertNoContent();
    $this->getJson('/api/v1/flowt/categories')->assertOk()->assertJsonCount(18, 'data');
    expect(Category::withTrashed()->findOrFail($category->id)->trashed())->toBeTrue()
        ->and($transaction->fresh()->category->label)->toBe('Renombrada');
})->with([false, true]);

it('deletes categories logically and permits reuse of the label', function () {
    $user = flowtUser();
    $category = Category::query()->create(['user_id' => $user->id, 'label' => 'Propia', 'kind' => 'both']);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->deleteJson('/api/v1/flowt/categories/'.$category->id)->assertNoContent();
    $this->getJson('/api/v1/flowt/categories')->assertOk()->assertJsonCount(18, 'data');
    $missing = $this->deleteJson('/api/v1/flowt/categories/'.Str::uuid7())->assertNotFound()->json();
    $this->deleteJson('/api/v1/flowt/categories/'.$category->id)->assertNotFound()->assertExactJson($missing);
    $this->patchJson('/api/v1/flowt/categories/'.$category->id, ['label' => 'Cambio'])->assertNotFound()->assertExactJson($missing);
    $this->postJson('/api/v1/flowt/categories', ['label' => 'PROPIA', 'kind' => 'income'])->assertCreated();
});

it('forbids modifying and deleting system categories with a stable response', function () {
    $user = flowtUser();
    $category = Category::query()->whereNull('user_id')->firstOrFail();
    $before = $category->fresh()->getAttributes();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $body = ['message' => 'Las categorías del sistema no se pueden modificar.'];
    $this->patchJson('/api/v1/flowt/categories/'.$category->id, ['label' => 'Cambio'])->assertForbidden()->assertExactJson($body);
    $this->deleteJson('/api/v1/flowt/categories/'.$category->id)->assertForbidden()->assertExactJson($body);
    expect($category->fresh()->getAttributes())->toEqual($before);
});

it('enforces the custom category limit and excludes deleted categories from it', function () {
    config(['flowt.max_custom_categories' => 1]);
    $user = flowtUser();
    $category = Category::query()->create(['user_id' => $user->id, 'label' => 'Propia', 'kind' => 'both']);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->postJson('/api/v1/flowt/categories', ['label' => 'Otra', 'kind' => 'both'])->assertUnprocessable()->assertJsonValidationErrors('label');
    $this->deleteJson('/api/v1/flowt/categories/'.$category->id)->assertNoContent();
    $this->postJson('/api/v1/flowt/categories', ['label' => 'Otra', 'kind' => 'both'])->assertCreated();
});

it('isolates custom categories for ordinary users and administrators with Flowt access', function (bool $admin) {
    $user = flowtUser($admin ? ['role' => UserRole::ADMIN] : []);
    $other = flowtUser();
    $foreign = Category::query()->create(['user_id' => $other->id, 'label' => 'Ajena', 'kind' => 'both']);
    $wallet = flowtWallet($other);
    flowtPosted($other, 'income', 100, [$wallet->id => 100], ['category_id' => $foreign->id]);
    $before = $foreign->fresh()->getAttributes();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->getJson('/api/v1/flowt/categories')->assertOk()->assertJsonCount(18, 'data');
    $missing = $this->patchJson('/api/v1/flowt/categories/'.Str::uuid7(), ['label' => 'Cambio'])->assertNotFound()->json();
    $this->patchJson('/api/v1/flowt/categories/'.$foreign->id, ['label' => 'Cambio'])->assertNotFound()->assertExactJson($missing);
    $this->deleteJson('/api/v1/flowt/categories/'.$foreign->id)->assertNotFound()->assertExactJson($missing);
    $this->postJson('/api/v1/flowt/categories', ['label' => 'Ajena', 'kind' => 'both'])->assertCreated();
    expect($foreign->fresh()->getAttributes())->toEqual($before);
})->with([false, true]);

it('requires a session for all category endpoints', function (string $method, string $path, array $body) {
    $this->json($method, '/api/v1/flowt/'.$path, $body)->assertUnauthorized();
})->with([
    ['GET', 'categories', []], ['POST', 'categories', ['label' => 'Propia', 'kind' => 'both']],
    ['PATCH', 'categories/00000000-0000-7000-8000-000000000001', ['label' => 'Cambio']],
    ['DELETE', 'categories/00000000-0000-7000-8000-000000000001', []],
]);

it('denies all category endpoints without Flowt even to administrators', function (bool $admin) {
    $user = userWithoutFlowt($admin ? ['role' => UserRole::ADMIN] : []);
    $category = Category::query()->create(['user_id' => $user->id, 'label' => 'Propia', 'kind' => 'both']);
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->getJson('/api/v1/flowt/categories')->assertForbidden();
    $this->postJson('/api/v1/flowt/categories', ['label' => 'Otra', 'kind' => 'both'])->assertForbidden();
    $this->patchJson('/api/v1/flowt/categories/'.$category->id, ['label' => 'Cambio'])->assertForbidden();
    $this->deleteJson('/api/v1/flowt/categories/'.$category->id)->assertForbidden();
})->with([false, true]);

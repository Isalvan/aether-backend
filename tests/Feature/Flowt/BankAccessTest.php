<?php

use Flowt\Transactions\Models\FinancialAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('exige sesión en cada ruta de bancos', function (string $method, string $suffix) {
    $this->json($method, '/api/v1/flowt/banks'.$suffix)->assertUnauthorized();
})->with([
    ['GET', ''], ['POST', ''], ['PATCH', '/00000000-0000-7000-8000-000000000001'],
    ['DELETE', '/00000000-0000-7000-8000-000000000001'], ['PUT', '/00000000-0000-7000-8000-000000000001/anchor'],
]);

it('exige acceso a Flowt en cada ruta de bancos', function (string $method, string $suffix) {
    $user = userWithoutFlowt();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->json($method, '/api/v1/flowt/banks'.$suffix)->assertForbidden();
})->with([
    ['GET', ''], ['POST', ''], ['PATCH', '/00000000-0000-7000-8000-000000000001'],
    ['DELETE', '/00000000-0000-7000-8000-000000000001'], ['PUT', '/00000000-0000-7000-8000-000000000001/anchor'],
]);

it('trata bancos ajenos como inexistentes incluso para administradores', function (string $role) {
    $user = flowtUser(['role' => $role]);
    $other = flowtUser();
    $bank = FinancialAccount::query()->create(['user_id' => $other->id, 'name' => 'Ajeno', 'currency' => 'EUR',
        'anchor_balance_minor' => 1000, 'anchored_at' => '2026-01-01T00:00:00Z']);
    $wallet = flowtWallet($other);
    flowtPosted($other, 'income', 500, [$wallet->id => 500], ['financial_account_id' => $bank->id]);
    $before = $bank->fresh()->getAttributes();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->getJson('/api/v1/flowt/banks')->assertOk()->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.total_estimated_minor', 0)->assertJsonPath('meta.wallets_total_minor', 0);
    foreach ([$bank->id, (string) Str::uuid7()] as $id) {
        $this->patchJson('/api/v1/flowt/banks/'.$id, [])->assertNotFound();
        $this->putJson('/api/v1/flowt/banks/'.$id.'/anchor', [])->assertNotFound();
        $this->deleteJson('/api/v1/flowt/banks/'.$id)->assertNotFound();
    }
    expect($bank->fresh()->getAttributes())->toEqual($before);
})->with(['user', 'admin']);

it('restringe los parámetros de banco a UUID', function (string $method, string $suffix) {
    $user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $this->json($method, '/api/v1/flowt/banks/invalid'.$suffix)->assertNotFound();
})->with([['PATCH', ''], ['DELETE', ''], ['PUT', '/anchor']]);

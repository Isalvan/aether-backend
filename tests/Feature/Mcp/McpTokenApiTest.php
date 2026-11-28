<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Platform\Audit\Models\AuditEntry;
use Platform\Identity\Models\User;

uses(RefreshDatabase::class);

function mcpSession($test, User $user): void
{
    Auth::forgetGuards();
    $test->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
}

it('crea, lista y revoca tokens propios sin volver a mostrar su valor', function () {
    $user = flowtUser();
    mcpSession($this, $user);
    $created = $this->postJson('/api/v1/account/mcp-tokens', ['application' => 'flowt', 'name' => 'Claude', 'write' => true, 'expires_in_days' => 30])
        ->assertCreated()->assertJsonPath('data.application', 'flowt')->assertJsonPath('data.write', true)->json('data');
    expect($created['token'])->toBeString()->not->toBeEmpty()
        ->and(PersonalAccessToken::query()->value('token'))->not->toBe($created['token'])
        ->and(PersonalAccessToken::query()->first()->expires_at->isSameDay(now()->addDays(30)))->toBeTrue();
    $list = $this->getJson('/api/v1/account/mcp-tokens')->assertOk()->json('data');
    expect($list)->toHaveCount(1)->and($list[0])->not->toHaveKey('token')->and($list[0]['name'])->toBe('Claude');
    $this->deleteJson('/api/v1/account/mcp-tokens/'.$created['id'])->assertNoContent();
    expect(PersonalAccessToken::query()->count())->toBe(0)
        ->and(AuditEntry::query()->whereIn('action', ['platform.mcp_token.created', 'platform.mcp_token.revoked'])->count())->toBe(2);
});

it('no permite tokens de aplicaciones sin acceso, de más de 90 días ni revocar los ajenos', function () {
    $user = flowtUser();
    $other = flowtUser();
    mcpSession($this, $other);
    $foreign = $this->postJson('/api/v1/account/mcp-tokens', ['application' => 'flowt', 'name' => 'Ajeno'])->assertCreated()->json('data.id');
    mcpSession($this, $user);
    $this->postJson('/api/v1/account/mcp-tokens', ['application' => 'zenith', 'name' => 'Sin acceso'])->assertForbidden();
    $this->postJson('/api/v1/account/mcp-tokens', ['application' => 'flowt', 'name' => 'Largo', 'expires_in_days' => 91])->assertUnprocessable();
    $this->postJson('/api/v1/account/mcp-tokens', ['application' => 'otra', 'name' => 'X'])->assertUnprocessable();
    $this->deleteJson('/api/v1/account/mcp-tokens/'.$foreign)->assertNotFound();
    $this->getJson('/api/v1/account/mcp-tokens')->assertOk()->assertJsonCount(0, 'data');
    expect(PersonalAccessToken::query()->count())->toBe(1);
});

it('crea tokens desde la consola', function () {
    $user = zenithUser();
    $this->artisan('aether:mcp:token', ['user' => $user->email, 'application' => 'zenith', '--write' => true])
        ->expectsOutput('Token creado. Guárdalo ahora: no se vuelve a mostrar.')->assertSuccessful();
    expect(PersonalAccessToken::query()->first()->abilities)->toBe(['zenith:read', 'zenith:write']);
    $this->artisan('aether:mcp:token', ['user' => $user->email, 'application' => 'zenith', '--days' => 120])->assertExitCode(2);
});

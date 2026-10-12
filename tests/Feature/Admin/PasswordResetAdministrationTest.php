<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Platform\Audit\Models\AuditEntry;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Origin', 'http://localhost:3000');
    $this->admin = UserFactory::new()->admin()->create();
    $this->target = UserFactory::new()->create();
    $this->uri = '/api/v1/admin/users/'.$this->target->id.'/password-reset';
});

it('requires authentication and the administrative permission', function () {
    $this->postJson($this->uri)->assertUnauthorized();
    Auth::forgetGuards();
    $this->actingAs($this->target, 'web')->withSession(['session_version' => 0]);
    $this->postJson($this->uri)->assertForbidden();
    expect(DB::table('password_reset_tokens')->count())->toBe(0)
        ->and(AuditEntry::count())->toBe(0);
});

it('returns 404 for nonexistent and malformed uuids', function () {
    Auth::forgetGuards();
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => 0]);
    foreach ([(string) Str::uuid7(), 'not-a-uuid'] as $id) {
        $this->postJson('/api/v1/admin/users/'.$id.'/password-reset')->assertNotFound();
    }
});

it('rejects disabled and deleted accounts', function (bool $deleted) {
    if ($deleted) {
        $this->target->delete();
    } else {
        $this->target->forceFill(['status' => 'disabled'])->save();
    }
    Auth::forgetGuards();
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => 0]);
    $this->postJson($this->uri)->assertConflict()->assertExactJson([
        'message' => 'Solo se puede emitir un restablecimiento para una cuenta activa.',
    ]);
    expect(DB::table('password_reset_tokens')->count())->toBe(0)
        ->and(AuditEntry::count())->toBe(0);
})->with([false, true]);

it('issues only a hash and replaces the previous token without sending notifications', function () {
    Notification::fake();
    $this->travelTo(now()->startOfSecond());
    config(['platform.auth.password_reset_ttl_minutes' => 17]);
    Auth::forgetGuards();
    $this->actingAs($this->admin, 'web')->withSession(['session_version' => 0]);
    $oldHash = $this->target->getAuthPassword();

    $first = $this->postJson($this->uri)->assertCreated()->assertJsonStructure(['token', 'expires_at']);
    $firstToken = $first->json('token');
    $row = DB::table('password_reset_tokens')->where('email', $this->target->email)->sole();
    expect($row->token)->not->toBe($firstToken)
        ->and($row->user_id)->toBe($this->target->id)
        ->and(Hash::check($firstToken, $row->token))->toBeTrue()
        ->and(Carbon::parse($first->json('expires_at'))->equalTo(now()->addMinutes(17)))->toBeTrue();

    $second = $this->postJson($this->uri)->assertCreated();
    $secondToken = $second->json('token');
    $row = DB::table('password_reset_tokens')->where('email', $this->target->email)->sole();
    expect($secondToken)->not->toBe($firstToken)
        ->and(Hash::check($firstToken, $row->token))->toBeFalse()
        ->and(Hash::check($secondToken, $row->token))->toBeTrue()
        ->and(DB::table('password_reset_tokens')->count())->toBe(1)
        ->and($this->target->fresh()->session_version)->toBe(0)
        ->and($this->target->fresh()->getAuthPassword())->toBe($oldHash);

    $entries = AuditEntry::where('action', 'identity.user.password_reset_issued')->get();
    expect($entries)->toHaveCount(2);
    foreach ($entries as $entry) {
        expect($entry->actor_type)->toBe('user')
            ->and($entry->actor_user_id)->toBe($this->admin->id)
            ->and($entry->target_id)->toBe($this->target->id)
            ->and($entry->metadata)->toBe([]);
    }
    Notification::assertNothingSent();

    Auth::guard('web')->logout();
    session()->invalidate();
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/password/reset', [
        'email' => $this->target->email,
        'token' => $firstToken,
        'password' => 'reset-secure-password',
        'password_confirmation' => 'reset-secure-password',
    ])->assertUnprocessable()->assertJsonValidationErrors('token');
    $this->postJson('/api/v1/auth/password/reset', [
        'email' => $this->target->email,
        'token' => $secondToken,
        'password' => 'reset-secure-password',
        'password_confirmation' => 'reset-secure-password',
    ])->assertNoContent();
});

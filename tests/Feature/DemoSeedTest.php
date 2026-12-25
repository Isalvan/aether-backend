<?php

use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Platform\Identity\Models\User;
use Zenith\Workouts\Models\Workout;

uses(RefreshDatabase::class);

it('crea la cuenta demo con datos de Flowt y Zenith y es repetible', function () {
    $this->artisan('aether:demo', ['--email' => 'demo@example.test', '--password' => 'demo-password-123'])->assertExitCode(0);

    $user = User::query()->where('email', 'demo@example.test')->firstOrFail();
    $transactions = Transaction::query()->where('user_id', $user->id)->count();
    $workouts = Workout::query()->where('user_id', $user->id)->count();
    expect(Hash::check('demo-password-123', $user->password))->toBeTrue()
        ->and($transactions)->toBeGreaterThan(20)
        ->and($workouts)->toBeGreaterThan(10)
        ->and(Wallet::query()->where('user_id', $user->id)->count())->toBe(5);

    $this->artisan('aether:demo', ['--email' => 'demo@example.test', '--password' => 'demo-password-123'])->assertExitCode(0);
    expect(Transaction::query()->where('user_id', $user->id)->count())->toBe($transactions)
        ->and(Workout::query()->where('user_id', $user->id)->count())->toBe($workouts);
});

it('se niega a ejecutarse en producción', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('aether:demo')->assertExitCode(1);
    expect(User::query()->count())->toBe(0);
});

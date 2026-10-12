<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Identity\Enums\UserStatus;
use Platform\Notifications\Actions\SendNotification;
use Platform\Notifications\Exceptions\NotificationRecipientNotFound;
use Platform\Notifications\Models\Notification;

uses(RefreshDatabase::class);

it('creates a notification with the public contract and an internal route', function () {
    $user = UserFactory::new()->create();
    $application = ApplicationFactory::new()->create();
    $expiration = now()->addDay();
    $notification = app(SendNotification::class)->execute(
        $user->id, 'flowt.wallet.updated', 'Cartera actualizada', 'Consulta tus cambios.',
        $application->key, '/flowt/wallets', ['count' => 2, 'enabled' => true, 'amount' => 1.5, 'label' => 'Aviso', 'optional' => null], $expiration,
    );
    $stored = $notification->fresh();
    expect($stored->id)->toMatch('/^[0-9a-f-]{14}7/')
        ->and($stored->user_id)->toBe($user->id)
        ->and($stored->application_id)->toBe($application->id)
        ->and($stored->action_url)->toBe('/flowt/wallets')
        ->and($stored->type)->toBe('flowt.wallet.updated')
        ->and($stored->title)->toBe('Cartera actualizada')
        ->and($stored->body)->toBe('Consulta tus cambios.')
        ->and($stored->context)->toEqual(['count' => 2, 'enabled' => true, 'amount' => 1.5, 'label' => 'Aviso', 'optional' => null])
        ->and($stored->read_at)->toBeNull()
        ->and($stored->expires_at->equalTo($expiration->copy()->startOfSecond()))->toBeTrue();
});

it('supports notifications without optional fields and accepts validation boundaries', function () {
    $user = UserFactory::new()->create();
    $notification = app(SendNotification::class)->execute($user->id, str_repeat('a', 100), str_repeat('á', 200), str_repeat('b', 2000));
    expect($notification->application_id)->toBeNull()->and($notification->action_url)->toBeNull()
        ->and($notification->expires_at)->toBeNull()->and($notification->context)->toBe([]);
    $context = [];
    for ($i = 0; $i < 20; $i++) {
        $context['key_'.$i] = $i;
    }
    app(SendNotification::class)->execute($user->id, 'valid', 'Título', 'Cuerpo', actionUrl: '/'.str_repeat('a', 1999), context: $context);
    // {"v":""} ocupa 8 bytes: el límite incluye claves y sintaxis JSON.
    app(SendNotification::class)->execute($user->id, 'valid', 'Título', 'Cuerpo', context: ['v' => str_repeat('a', 4088)]);
    expect(Notification::count())->toBe(3);
});

it('rejects nonexistent and deleted recipients with a domain exception', function (string $state) {
    $id = (string) Str::uuid7();
    if ($state !== 'missing') {
        $user = UserFactory::new()->create();
        $id = $user->id;
        if ($state === 'soft_deleted') {
            $user->delete();
        } else {
            $user->update(['status' => UserStatus::DELETED]);
        }
    }
    expect(fn () => app(SendNotification::class)->execute($id, 'valid', 'Título', 'Cuerpo'))->toThrow(NotificationRecipientNotFound::class);
    expect(Notification::count())->toBe(0);
})->with(['missing', 'soft_deleted', 'deleted_status']);

it('rejects invalid arguments before storing anything', function (array $arguments) {
    $user = UserFactory::new()->create();
    $arguments = array_replace(['type' => 'valid', 'title' => 'Título', 'body' => 'Cuerpo'], $arguments);
    $arguments = ['userId' => $user->id, ...$arguments];
    expect(fn () => app(SendNotification::class)->execute(...$arguments))->toThrow(InvalidArgumentException::class);
    expect(Notification::count())->toBe(0);
})->with([
    'empty type' => [['type' => '']],
    'uppercase type' => [['type' => 'Platform.welcome']],
    'initial digit' => [['type' => '1invalid']],
    'digit in segment' => [['type' => 'platform.1invalid']],
    'initial underscore' => [['type' => '_invalid']],
    'empty segment' => [['type' => 'platform..welcome']],
    'trailing segment' => [['type' => 'platform.']],
    'hyphen' => [['type' => 'platform.bad-type']],
    'trailing newline' => [['type' => "valid\n"]],
    'long type' => [['type' => str_repeat('a', 101)]],
    'empty title' => [['title' => '']],
    'blank title' => [['title' => '   ']],
    'long title' => [['title' => str_repeat('a', 201)]],
    'empty body' => [['body' => '']],
    'blank body' => [['body' => " \t\n"]],
    'long body' => [['body' => str_repeat('a', 2001)]],
    'unknown application' => [['applicationKey' => 'missing']],
    'absolute URL' => [['actionUrl' => 'https://evil.test']],
    'protocol relative URL' => [['actionUrl' => '//evil.test']],
    'backslash URL' => [['actionUrl' => '/\\evil']],
    'scheme URL' => [['actionUrl' => 'javascript:alert(1)']],
    'relative URL' => [['actionUrl' => 'flowt/wallets']],
    'empty URL' => [['actionUrl' => '']],
    'space in URL' => [['actionUrl' => '/flowt wallets']],
    'unicode whitespace in URL' => [['actionUrl' => "/flowt\u{00A0}wallets"]],
    'control in URL' => [['actionUrl' => "/flowt\x00wallets"]],
    'newline in URL' => [['actionUrl' => "/flowt\n"]],
    'long URL' => [['actionUrl' => '/'.str_repeat('a', 2000)]],
    'many keys' => [['context' => array_combine(array_map(fn ($i) => 'k'.$i, range(1, 21)), range(1, 21))]],
    'array value' => [['context' => ['nested' => []]]],
    'object value' => [['context' => ['nested' => new stdClass]]],
    'numeric key' => [['context' => [1 => 'value']]],
    'password key' => [['context' => ['user_PASSWORD' => 'dummy']]],
    'token key' => [['context' => ['access_token' => 'dummy']]],
    'secret key' => [['context' => ['SECRET' => 'dummy']]],
    'cookie key' => [['context' => ['cookies' => 'dummy']]],
    'authorization key' => [['context' => ['Authorization' => 'dummy']]],
    'large JSON' => [['context' => ['value' => str_repeat('a', 4096)]]],
    'invalid JSON' => [['context' => ['value' => "\xB1"]]],
    'nonfinite number' => [['context' => ['value' => INF]]],
]);

it('requires a strictly future expiration', function (string $expiration) {
    $this->freezeTime();
    $user = UserFactory::new()->create();
    $date = $expiration === 'now' ? now() : now()->subSecond();
    expect(fn () => app(SendNotification::class)->execute($user->id, 'valid', 'Título', 'Cuerpo', expiresAt: $date))->toThrow(InvalidArgumentException::class);
    expect(Notification::count())->toBe(0);
})->with(['now', 'past']);

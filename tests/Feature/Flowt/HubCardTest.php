<?php

use Carbon\CarbonImmutable;
use Flowt\Settings\Models\FlowtSettings;
use Flowt\Subscriptions\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;

require_once __DIR__.'/../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23T12:00:00Z')); // miércoles
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner);
    hubLogin($this, $this->owner);
});

function hubLogin($test, User $user): void
{
    Auth::forgetGuards();
    $test->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
}

function hubSpend(User $user, string $walletId, int $amount, array $attributes = []): void
{
    flowtPosted($user, 'expense', $amount, [$walletId => -$amount], $attributes);
}

function hubSubscription(User $user, string $name, string $start, array $attributes = []): Subscription
{
    return Subscription::query()->create([
        'user_id' => $user->id, 'name' => $name, 'total_amount_minor' => 1199, 'currency' => 'EUR', 'frequency' => 'monthly',
        'start_date' => $start, 'payment_day' => (int) substr($start, 8, 2), 'category' => 'musica', 'color' => '#8b5cf6', ...$attributes,
    ]);
}

it('sin datos: gasto cero, sin notas, botón Abrir y el aspecto de Flowt', function () {
    $this->getJson('/api/v1/flowt/hub-card')->assertOk()->assertExactJson(['data' => [
        'version' => 1,
        'look' => ['background' => ['#e6eaff'], 'ink' => '#0f131b', 'button' => '#4338ca', 'button_ink' => '#ffffff',
            'title_font' => 'plain', 'size' => 'normal', 'art' => '/hub/flowt.webp'],
        'label' => 'Gastado en diciembre', 'title' => '0,00 €', 'title_private' => true,
        'action' => ['label' => 'Abrir', 'path' => '/'],
    ]]);
});

it('separa los miles también con cuatro cifras y respeta la divisa base', function (string $currency, int $amount, string $title) {
    FlowtSettings::query()->create(['user_id' => $this->owner->id, 'base_currency' => $currency]);
    $wallet = flowtWallet($this->owner, ['name' => 'Base', 'currency' => $currency]);
    hubSpend($this->owner, $wallet->id, $amount, ['currency' => $currency]);
    if ($currency !== 'EUR') {
        hubSpend($this->owner, $this->wallet->id, 500); // otra divisa: no se mezcla
    }

    $this->getJson('/api/v1/flowt/hub-card')->assertOk()->assertJsonPath('data.title', $title);
})->with([
    ['EUR', 64210, '642,10 €'],
    ['EUR', 123450, '1.234,50 €'],
    ['USD', 100000005, '1.000.000,05 $'],
    ['GBP', 5, '0,05 £'],
]);

it('cuenta el gasto neto: lo compensado no suma', function () {
    hubSpend($this->owner, $this->wallet->id, 1000);
    $expense = flowtPosted($this->owner, 'expense', 1250, [$this->wallet->id => -1250]);
    $income = flowtPosted($this->owner, 'income', 500, [$this->wallet->id => 500]);
    $this->postJson('/api/v1/flowt/transactions/'.$expense->id.'/compensations', [
        'allocations' => [['transaction_id' => $income->id, 'amount_minor' => 500]],
    ])->assertOk();

    $this->getJson('/api/v1/flowt/hub-card')->assertOk()->assertJsonPath('data.title', '17,50 €');
});

it('usa el mes de la zona horaria del usuario', function (string $timezone, string $label, string $title) {
    UserPreference::query()->updateOrCreate(['user_id' => $this->owner->id], ['timezone' => $timezone]);
    $this->travelTo(CarbonImmutable::parse('2026-11-30T23:30:00Z'));
    hubSpend($this->owner, $this->wallet->id, 700, ['occurred_at' => '2026-11-15T12:00:00Z']);
    hubSpend($this->owner, $this->wallet->id, 300, ['occurred_at' => '2026-11-30T23:10:00Z']);
    hubLogin($this, $this->owner);

    $this->getJson('/api/v1/flowt/hub-card')->assertOk()->assertJsonPath('data.label', $label)->assertJsonPath('data.title', $title);
})->with([
    ['Europe/Madrid', 'Gastado en diciembre', '3,00 €'],
    ['America/New_York', 'Gastado en noviembre', '10,00 €'],
]);

it('anota el próximo cobro con su día', function (string $start, string $text) {
    hubSubscription($this->owner, 'Spotify', $start);

    $this->getJson('/api/v1/flowt/hub-card')->assertOk()->assertJsonPath('data.notes', [['text' => $text, 'private' => true]]);
})->with([
    'hoy' => ['2026-12-23', 'Hoy, Spotify: 11,99 €'],
    'mañana' => ['2026-12-24', 'Mañana, Spotify: 11,99 €'],
    'viernes' => ['2026-12-25', 'El viernes, Spotify: 11,99 €'],
    'séptimo día' => ['2026-12-30', 'El miércoles, Spotify: 11,99 €'],
]);

it('solo anota el más próximo, con mi parte, y nada más allá de 7 días', function () {
    hubSubscription($this->owner, 'Lejana', '2026-12-31');
    $this->getJson('/api/v1/flowt/hub-card')->assertOk()->assertJsonMissingPath('data.notes');
    hubSubscription($this->owner, 'Segunda', '2026-12-26');
    hubSubscription($this->owner, 'Primera', '2026-12-24', ['user_amount_minor' => 400]);

    $this->getJson('/api/v1/flowt/hub-card')->assertOk()->assertJsonPath('data.notes', [['text' => 'Mañana, Primera: 4,00 €', 'private' => true]]);
});

it('lleva a los correos cuando hay alguno por revisar', function (int $count, string $label) {
    foreach (range(1, $count) as $index) {
        mailRecord($this->owner, ['gmail_message_id' => 'hub-'.$index]);
    }
    mailRecord($this->owner, ['gmail_message_id' => 'hub-visto', 'status' => 'discarded']);

    $this->getJson('/api/v1/flowt/hub-card')->assertOk()->assertJsonPath('data.action', ['label' => $label, 'path' => '/correos']);
})->with([[1, 'Revisar 1 correo'], [3, 'Revisar 3 correos']]);

it('no enseña nada de otra cuenta', function () {
    $other = flowtUser();
    $wallet = flowtWallet($other);
    hubSpend($other, $wallet->id, 9999);
    hubSubscription($other, 'Ajena', '2026-12-23');
    mailRecord($other);

    $this->getJson('/api/v1/flowt/hub-card')->assertOk()->assertJsonPath('data.title', '0,00 €')
        ->assertJsonMissingPath('data.notes')->assertJsonPath('data.action.label', 'Abrir');
});

it('exige sesión y acceso a Flowt', function () {
    Auth::forgetGuards();
    $this->flushSession();
    $this->getJson('/api/v1/flowt/hub-card')->assertUnauthorized();
    hubLogin($this, userWithoutFlowt());
    $this->getJson('/api/v1/flowt/hub-card')->assertForbidden();
});

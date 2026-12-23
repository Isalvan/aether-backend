<?php

/*
 * Reglas de acceso contestadas por Alvaro (vault: 15 Comportamiento/Aether/Aether - Acceso.md).
 * Cada prueba lleva el código de su regla. No se borran ni se adaptan al código: si no cuadran, manda la regla.
 */

use Automation\Penalties\Models\Penalty;
use Carbon\CarbonImmutable;
use Database\Factories\ApplicationFactory;
use Database\Factories\UserFactory;
use Flowt\Mail\Models\BankEmail;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Platform\Applications\Models\Application;
use Platform\Identity\Models\User;
use Platform\Notifications\Models\Notification;
use Platform\Realtime\Actions\NotifyChange;
use Platform\Realtime\Events\ResourceChanged;
use Zenith\Compliance\Models\WeeklyCompliance;
use Zenith\Push\Actions\RestAlarms;
use Zenith\Push\Models\RestAlarm;

require_once __DIR__.'/../../Support/MailTesting.php';
require_once __DIR__.'/../Automation/Fixtures.php';

uses(RefreshDatabase::class);

function openApplication(string $key): Application
{
    return ApplicationFactory::new()->everyone()->create(['key' => $key, 'name' => ucfirst($key)]);
}

function accessLogin(User $user): void
{
    Auth::forgetGuards();
    test()->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
}

/** Lo mismo que hace el interruptor de la pestaña Personas del Hub. */
function hubTurnsOff(User $user, Application $application): void
{
    accessLogin(test()->hubAdmin);
    test()->deleteJson('/api/v1/admin/applications/'.$application->id.'/users/'.$user->id)->assertNoContent();
}

function hubTurnsOn(User $user, Application $application): void
{
    accessLogin(test()->hubAdmin);
    test()->putJson('/api/v1/admin/applications/'.$application->id.'/users/'.$user->id)->assertOk();
}

beforeEach(function () {
    $this->hubAdmin = UserFactory::new()->admin()->create();
    $this->brother = UserFactory::new()->create();
});

it('AETHER-ACCESO-1: una cuenta de Aether recién creada entra en cualquier app sin activar nada', function () {
    openApplication('flowt');
    openApplication('zenith');
    openApplication('percha');

    accessLogin($this->brother);
    $this->getJson('/api/v1/flowt/wallets')->assertOk();
    $this->getJson('/api/v1/zenith/routines')->assertOk();
    $apps = collect($this->getJson('/api/v1/applications')->assertOk()->json('data'));
    expect($apps->pluck('key')->all())->toBe(['flowt', 'percha', 'zenith'])
        ->and($apps->pluck('activated')->unique()->all())->toBe([true]);
});

it('AETHER-ACCESO-1: una app nueva del catálogo nace abierta a todas las cuentas', function () {
    accessLogin($this->hubAdmin);
    $this->postJson('/api/v1/admin/applications', ['key' => 'radar', 'name' => 'Radar', 'status' => 'active'])
        ->assertCreated()->assertJsonPath('application.availability', 'everyone');
    accessLogin($this->brother);
    $this->getJson('/api/v1/applications')->assertOk()->assertJsonPath('data.0.key', 'radar')->assertJsonPath('data.0.activated', true);
});

it('AETHER-ACCESO-1: tener acceso a una app que nunca has abierto no te pone avisos ni semanas falladas', function () {
    openApplication('zenith');
    $this->artisan('zenith:compliance:evaluate')->assertSuccessful();
    expect(WeeklyCompliance::query()->count())->toBe(0)->and(Notification::query()->count())->toBe(0);

    accessLogin($this->brother);
    $this->getJson('/api/v1/zenith/routines')->assertOk();
    $this->artisan('zenith:compliance:evaluate')->assertSuccessful();
    expect(WeeklyCompliance::query()->pluck('user_id')->unique()->all())->toBe([$this->brother->id]);
});

it('AETHER-ACCESO-2: al quitarle una app sus datos se guardan y los encuentra al volver', function () {
    $flowt = openApplication('flowt');
    accessLogin($this->brother);
    $this->postJson('/api/v1/flowt/wallets', ['name' => 'Vacaciones'])->assertCreated();

    hubTurnsOff($this->brother, $flowt);
    expect(Wallet::query()->where('user_id', $this->brother->id)->where('name', 'Vacaciones')->exists())->toBeTrue();

    hubTurnsOn($this->brother, $flowt);
    accessLogin($this->brother);
    expect(collect($this->getJson('/api/v1/flowt/wallets')->assertOk()->json('data'))->pluck('name')->all())->toContain('Vacaciones');
});

it('AETHER-ACCESO-3: quien la tiene abierta no puede hacer ni una petición más, tampoco con sus tokens', function () {
    $flowt = openApplication('flowt');
    openApplication('zenith');
    $token = mcpToken($this->brother);
    accessLogin($this->brother);
    $this->getJson('/api/v1/flowt/wallets')->assertOk();

    hubTurnsOff($this->brother, $flowt);

    accessLogin($this->brother);
    $this->getJson('/api/v1/flowt/wallets')->assertForbidden();
    $this->postJson('/api/v1/flowt/wallets', ['name' => 'No'])->assertForbidden();
    $this->postJson('/api/v1/applications/flowt/activation')->assertNotFound();
    $this->postJson('/api/v1/account/mcp-tokens', ['application' => 'flowt', 'name' => 'Otro'])->assertForbidden();
    // Solo pierde esa app: la sesión y las demás siguen.
    $this->getJson('/api/v1/zenith/routines')->assertOk();

    Auth::forgetGuards();
    $this->flushSession();
    $this->withHeaders(['Authorization' => 'Bearer '.$token])->getJson('/widget/flowt/summary')->assertForbidden();
});

it('AETHER-ACCESO-3: quitarle una app a uno no toca a los demás', function () {
    $flowt = openApplication('flowt');
    $other = UserFactory::new()->create();
    hubTurnsOff($this->brother, $flowt);
    accessLogin($other);
    $this->getJson('/api/v1/flowt/wallets')->assertOk();
});

it('AETHER-ACCESO-3: funciona aunque nunca hubiera entrado en la app', function () {
    $flowt = openApplication('flowt');
    hubTurnsOff($this->brother, $flowt);
    accessLogin($this->brother);
    $this->getJson('/api/v1/flowt/wallets')->assertForbidden();
});

it('AETHER-ACCESO-3: la pantalla abierta se entera al momento', function () {
    $flowt = openApplication('flowt');
    $sent = [];
    Event::listen(ResourceChanged::class, function (ResourceChanged $event) use (&$sent): void {
        $sent[] = [$event->broadcastOn()[0]->name, ...array_values($event->broadcastWith())];
    });
    hubTurnsOff($this->brother, $flowt);
    app(NotifyChange::class)->flush();
    hubTurnsOn($this->brother, $flowt);
    app(NotifyChange::class)->flush();
    $channel = 'private-users.'.$this->brother->id;
    expect($sent)->toBe([[$channel, 'flowt', 'access', 'revoked', []], [$channel, 'flowt', 'access', 'granted', []]]);
});

it('AETHER-ACCESO-4: la app que le han quitado no le aparece en el Hub', function () {
    $flowt = openApplication('flowt');
    openApplication('zenith');
    hubTurnsOff($this->brother, $flowt);
    accessLogin($this->brother);
    expect(collect($this->getJson('/api/v1/applications')->assertOk()->json('data'))->pluck('key')->all())->toBe(['zenith']);

    hubTurnsOn($this->brother, $flowt);
    accessLogin($this->brother);
    expect(collect($this->getJson('/api/v1/applications')->assertOk()->json('data'))->pluck('key')->all())->toBe(['flowt', 'zenith']);
});

it('AETHER-ACCESO-4: el Hub sabe qué apps tiene quitadas cada persona', function () {
    $flowt = openApplication('flowt');
    hubTurnsOff($this->brother, $flowt);
    $this->getJson('/api/v1/admin/users/'.$this->brother->id.'/applications')->assertOk()
        ->assertJsonPath('data.0.application.key', 'flowt')->assertJsonPath('data.0.available', false)
        ->assertJsonPath('data.0.blocked_at', fn (mixed $value): bool => is_string($value));
    hubTurnsOn($this->brother, $flowt);
    $this->getJson('/api/v1/admin/users/'.$this->brother->id.'/applications')->assertOk()
        ->assertJsonPath('data.0.available', true)->assertJsonPath('data.0.blocked_at', null);
});

it('AETHER-ACCESO-5: se dejan de leer los correos del banco y al volver se leen los de esos días', function () {
    $flowt = openApplication('flowt');
    [, $parser] = mailDoubles();
    $connection = mailConfigure($this->brother);
    flowtWallet($this->brother, ['wallet_type' => 'primary']);
    accessLogin($this->brother);
    $this->getJson('/api/v1/flowt/wallets')->assertOk();
    $lastRead = $connection->fresh()->last_read_at;

    hubTurnsOff($this->brother, $flowt);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->count())->toBe(0)->and($parser->calls)->toBe(0)
        ->and($connection->fresh()->last_read_at)->toEqual($lastRead)
        ->and($connection->fresh()->status)->toBe('active')->and($connection->fresh()->token)->not->toBeNull();

    hubTurnsOn($this->brother, $flowt);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('processed')->and(Transaction::query()->count())->toBe(1);
});

it('AETHER-ACCESO-5: las carteras de suscripciones dejan de ajustarse solas hasta que vuelve', function () {
    $flowt = openApplication('flowt');
    $this->travelTo('2026-03-10 12:00:00');
    accessLogin($this->brother);
    $this->postJson('/api/v1/flowt/subscriptions', ['name' => 'Servicio', 'total_amount_minor' => 1_000, 'frequency' => 'monthly', 'category' => 'otros'])->assertCreated();
    $subscription = Subscription::query()->sole();
    $this->patchJson('/api/v1/flowt/subscriptions/'.$subscription->id, ['cancel_effective_date' => '2026-03-20'])->assertOk();
    $allocated = fn (): ?int => Wallet::query()->where('user_id', $this->brother->id)->where('wallet_type', 'subscriptions')->sole()->fixed_allocation_minor;

    hubTurnsOff($this->brother, $flowt);
    $this->travelTo('2026-03-21 12:00:00');
    $this->artisan('flowt:subscriptions:sync')->assertSuccessful();
    expect($allocated())->toBe(1_000);

    hubTurnsOn($this->brother, $flowt);
    $this->artisan('flowt:subscriptions:sync')->assertSuccessful();
    expect($allocated())->toBe(0);
});

it('AETHER-ACCESO-5: Zenith deja de evaluar semanas y de avisar del fin del descanso', function () {
    $zenith = openApplication('zenith');
    accessLogin($this->brother);
    $this->getJson('/api/v1/zenith/routines')->assertOk();
    app(RestAlarms::class)->schedule($this->brother->id, CarbonImmutable::now(), 'Sentadilla', 60);

    hubTurnsOff($this->brother, $zenith);
    $this->artisan('zenith:compliance:evaluate')->assertSuccessful();
    expect(WeeklyCompliance::query()->count())->toBe(0)
        ->and(app(RestAlarms::class)->sendDue(CarbonImmutable::now()->addMinute()))->toBe(0)
        ->and(RestAlarm::query()->count())->toBe(0);
});

it('AETHER-ACCESO-5: sin Flowt o sin Zenith no se ponen multas, ni se cobran al volver', function (string $key) {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    $apps = ['flowt' => openApplication('flowt'), 'zenith' => openApplication('zenith')];
    automationRule($this->brother);

    hubTurnsOff($this->brother, $apps[$key]);
    automationShortfall($this->brother, 1);
    automationDrain();
    expect(Transaction::query()->count())->toBe(0);

    hubTurnsOn($this->brother, $apps[$key]);
    automationShortfall($this->brother, 1);
    automationDrain();
    expect(Transaction::query()->count())->toBe(0)->and(Penalty::query()->sole()->status)->toBe(Penalty::SKIPPED);
    // Desde que vuelve, las faltas nuevas sí cuentan.
    automationShortfall($this->brother, 2, 1);
    automationDrain();
    expect(Transaction::query()->where('status', 'posted')->count())->toBe(1);
})->with(['flowt', 'zenith']);

it('AETHER-ACCESO-3: las apps con servidor propio pueden preguntar si alguien sigue teniendo acceso', function () {
    $percha = openApplication('percha');
    $url = '/api/v1/applications/percha/access/'.$this->brother->id;
    Auth::forgetGuards();
    $this->getJson($url)->assertOk()->assertExactJson(['access' => true]);

    hubTurnsOff($this->brother, $percha);
    Auth::forgetGuards();
    $this->flushSession();
    $this->getJson($url)->assertOk()->assertExactJson(['access' => false]);

    hubTurnsOn($this->brother, $percha);
    $this->brother->update(['status' => 'disabled']);
    Auth::forgetGuards();
    $this->flushSession();
    $this->getJson($url)->assertOk()->assertExactJson(['access' => false]);
    // Una cuenta o una app que no existen responden igual que sin acceso.
    $this->getJson('/api/v1/applications/percha/access/'.Str::uuid7())->assertOk()->assertExactJson(['access' => false]);
    $this->getJson('/api/v1/applications/otra/access/'.$this->brother->id)->assertOk()->assertExactJson(['access' => false]);
    $this->getJson('/api/v1/applications/percha/access/1')->assertNotFound();
});

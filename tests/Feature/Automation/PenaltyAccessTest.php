<?php

use Automation\Penalties\Consumers\FlowtPenaltyResultsConsumer;
use Automation\Penalties\Consumers\ZenithComplianceConsumer;
use Automation\Penalties\Models\Penalty;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Flowt\Penalties\Consumers\PenaltiesConsumer;
use Flowt\Penalties\Models\PenaltyTransaction;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Events\Models\OutboxMessage;
use Platform\Notifications\Models\Notification;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    $this->user = UserFactory::new()->admin()->create();
    $this->other = UserFactory::new()->create();
    $this->rule = automationRule($this->user);
    $this->otherRule = automationRule($this->other);
});

it('solo muestra las multas propias aunque el administrador indique otra cuenta', function () {
    automationShortfall($this->user, 2);
    automationShortfall($this->other, 1);
    automationDrain();
    $otherPenalty = Penalty::query()->where('user_id', $this->other->id)->sole();
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
    $this->getJson('/api/v1/automation/penalties?user_id='.$this->other->id.'&per_page=1')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.unit', 2)->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.per_page', 1)->assertJsonMissing(['id' => $otherPenalty->id]);
    $this->getJson('/api/v1/automation/penalties?page=2&per_page=1')->assertOk()->assertJsonPath('data.0.unit', 1);
    $this->getJson('/api/v1/automation/penalty-rule?user_id='.$this->other->id)->assertOk()
        ->assertJsonPath('data.source_wallet_id', $this->rule->source_wallet_id);
});

it('rechaza una paginación inválida', function (string $query) {
    $this->actingAs($this->user, 'web')->withSession(['session_version' => $this->user->session_version]);
    $this->getJson('/api/v1/automation/penalties?'.$query)->assertUnprocessable();
})->with(['per_page=0', 'per_page=101', 'per_page[]=2', 'per_page=texto', 'page=0', 'page=-1']);

it('el cumplimiento de una cuenta no crea ni modifica multas de la otra', function () {
    automationShortfall($this->other, 2);
    automationDrain();
    $otherBefore = Penalty::query()->where('user_id', $this->other->id)->orderBy('unit')->get()
        ->map(fn (Penalty $penalty): array => $penalty->fresh()->getAttributes())->all();
    automationShortfall($this->user, 1);
    automationShortfall($this->user, 0, 1);
    automationDrain();
    expect(Penalty::query()->where('user_id', $this->other->id)->orderBy('unit')->get()->map(fn (Penalty $penalty): array => $penalty->getAttributes())->all())
        ->toEqual($otherBefore)
        ->and(Transaction::query()->where('user_id', $this->other->id)->where('status', 'posted')->count())->toBe(2)
        ->and(Notification::query()->where('user_id', $this->other->id)->where('type', 'automation.penalty.refunded')->count())->toBe(0);
});

it('Flowt rechaza carteras ajenas sin mover dinero aunque la cuenta sea administradora', function () {
    $command = ['penalty_id' => (string) Str::uuid7(), 'week_start' => '2026-10-12', 'unit' => 1,
        'amount_minor' => 1000, 'currency' => 'EUR', 'source_wallet_id' => $this->otherRule->source_wallet_id,
        'target_wallet_id' => $this->rule->target_wallet_id];
    app(PenaltiesConsumer::class)->handle(automationEnvelope('automation.penalty.requested', $this->user->id, $command));
    expect(Transaction::query()->count())->toBe(0)->and(PenaltyTransaction::query()->sole()->status)->toBe('rejected')
        ->and(OutboxMessage::query()->where('event_name', 'flowt.penalty.rejected')->count())->toBe(1);
});

it('otra cuenta no puede anular una multa ajena cambiando el usuario del comando', function () {
    automationShortfall($this->other, 1);
    automationDrain();
    $penalty = Penalty::query()->sole();
    $envelope = automationEnvelope('automation.penalty.refund_requested', $this->user->id, ['penalty_id' => $penalty->id]);
    expect(fn () => app(PenaltiesConsumer::class)->handle($envelope))->toThrow(InvalidArgumentException::class);
    expect(Transaction::query()->sole()->status)->toBe('posted')->and($penalty->fresh()->status)->toBe(Penalty::POSTED);
});

it('ignora una respuesta que identifica una multa de otra cuenta', function () {
    automationShortfall($this->other, 1);
    $penalty = Penalty::query()->sole();
    $before = $penalty->fresh()->getAttributes();
    $envelope = automationEnvelope('flowt.penalty.posted', $this->user->id, ['penalty_id' => $penalty->id, 'transaction_id' => (string) Str::uuid7()]);
    app(FlowtPenaltyResultsConsumer::class)->handle($envelope);
    expect($penalty->fresh()->getAttributes())->toEqual($before)->and(Notification::query()->count())->toBe(0);
});

it('rechaza sobres con un usuario distinto del payload antes de aplicar efectos', function () {
    $envelope = automationEnvelope('zenith.compliance.shortfall_declared', $this->user->id,
        ['user_id' => $this->other->id, 'week_start' => '2026-10-12', 'shortfall' => 1, 'previous_shortfall' => 0]);
    expect(fn () => app(ZenithComplianceConsumer::class)->handle($envelope))->toThrow(InvalidArgumentException::class);
    expect(Penalty::query()->count())->toBe(0);
});

it('ignora eventos ajenos a las suscripciones y rechaza semanas que no empiezan en lunes', function () {
    app(ZenithComplianceConsumer::class)->handle(automationEnvelope('tests.ignored', $this->user->id, []));
    app(PenaltiesConsumer::class)->handle(automationEnvelope('tests.ignored', $this->user->id, []));
    app(FlowtPenaltyResultsConsumer::class)->handle(automationEnvelope('tests.ignored', $this->user->id, []));
    expect(fn () => automationShortfall($this->user, 1, week: '2026-10-13'))->toThrow(InvalidArgumentException::class);
    expect(Penalty::query()->count())->toBe(0)->and(Transaction::query()->count())->toBe(0);
});

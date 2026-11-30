<?php

use Automation\Penalties\Actions\ImportPenaltyHistory;
use Automation\Penalties\Models\Penalty;
use Automation\Penalties\Models\PenaltyRule;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Flowt\Transactions\Actions\PostTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Events\Models\OutboxMessage;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-14T12:00:00Z'));
    $this->user = UserFactory::new()->create();
});

/** @param list<array<string, mixed>> $days */
function penaltyHistoryFile(array $days): string
{
    $file = tempnam(sys_get_temp_dir(), 'zenith-export-');
    file_put_contents($file, json_encode(['format' => 'zenith-firestore-export', 'version' => 1, 'owner_uid' => 'uid',
        'exported_at' => '2026-10-14T00:00:00.000Z', 'collections' => ['penalty_days' => $days]]));

    return $file;
}

it('agrupa los días multados por semana y no vuelve a cobrarlos', function () {
    automationRule($this->user);
    $days = [
        ['id' => '2026-10-12', 'date' => '2026-10-12', 'status' => 'MULTADO', 'amount' => 10],
        ['id' => '2026-10-13', 'date' => '2026-10-13', 'status' => 'MULTADO', 'amount' => 12.5],
        ['id' => '2026-10-14', 'date' => '2026-10-14', 'status' => 'PROTEGIDO', 'amount' => 10],
        ['id' => '2026-10-05', 'date' => '2026-10-05', 'status' => 'COMPLETADO'],
        ['id' => '2026-10-07', 'date' => '2026-10-07', 'status' => 'MULTADO', 'amount' => '10,00'],
    ];
    $this->artisan('automation:penalties:import-history', ['file' => penaltyHistoryFile($days), '--user' => $this->user->email])
        ->expectsOutput('Semanas: 2. Multas importadas: 3. Ya existentes: 0. Documentos ignorados: 0.')->assertSuccessful();
    $imported = Penalty::query()->orderBy('week_start')->orderBy('unit')->get();
    expect($imported->pluck('status')->unique()->all())->toBe([Penalty::IMPORTED])
        ->and($imported->map(fn (Penalty $penalty) => [$penalty->week_start->toDateString(), $penalty->unit, $penalty->amount_minor])->all())
        ->toBe([['2026-10-05', 1, 1000], ['2026-10-12', 1, 1000], ['2026-10-12', 2, 1250]]);

    // El backend declara tres unidades: solo cobra la que el worker no cobró.
    automationShortfall($this->user, 3);
    expect(Penalty::query()->where('status', Penalty::REQUESTED)->pluck('unit')->all())->toBe([3])
        ->and(OutboxMessage::query()->where('event_name', 'automation.penalty.requested')->count())->toBe(1);

    // Una resolución posterior nunca pide reembolsar una multa importada.
    automationShortfall($this->user, 0, 3);
    expect(Penalty::query()->where('status', Penalty::IMPORTED)->count())->toBe(3)
        ->and(OutboxMessage::query()->where('event_name', 'automation.penalty.refund_requested')->count())->toBe(1);
});

it('es repetible, admite simulación e ignora documentos no válidos', function () {
    $days = [
        ['date' => '2026-10-12', 'status' => 'MULTADO', 'amount' => 10],
        ['date' => '2026-02-30', 'status' => 'MULTADO', 'amount' => 10],
        ['date' => '2026-10-13', 'status' => 'MULTADO', 'amount' => -5],
        ['date' => '2026-10-13', 'status' => 'MULTADO', 'amount' => 2000],
        ['date' => '2026-10-13', 'status' => 'DESCONOCIDO'],
        'texto',
    ];
    $import = app(ImportPenaltyHistory::class);
    expect($import->execute($this->user->id, $days, true))->toBe(['weeks' => 1, 'imported' => 1, 'existing' => 0, 'ignored' => 5])
        ->and(Penalty::query()->count())->toBe(0)
        ->and($import->execute($this->user->id, $days))->toMatchArray(['imported' => 1, 'existing' => 0])
        ->and($import->execute($this->user->id, $days))->toMatchArray(['imported' => 0, 'existing' => 1])
        ->and(Penalty::query()->count())->toBe(1);
});

it('rechaza ficheros sin la colección y cuentas inexistentes', function () {
    $file = tempnam(sys_get_temp_dir(), 'zenith-export-');
    file_put_contents($file, json_encode(['format' => 'flowt-firestore-export', 'version' => 1, 'collections' => ['penalty_days' => []]]));
    $this->artisan('automation:penalties:import-history', ['file' => $file, '--user' => $this->user->id])->assertExitCode(2);
    $this->artisan('automation:penalties:import-history', ['file' => penaltyHistoryFile([]), '--user' => 'nadie@example.test'])->assertFailed();
    $this->artisan('automation:penalties:import-history', ['file' => penaltyHistoryFile([])])->assertExitCode(2);
});

it('activa la regla con las huchas e importe de la última multa importada del worker', function () {
    $source = flowtWallet($this->user, ['name' => 'Gasto']);
    $target = flowtWallet($this->user, ['name' => 'Ahorro']);
    app(PostTransaction::class)->execute($this->user->id, ['kind' => 'transfer', 'concept' => 'Multa ZenithFit: Entrenamiento no realizado (2026-10-07)',
        'amount_minor' => 1500, 'occurred_at' => '2026-10-08T02:00:00Z', 'entries' => [
            ['wallet_id' => $source->id, 'amount_minor' => -1500], ['wallet_id' => $target->id, 'amount_minor' => 1500],
        ]], 'migration', true);
    $file = penaltyHistoryFile([['id' => '2026-10-07', 'date' => '2026-10-07', 'status' => 'MULTADO', 'amount' => 15]]);
    $this->artisan('automation:penalties:import-history', ['file' => $file, '--user' => $this->user->email, '--activate' => true, '--dry-run' => true])->assertSuccessful();
    expect(PenaltyRule::forUser($this->user->id)->enabled)->toBeFalse();
    $this->artisan('automation:penalties:import-history', ['file' => $file, '--user' => $this->user->email, '--activate' => true])
        ->expectsOutput('Regla activada: 15,00 EUR de '.$source->id.' a '.$target->id.'.')->assertSuccessful();
    $rule = PenaltyRule::forUser($this->user->id);
    expect($rule->enabled)->toBeTrue()->and($rule->amount_minor)->toBe(1500)
        ->and($rule->source_wallet_id)->toBe($source->id)->and($rule->target_wallet_id)->toBe($target->id)
        ->and($rule->activation_week_start->toDateString())->toBe('2026-10-12');
});

it('no activa nada si no hay multas del worker importadas', function () {
    $file = penaltyHistoryFile([]);
    $this->artisan('automation:penalties:import-history', ['file' => $file, '--user' => $this->user->email, '--activate' => true])->assertFailed();
    expect(PenaltyRule::forUser($this->user->id)->enabled)->toBeFalse();
});

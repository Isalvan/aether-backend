<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Platform\Audit\Models\AuditEntry;
use Zenith\Achievements\Catalog;
use Zenith\Achievements\Models\Achievement;
use Zenith\Exercises\Models\Exercise;
use Zenith\Workouts\Actions\DeleteWorkout;

require_once __DIR__.'/PlanFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00.123456Z'));
});

/** @return array<string, mixed> */
function benchDocument(string $startedAt, float $weight, int $reps = 1, string $type = 'R'): array
{
    $end = CarbonImmutable::parse($startedAt)->addHour()->toISOString();

    return [...workoutDocument(null, [['set_type' => $type, 'set_kind' => 'normal', 'weight_kg' => $weight, 'reps' => $reps]]), 'started_at' => $startedAt, 'completed_at' => $end];
}

it('devuelve los 33 logros de la aplicación sin progreso y sin guardar niveles', function () {
    loginZenith($this, zenithUser());
    $audits = AuditEntry::query()->count();
    $response = $this->getJson('/api/v1/zenith/achievements')->assertOk()->assertJsonCount(33, 'data')
        ->assertJsonPath('meta.summary', ['unlocked' => 0, 'total' => 33, 'levels' => 0, 'max_levels' => 132])
        ->assertJsonPath('meta.tree.unlocked', 0)->assertJsonCount(10, 'meta.tree.nodes')->assertJsonCount(4, 'meta.levels')->assertJsonCount(6, 'meta.families');
    foreach ($response->json('data') as $index => $item) {
        $definition = Catalog::achievements()[$index];
        expect($item['code'])->toBe($definition['id'])->and($item['name'])->toBe($definition['name'])->and($item['family'])->toBe($definition['family'])
            ->and($item['thresholds'])->toEqual($definition['thresholds'])->and($item['value'])->toEqual(0)->and($item['level'])->toBe(0)
            ->and($item['max_level'])->toBe(4)->and($item['level_dates'])->toBe([])->and($item['unlocked'])->toBe([]);
    }
    expect(collect($response->json('data'))->firstWhere('code', 'trono_de_banca')['next_threshold'])->toBe(70)
        ->and(Achievement::query()->count())->toBe(0)->and(AuditEntry::query()->count())->toBe($audits);
});

it('lee el historial de la API con las reglas de la aplicación', function () {
    $user = zenithUser();
    // Calentamiento de 1000 kg ignorado; el dropset suma sus drops al volumen.
    fixtureWorkout($user, [...workoutDocument(null, [
        ['set_type' => 'W', 'set_kind' => 'normal', 'weight_kg' => 1000, 'reps' => 1],
        ['set_type' => 'F', 'set_kind' => 'dropset', 'weight_kg' => 80, 'reps' => 2, 'drops' => [['weight_kg' => 60, 'reps' => 4], ['weight_kg' => 40, 'reps' => 6]]],
        ['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 70, 'reps' => null],
    ]), 'started_at' => '2026-10-10T05:00:00Z', 'completed_at' => '2026-10-10T06:00:00Z']);
    loginZenith($this, $user);
    $this->postJson('/api/v1/zenith/workouts/cardio', ['activity_type' => 'running', 'started_at' => '2026-10-12T14:00:00Z', 'duration_seconds' => 1800,
        'distance_meters' => 5200, 'calories' => 350, 'average_heart_rate' => 150, 'steps' => 6000])->assertCreated();
    foreach (['2026-10-06', '2026-10-07', '2026-10-08', '2026-10-09', '2026-10-10', '2026-10-11', '2026-10-12'] as $day) {
        $this->putJson('/api/v1/zenith/body-weight/'.$day, ['weight_kg' => 80])->assertSuccessful();
    }
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('code');
    expect($data['disciplina_de_acero']['value'])->toBe(2)
        ->and($data['trono_de_banca']['value'])->toBe(80)->and($data['trono_de_banca']['level'])->toBe(1)->and($data['trono_de_banca']['level_dates'])->toBe(['2026-10-10'])
        ->and($data['leviatan_del_volumen']['value'])->toBe(160 + 240 + 240)
        ->and($data['vacio_muscular']['value'])->toBe(1)->and($data['vacio_muscular']['progress_label'])->toBe('Profundidad máxima')
        ->and($data['al_limite_del_fallo']['value'])->toBe(1)
        // 07:00 en Madrid y sábado
        ->and($data['madrugon_espartano']['value'])->toBe(1)->and($data['guerrero_del_fin_de_semana']['value'])->toBe(1)
        ->and($data['devorador_de_asfalto']['value'])->toEqual(5.2)->and($data['devorador_de_asfalto']['level'])->toBe(1)
        ->and($data['resistencia_zenith']['value'])->toBe(30)->and($data['zona_aerobica_prolongada']['value'])->toBe(30)
        ->and($data['bascula_implacable']['value'])->toBe(7)->and($data['bascula_implacable']['level'])->toBe(1)
        ->and($data['fuerza_relativa_titan']['value'])->toEqual(1)->and($data['fuerza_relativa_titan']['progress_label'])->toBe('Banca');
});

it('cuenta las semanas del plan con la versión vigente, los justificantes y la semana en curso fuera', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-18T12:00:00Z'));
    $user = zenithUser();
    fixtureTrainingPlan($user, [2], '2026-09-01');
    foreach (['2026-09-14', '2026-09-21', '2026-09-28', '2026-10-05', '2026-10-12'] as $date) {
        fixtureWorkout($user, benchDocument($date.'T10:00:00Z', 40));
        if ($date !== '2026-09-28') {
            $next = CarbonImmutable::parse($date)->addDay()->toDateString();
            fixtureWorkout($user, benchDocument($next.'T10:00:00Z', 40));
        }
    }
    loginZenith($this, $user);
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('code');
    expect($data['fuego_semanal']['value'])->toBe(2)->and($data['arquitecto_del_habito']['value'])->toBe(3)->and($data['escudo_tactico']['value'])->toBe(0);
    // Un justificante cubre el día que faltó y la racha llega a 4 semanas.
    $this->putJson('/api/v1/zenith/streak-protections/2026-10-04', ['reason' => 'sick'])->assertCreated();
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('code');
    expect($data['fuego_semanal']['value'])->toBe(4)->and($data['fuego_semanal']['level'])->toBe(1)->and($data['fuego_semanal']['level_dates'])->toBe(['2026-10-11'])
        ->and($data['escudo_tactico']['value'])->toBe(1);
});

it('guarda los niveles alcanzados una sola vez y los conserva si el progreso baja', function () {
    $user = zenithUser();
    $workouts = [fixtureWorkout($user, benchDocument('2026-10-05T10:00:00Z', 95)), fixtureWorkout($user, benchDocument('2026-10-12T10:00:00Z', 130))];
    loginZenith($this, $user);
    $audits = AuditEntry::query()->count();
    $this->getJson('/api/v1/zenith/achievements')->assertOk();
    expect(Achievement::query()->count())->toBe(0);
    $response = $this->postJson('/api/v1/zenith/achievements/sync')->assertOk()->assertJsonCount(6, 'meta.newly_unlocked')->assertJsonPath('meta.summary.unlocked', 2);
    expect($response->json('meta.newly_unlocked'))->toBe([
        ['code' => 'trono_de_banca', 'level' => 1, 'threshold' => 70, 'reached_on' => '2026-10-05'],
        ['code' => 'trono_de_banca', 'level' => 2, 'threshold' => 90, 'reached_on' => '2026-10-05'],
        ['code' => 'trono_de_banca', 'level' => 3, 'threshold' => 110, 'reached_on' => '2026-10-12'],
        ['code' => 'trono_de_banca', 'level' => 4, 'threshold' => 130, 'reached_on' => '2026-10-12'],
        // 1RM de 95 a 130 kg: +36,8 %
        ['code' => 'progresion_exponencial', 'level' => 1, 'threshold' => 15, 'reached_on' => '2026-10-12'],
        ['code' => 'progresion_exponencial', 'level' => 2, 'threshold' => 30, 'reached_on' => '2026-10-12'],
    ]);
    $bench = collect($response->json('data'))->keyBy('code')['trono_de_banca'];
    expect($bench['level'])->toBe(4)->and($bench['next_threshold'])->toBeNull()->and($bench['ratio'])->toBe(1)->and($bench['unlocked'])->toHaveCount(4);
    foreach ($bench['unlocked'] as $index => $grant) {
        expect($grant['level'])->toBe($index + 1)->and($grant['achieved_at'])->toBe('2026-10-13T12:00:00.000000Z');
    }
    $saved = Achievement::query()->orderBy('id')->get()->map->getAttributes()->all();
    $this->travelTo(CarbonImmutable::parse('2026-10-13T14:00:00Z'));
    $second = $this->postJson('/api/v1/zenith/achievements/sync')->assertOk()->assertJsonCount(0, 'meta.newly_unlocked');
    expect($second->json('data'))->toEqual($response->json('data'))->and(Achievement::query()->orderBy('id')->get()->map->getAttributes()->all())->toEqual($saved)
        ->and(AuditEntry::query()->count())->toBe($audits);
    foreach ($workouts as $workout) {
        app(DeleteWorkout::class)->execute($user, $workout->id);
    }
    $decreased = $this->postJson('/api/v1/zenith/achievements/sync')->assertOk()->assertJsonCount(0, 'meta.newly_unlocked');
    $bench = collect($decreased->json('data'))->keyBy('code')['trono_de_banca'];
    expect($bench['value'])->toBe(0)->and($bench['level'])->toBe(0)->and($bench['unlocked'])->toHaveCount(4)
        ->and(Achievement::query()->orderBy('id')->get()->map->getAttributes()->all())->toEqual($saved);
});

it('ignora los niveles guardados de logros que ya no están en el catálogo', function () {
    $user = zenithUser();
    $old = new Achievement;
    $old->user_id = $user->id;
    $old->achievement_code = 'iron_baptism';
    $old->level = 1;
    $old->context = ['tier' => 1];
    $old->achieved_at = now();
    $old->save();
    loginZenith($this, $user);
    $codes = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->pluck('code');
    expect($codes)->not->toContain('iron_baptism')->and($codes)->toHaveCount(33);
});

it('mantiene acotadas las consultas de logros al crecer sesiones y ejercicios', function () {
    $user = zenithUser();
    fixtureTrainingPlan($user, [4]);
    fixtureWorkout($user);
    loginZenith($this, $user);
    $counts = [];
    DB::enableQueryLog();
    try {
        foreach ([false, true] as $large) {
            if ($large) {
                $body = workoutDocument();
                $body['exercises'] = array_fill(0, 10, $body['exercises'][0]);
                $body['exercises'][] = ['exercise_id' => Exercise::query()->where('system_key', 'squat')->sole()->id, 'sets' => [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 100, 'reps' => 5]]];
                fixtureWorkout($user, $body);
                fixtureWorkout($user, $body);
            }
            DB::flushQueryLog();
            $this->getJson('/api/v1/zenith/achievements')->assertOk();
            $counts[] = count(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'zenith_')));
        }
        expect($counts[0])->toBe($counts[1])->and($counts[1])->toBeLessThanOrEqual(20);
    } finally {
        DB::disableQueryLog();
    }
});

it('usa el local_date guardado de cada sesión y lo conserva al cambiar la zona horaria', function () {
    $losAngeles = zenithUser();
    $preference = UserPreference::query()->create(['user_id' => $losAngeles->id, 'timezone' => 'America/Los_Angeles', 'locale' => 'es-ES', 'theme' => 'system']);
    // Viernes 22:00 en Los Ángeles (sábado 07:00 en Madrid): no debe contar como fin de semana.
    fixtureWorkout($losAngeles, benchDocument('2026-10-10T05:00:00Z', 80));
    loginZenith($this, $losAngeles);
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('code');
    expect($data['guerrero_del_fin_de_semana']['value'])->toBe(0)
        ->and($data['trono_de_banca']['level_dates'])->toBe(['2026-10-09']);

    // Cambiar la zona horaria después no altera el día local ya guardado en la sesión.
    $preference->update(['timezone' => 'Europe/Madrid']);
    $afterTimezoneChange = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('code');
    expect($afterTimezoneChange['guerrero_del_fin_de_semana']['value'])->toBe(0)
        ->and($afterTimezoneChange['trono_de_banca']['level_dates'])->toBe(['2026-10-09']);
});

it('calcula el día actual y el cierre de semana en la zona horaria de la cuenta', function () {
    // En Auckland ya es lunes 2026-10-12 01:30 mientras en Madrid aún es domingo 2026-10-11 14:30.
    $this->travelTo(CarbonImmutable::parse('2026-10-11T12:30:00Z'));
    $auckland = zenithUser();
    UserPreference::query()->create(['user_id' => $auckland->id, 'timezone' => 'Pacific/Auckland', 'locale' => 'es-ES', 'theme' => 'system']);
    fixtureTrainingPlan($auckland, [1], '2026-10-05');
    fixtureWorkout($auckland, benchDocument('2026-10-07T02:00:00Z', 40));
    // Lunes 2026-10-12 00:15 en Auckland (domingo en Madrid): cuenta en la semana nueva, no en fin de semana.
    fixtureWorkout($auckland, benchDocument('2026-10-11T11:15:00Z', 40));
    loginZenith($this, $auckland);
    $aucklandData = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('code');
    expect($aucklandData['disciplina_de_acero']['value'])->toBe(2)
        ->and($aucklandData['guerrero_del_fin_de_semana']['value'])->toBe(0)
        ->and($aucklandData['semana_de_acero']['value'])->toBe(40)
        ->and($aucklandData['fuego_semanal']['value'])->toBe(1)
        ->and($aucklandData['arquitecto_del_habito']['value'])->toBe(1);
});

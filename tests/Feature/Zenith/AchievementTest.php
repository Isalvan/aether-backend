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

it('devuelve los 33 logros de la app sin progreso y sin guardar niveles', function () {
    loginZenith($this, zenithUser());
    $audits = AuditEntry::query()->count();
    $response = $this->getJson('/api/v1/zenith/achievements')->assertOk()->assertJsonCount(33, 'data')
        ->assertJsonPath('meta.summary', ['unlocked' => 0, 'total' => 33, 'levels' => 0, 'max_levels' => 132])
        ->assertJsonPath('meta.tree.unlocked', 0)->assertJsonCount(10, 'meta.tree.nodes')->assertJsonCount(4, 'meta.levels')->assertJsonCount(6, 'meta.families');
    foreach ($response->json('data') as $index => $item) {
        $definition = Catalog::achievements()[$index];
        expect($item['code'])->toBe($definition['id'])->and($item['name'])->toBe($definition['name'])->and($item['family'])->toBe($definition['family'])
            ->and($item['thresholds'])->toEqual($definition['thresholds'])->and($item['level'])->toBe(0)
            ->and($item['max_level'])->toBe(4)->and($item['level_dates'])->toBe([])->and($item['unlocked'])->toBe([])->and($item['level_labels'])->toHaveCount(4);
    }
    expect(collect($response->json('data'))->firstWhere('code', 'bench')['next_threshold'])->toBe(20)
        ->and(Achievement::query()->count())->toBe(0)->and(AuditEntry::query()->count())->toBe($audits);
});

it('lee el historial de la API con las reglas de la app', function () {
    $user = zenithUser();
    // Calentamiento ignorado en las marcas pero no en el tonelaje; la descendente suma sus bajadas.
    fixtureWorkout($user, [...workoutDocument(null, [
        ['set_type' => 'W', 'set_kind' => 'normal', 'weight_kg' => 20, 'reps' => 10],
        ['set_type' => 'F', 'set_kind' => 'dropset', 'weight_kg' => 80, 'reps' => 2, 'rpe' => 9, 'drops' => [['weight_kg' => 60, 'reps' => 4], ['weight_kg' => 40, 'reps' => 6]]],
        ['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 70, 'reps' => null],
    ]), 'started_at' => '2026-10-10T05:00:00Z', 'completed_at' => '2026-10-10T05:40:00Z']);
    loginZenith($this, $user);
    $this->postJson('/api/v1/zenith/workouts/cardio', ['activity_type' => 'running', 'started_at' => '2026-10-12T14:00:00Z', 'duration_seconds' => 1800,
        'distance_meters' => 5200, 'calories' => 350, 'average_heart_rate' => 150, 'steps' => 6000])->assertCreated();
    foreach (['2026-10-06', '2026-10-07', '2026-10-08', '2026-10-09', '2026-10-10', '2026-10-11', '2026-10-12'] as $day) {
        $this->putJson('/api/v1/zenith/body-weight/'.$day, ['weight_kg' => 80])->assertSuccessful();
    }
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('code');
    expect($data['discipline']['value'])->toBe(2)->and($data['discipline']['progress_label'])->toBe('2 sesiones')
        ->and($data['bench']['value'])->toBe(80)->and($data['bench']['level'])->toBe(3)->and($data['bench']['level_dates'])->toBe([null, null, null])
        ->and($data['leviathan']['value'])->toBe(200 + 160 + 240 + 240)
        ->and($data['forge']['value'])->toBe(1)
        // 07:00 en Madrid, sábado y 40 minutos con una serie efectiva
        ->and($data['dawn']['value'])->toBe(1)->and($data['weekend']['value'])->toBe(1)->and($data['lightning']['value'])->toBe(1)
        ->and($data['effort']['value'])->toBe(1)
        ->and($data['asphalt']['value'])->toEqual(5.2)->and($data['asphalt']['level'])->toBe(3)
        ->and($data['endurance']['value'])->toBe(30)->and($data['aerobic']['value'])->toBe(30)->and($data['cadence']['value'])->toBe(6000)
        ->and($data['scale']['value'])->toBe(7)->and($data['scale']['level'])->toBe(1)
        // Banca 80 kg con 80 kg de peso corporal: 1× llega al nivel IV de la fuerza relativa.
        ->and($data['relative']['level'])->toBe(4)->and($data['relative']['progress_label'])->toBe('Sentadilla 0× · Banca 1× · Peso muerto 0×');
});

it('cuenta las semanas del plan, las protecciones y la semana en curso', function () {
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
    // Meta semanal sin días en el perfil: 4. Ninguna semana la cumple; el plan pide 2 y se cumple 4 veces.
    expect($data['fire']['value'])->toBe(0)->and($data['architect']['value'])->toBe(4)->and($data['shield']['value'])->toBe(0);
    $this->putJson('/api/v1/zenith/settings', ['available_days' => [1, 2]])->assertOk();
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('code');
    expect($data['fire']['value'])->toBe(2);
    // Una protección en un día del plan (domingo 2026-10-04 es el día 0 de la API) cubre la semana que faltó: cinco seguidas.
    $this->putJson('/api/v1/zenith/streak-protections/2026-10-04', ['reason' => 'sick'])->assertCreated();
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('code');
    expect($data['fire']['value'])->toBe(5)->and($data['fire']['level'])->toBe(2)->and($data['shield']['value'])->toBe(1);
});

it('guarda los niveles alcanzados una sola vez y los conserva si el progreso baja', function () {
    $user = zenithUser();
    $workouts = [fixtureWorkout($user, benchDocument('2026-10-05T10:00:00Z', 50)), fixtureWorkout($user, benchDocument('2026-10-12T10:00:00Z', 90))];
    loginZenith($this, $user);
    $audits = AuditEntry::query()->count();
    $this->getJson('/api/v1/zenith/achievements')->assertOk();
    expect(Achievement::query()->count())->toBe(0);
    $response = $this->postJson('/api/v1/zenith/achievements/sync')->assertOk();
    $newly = collect($response->json('meta.newly_unlocked'));
    expect($newly->where('code', 'bench')->pluck('level')->all())->toBe([1, 2, 3, 4])
        ->and($newly->firstWhere('code', 'bench')['threshold'])->toBe(20)
        // 1RM de 51,4 a 92,6 kg: +80,2 %
        ->and($newly->where('code', 'growth')->pluck('level')->all())->toBe([1, 2, 3, 4])
        ->and($newly->where('code', 'hunter')->pluck('level')->all())->toBe([1]);
    $bench = collect($response->json('data'))->keyBy('code')['bench'];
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
    $bench = collect($decreased->json('data'))->keyBy('code')['bench'];
    expect($bench['value'])->toBe(0)->and($bench['level'])->toBe(0)->and($bench['unlocked'])->toHaveCount(4)
        ->and(Achievement::query()->orderBy('id')->get()->map->getAttributes()->all())->toEqual($saved);
});

it('ignora los niveles guardados de logros que ya no están en el catálogo', function () {
    $user = zenithUser();
    $old = new Achievement;
    $old->user_id = $user->id;
    $old->achievement_code = 'trono_de_banca';
    $old->level = 1;
    $old->context = ['tier' => 1];
    $old->achieved_at = now();
    $old->save();
    loginZenith($this, $user);
    $codes = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->pluck('code');
    expect($codes)->not->toContain('trono_de_banca')->and($codes)->toHaveCount(33);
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

it('usa el local_date guardado de cada sesión aunque cambie la zona horaria', function () {
    $losAngeles = zenithUser();
    $preference = UserPreference::query()->create(['user_id' => $losAngeles->id, 'timezone' => 'America/Los_Angeles', 'locale' => 'es-ES', 'theme' => 'system']);
    // Viernes 22:00 en Los Ángeles (sábado 07:00 en Madrid): no cuenta como fin de semana y empieza de noche.
    fixtureWorkout($losAngeles, benchDocument('2026-10-10T05:00:00Z', 80));
    loginZenith($this, $losAngeles);
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('code');
    expect($data['weekend']['value'])->toBe(0)->and($data['night']['value'])->toBe(1);

    $preference->update(['timezone' => 'Europe/Madrid']);
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('code');
    expect($data['weekend']['value'])->toBe(0);
});

it('calcula el día actual y las semanas en la zona horaria de la cuenta', function () {
    // En Auckland ya es lunes 2026-10-12 01:30 mientras en Madrid aún es domingo 2026-10-11 14:30.
    $this->travelTo(CarbonImmutable::parse('2026-10-11T12:30:00Z'));
    $auckland = zenithUser();
    UserPreference::query()->create(['user_id' => $auckland->id, 'timezone' => 'Pacific/Auckland', 'locale' => 'es-ES', 'theme' => 'system']);
    fixtureWorkout($auckland, benchDocument('2026-10-07T02:00:00Z', 40));
    // Lunes 2026-10-12 00:15 en Auckland (domingo en Madrid): semana nueva, no fin de semana.
    fixtureWorkout($auckland, benchDocument('2026-10-11T11:15:00Z', 40));
    loginZenith($this, $auckland);
    $data = collect($this->getJson('/api/v1/zenith/achievements')->assertOk()->json('data'))->keyBy('code');
    expect($data['discipline']['value'])->toBe(2)->and($data['weekend']['value'])->toBe(0)->and($data['steelweek']['value'])->toBe(40);
});

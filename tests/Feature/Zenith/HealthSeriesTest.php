<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Health\Actions\PutHealthDays;
use Zenith\Settings\Models\UserSettings;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-08T20:00:00Z'));
});

function seriesWorkout(User $user, string $start = '2026-12-08T18:00:00Z', string $end = '2026-12-08T18:30:00Z'): Workout
{
    $w = new Workout(['name' => 'Pierna']);
    $w->user_id = $user->id;
    $w->session_type = 'strength';
    $w->status = 'completed';
    $w->effort_scale = 'rpe';
    $w->started_at = CarbonImmutable::parse($start);
    $w->completed_at = CarbonImmutable::parse($end);
    $w->local_date = CarbonImmutable::parse($start)->toDateString();
    $w->save();

    return $w;
}

/** Pulso de 18:00 a 18:33: sube de 100 a 160 y baja después del entreno. */
function heartRatePoints(): array
{
    $points = [];
    for ($m = 0; $m < 30; $m++) {
        $points[] = [sprintf('2026-12-08T18:%02d:00Z', $m), 100 + 2 * $m, 95 + 2 * $m, 105 + 2 * $m, 6];
    }
    foreach ([31 => 120, 32 => 115, 33 => 110] as $m => $bpm) {
        $points[] = [sprintf('2026-12-08T18:%02d:00Z', $m), $bpm];
    }

    return $points;
}

it('saves minute points, replaces repeated minutes and reads them in buckets', function () {
    $user = zenithUser();
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/health/minutes', ['series' => [
        ['metric' => 'heart_rate', 'points' => heartRatePoints()],
        ['metric' => 'steps', 'points' => [['2026-12-08T18:00:20Z', 50], ['2026-12-08T18:01:00Z', 70]]],
    ]])->assertOk()->assertJsonPath('data.saved', ['heart_rate' => 33, 'steps' => 2]);
    // Reenviar la misma ventana no duplica: sustituye.
    $this->putJson('/api/v1/zenith/health/minutes', ['series' => [['metric' => 'steps', 'points' => [['2026-12-08T18:00:00Z', 60]]]]])->assertOk();
    expect(DB::table('zenith_health_minutes')->where('metric', 'steps')->sum('value'))->toEqual(130);

    $this->getJson('/api/v1/zenith/health/minutes?metric=heart_rate&from=2026-12-08T18:00:00Z&to=2026-12-08T18:10:00Z&bucket=5')
        ->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.t', '2026-12-08T18:00:00.000000Z')
        ->assertJsonPath('data.0.value', 104)->assertJsonPath('data.0.min', 95)->assertJsonPath('data.0.max', 113)
        ->assertJsonPath('data.0.samples', 30);
    $this->getJson('/api/v1/zenith/health/minutes?metric=steps&from=2026-12-08T18:00:00Z&to=2026-12-08T19:00:00Z&bucket=60')
        ->assertOk()->assertJsonPath('data.0.value', 130)->assertJsonPath('data.0.min', null);
});

it('rejects invalid points and oversized ranges', function () {
    loginZenith($this, zenithUser());
    $this->putJson('/api/v1/zenith/health/minutes', ['series' => [['metric' => 'heart_rate', 'points' => [['2026-12-08T18:00:00Z', 400], ['ayer', 80]]]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['series.0.points.0', 'series.0.points.1']);
    $this->putJson('/api/v1/zenith/health/minutes', ['series' => [['metric' => 'glucose', 'points' => []]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['series.0.metric']);
    $this->getJson('/api/v1/zenith/health/minutes?metric=heart_rate&from=2026-01-01T00:00:00Z&to=2026-12-01T00:00:00Z')
        ->assertUnprocessable()->assertJsonValidationErrors(['bucket']);
});

it('replaces the sleep stages of a window', function () {
    loginZenith($this, zenithUser());
    $window = ['from' => '2026-12-07T20:00:00Z', 'to' => '2026-12-08T12:00:00Z'];
    $this->putJson('/api/v1/zenith/health/sleep-stages', [...$window, 'stages' => [
        ['start' => '2026-12-07T23:00:00Z', 'end' => '2026-12-08T00:30:00Z', 'stage' => 'light'],
        ['start' => '2026-12-08T00:30:00Z', 'end' => '2026-12-08T01:30:00Z', 'stage' => 'deep'],
    ]])->assertOk()->assertJsonPath('data.saved', 2);
    $this->putJson('/api/v1/zenith/health/sleep-stages', [...$window, 'stages' => [
        ['start' => '2026-12-07T23:10:00Z', 'end' => '2026-12-08T06:30:00Z', 'stage' => 'asleep'],
    ]])->assertOk();
    $this->getJson('/api/v1/zenith/health/sleep-stages?from=2026-12-07T12:00:00Z&to=2026-12-08T12:00:00Z')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.stage', 'asleep');
});

it('crosses each workout with its heart rate, zones, recovery, steps and the day summary', function () {
    $user = zenithUser();
    (UserSettings::query()->find($user->id) ?? (new UserSettings)->forceFill(['user_id' => $user->id]))->forceFill(['birth_date' => '1996-01-01'])->save();
    $workout = seriesWorkout($user);
    app(PutHealthDays::class)->execute($user, [['date' => '2026-12-08', 'resting_heart_rate' => 55, 'hrv_ms' => 48, 'sleep' => ['minutes' => 420, 'deep_minutes' => 90]]]);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/health/minutes', ['series' => [
        ['metric' => 'heart_rate', 'points' => heartRatePoints()],
        ['metric' => 'steps', 'points' => [['2026-12-08T18:05:00Z', 40], ['2026-12-08T18:10:00Z', 60], ['2026-12-08T19:00:00Z', 999]]],
    ]])->assertOk();

    $data = $this->getJson('/api/v1/zenith/health/workouts?workout_id='.$workout->id)->assertOk()->json('data.0');
    // 208 - 0,7 × 30 años = 187; el máximo visto (163) es menor.
    expect($data['workout']['duration_minutes'])->toBe(30)
        ->and($data['heart_rate'])->toBe(['avg' => 129, 'min' => 95, 'max' => 163, 'minutes_with_data' => 30, 'coverage_pct' => 100])
        ->and($data['zones']['max_heart_rate'])->toBe(187)->and($data['zones']['max_heart_rate_source'])->toBe('edad')
        ->and(array_sum($data['zones']['minutes']))->toBe(30)
        ->and($data['zones']['minutes']['z4'])->toBe(5)
        ->and($data['recovery'])->toBe(['peak_last_5_min' => 163, 'avg_1_to_3_min_after' => 115, 'drop_bpm' => 48])
        ->and($data['curve'][0])->toBe([0, 100])->and(count($data['curve']))->toBe(30)
        ->and($data['steps'])->toBe(100)
        ->and($data['day']['resting_heart_rate'])->toBe(55)->and($data['day']['sleep_minutes'])->toBe(420);

    $this->getJson('/api/v1/zenith/health/workouts?from=2026-12-09')->assertOk()->assertJsonCount(0, 'data');
});

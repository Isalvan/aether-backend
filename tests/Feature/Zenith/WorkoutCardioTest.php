<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Audit\Models\AuditEntry;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/WorkoutFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
});

it('records and corrects cardio without changing the strength session in progress', function () {
    loginZenith($this, zenithUser());
    $current = $this->postJson('/api/v1/zenith/workouts')->assertCreated()->json('data.id');
    $body = ['activity_type' => 'running', 'started_at' => '2026-10-12T10:00:00Z', 'duration_seconds' => 1800, 'distance_meters' => 5000, 'calories' => 300, 'average_heart_rate' => 160, 'steps' => 6000, 'notes' => 'Prueba'];
    $resource = $this->postJson('/api/v1/zenith/workouts/cardio', [...$body, 'status' => 'in_progress', 'version' => 20])->assertCreated()
        ->assertJsonPath('data.name', 'Cardio: Correr')->assertJsonPath('data.session_type', 'cardio')->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.completed_at', '2026-10-12T10:30:00.000000Z')->assertJsonPath('data.duration_seconds', 1800)
        ->assertJsonPath('data.cardio.distance_meters', 5000)->assertJsonCount(0, 'data.exercises')->assertJsonPath('data.completed_sets_count', 0)->json('data');
    $this->getJson('/api/v1/zenith/workouts/current')->assertJsonPath('data.id', $current);
    $before = Workout::query()->findOrFail($resource['id'])->fresh()->getAttributes();
    $this->putJson('/api/v1/zenith/workouts/'.$resource['id'].'/cardio', [...$body, 'version' => 2])->assertConflict()->assertJsonPath('data.current_version', 1);
    expect(Workout::query()->findOrFail($resource['id'])->getAttributes())->toEqual($before);
    $this->putJson('/api/v1/zenith/workouts/'.$resource['id'].'/cardio', ['version' => 1, 'activity_type' => 'cycling', 'started_at' => '2026-10-11T11:00:00Z', 'duration_seconds' => 3600])->assertOk()
        ->assertJsonPath('data.id', $resource['id'])->assertJsonPath('data.version', 2)->assertJsonPath('data.name', 'Cardio: Ciclismo')
        ->assertJsonPath('data.cardio.distance_meters', null)->assertJsonPath('data.local_date', '2026-10-11')->assertJsonPath('data.completed_at', '2026-10-11T12:00:00.000000Z');
    $this->putJson('/api/v1/zenith/workouts/'.$resource['id'], [...workoutDocument(), 'version' => 2])->assertConflict();
    $this->putJson('/api/v1/zenith/workouts/'.$current.'/cardio', [...$body, 'version' => 1])->assertConflict();
    $this->postJson('/api/v1/zenith/workouts/'.$resource['id'].'/cancel')->assertConflict();
    $this->deleteJson('/api/v1/zenith/workouts/'.$resource['id'])->assertNoContent();
    $this->assertDatabaseMissing('zenith_cardio_details', ['workout_id' => $resource['id']]);
    foreach (AuditEntry::query()->where('action', 'like', 'zenith.workout.%')->get() as $audit) {
        expect($audit->metadata)->toBe([]);
    }
});

it('validates cardio ranges and requires a past finish', function (array $changes, string $field) {
    loginZenith($this, zenithUser());
    $this->postJson('/api/v1/zenith/workouts/cardio', ['activity_type' => 'walking', 'started_at' => '2026-10-12T10:00:00Z', 'duration_seconds' => 1800, ...$changes])->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['activity_type' => 'unknown'], 'activity_type'], [['duration_seconds' => 0], 'duration_seconds'],
    [['duration_seconds' => 43201], 'duration_seconds'], [['duration_seconds' => 1.5], 'duration_seconds'],
    [['distance_meters' => -1], 'distance_meters'], [['distance_meters' => 1.5], 'distance_meters'],
    [['calories' => -1], 'calories'], [['steps' => -1], 'steps'],
    [['average_heart_rate' => 19], 'average_heart_rate'], [['average_heart_rate' => 261], 'average_heart_rate'],
    [['started_at' => '2026-10-13T12:00:01Z'], 'started_at'],
    [['started_at' => '2026-10-13T11:59:00Z'], 'completed_at'], [['notes' => str_repeat('a', 5001)], 'notes'],
]);

it('uses configured cardio activities and workout duration limits', function () {
    loginZenith($this, zenithUser());
    config(['zenith.max_workout_hours' => 1, 'zenith.cardio_activities' => ['walking' => 'Caminar']]);
    $body = ['activity_type' => 'walking', 'started_at' => '2026-10-12T10:00:00Z', 'duration_seconds' => 3600];
    $this->postJson('/api/v1/zenith/workouts/cardio', $body)->assertCreated();
    $this->postJson('/api/v1/zenith/workouts/cardio', [...$body, 'duration_seconds' => 3601])->assertUnprocessable()->assertJsonValidationErrors('duration_seconds');
    $this->postJson('/api/v1/zenith/workouts/cardio', [...$body, 'activity_type' => 'running'])->assertUnprocessable()->assertJsonValidationErrors('activity_type');
});

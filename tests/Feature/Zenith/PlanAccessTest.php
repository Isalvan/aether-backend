<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Identity\Enums\UserRole;
use Zenith\Achievements\Actions\SyncAchievements;
use Zenith\Achievements\Models\Achievement;
use Zenith\Planning\Actions\SavePlan;
use Zenith\Planning\Actions\ScheduleTemplates;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Streak\Actions\PutProtection;
use Zenith\Streak\Models\StreakProtection;

require_once __DIR__.'/PlanFixtures.php';

uses(RefreshDatabase::class);

dataset('zenith planning streak achievement endpoints', [
    ['GET', 'plan'], ['PUT', 'plan'], ['GET', 'plan/day'], ['POST', 'plan/save-as-template'],
    ['GET', 'plan-templates'], ['POST', 'plan-templates'],
    ['GET', 'plan-templates/019a0000-0000-7000-8000-000000000001'],
    ['PUT', 'plan-templates/019a0000-0000-7000-8000-000000000001'],
    ['DELETE', 'plan-templates/019a0000-0000-7000-8000-000000000001'],
    ['POST', 'plan-templates/019a0000-0000-7000-8000-000000000001/apply'],
    ['GET', 'streak'], ['GET', 'streak-protections'],
    ['PUT', 'streak-protections/2026-10-12'], ['DELETE', 'streak-protections/2026-10-12'],
    ['GET', 'achievements'], ['POST', 'achievements/sync'],
]);

it('requires authentication on each planning streak and achievement route', function (string $method, string $path) {
    $this->json($method, '/api/v1/zenith/'.$path, [])->assertUnauthorized();
})->with('zenith planning streak achievement endpoints');

it('requires enabled Zenith on every new route even for administrators', function (string $method, string $path, UserRole $role) {
    loginZenith($this, userWithoutZenith(['role' => $role]));
    $this->json($method, '/api/v1/zenith/'.$path, [])->assertForbidden();
})->with('zenith planning streak achievement endpoints')->with([UserRole::USER, UserRole::ADMIN]);

it('makes foreign missing malformed and active schedule template identifiers indistinguishable', function (string $method, string $suffix, UserRole $role) {
    $user = zenithUser(['role' => $role]);
    $other = zenithUser();
    $template = app(ScheduleTemplates::class)->create($other, ['name' => 'Privada', 'weeks_count' => 1, 'weeks' => [[]]]);
    $before = $template->fresh()->getAttributes();
    $active = app(SavePlan::class)->execute($user, ['weeks_count' => 1, 'weeks' => [[]]]);
    loginZenith($this, $user);
    $missing = $this->json($method, '/api/v1/zenith/plan-templates/'.Str::uuid7().$suffix, [])->assertNotFound()->json();
    foreach ([$template->id, $active->id, 'bad'] as $id) {
        expect($this->json($method, '/api/v1/zenith/plan-templates/'.$id.$suffix, [])->assertNotFound()->json())->toEqual($missing);
    }
    expect($template->fresh()->getAttributes())->toEqual($before);
    $this->getJson('/api/v1/zenith/plan-templates')->assertJsonCount(0, 'data');
})->with([['GET', ''], ['PUT', ''], ['DELETE', ''], ['POST', '/apply']])->with([UserRole::USER, UserRole::ADMIN]);

it('rejects foreign and missing routines in their body field on all document writers', function (string $method, string $path, UserRole $role) {
    $user = zenithUser(['role' => $role]);
    $otherRoutine = fixtureZenithRoutine(zenithUser());
    $template = app(ScheduleTemplates::class)->create($user, ['name' => 'Propia', 'weeks_count' => 1, 'weeks' => [[]]]);
    loginZenith($this, $user);
    $url = '/api/v1/zenith/'.str_replace('{template}', $template->id, $path);
    $body = ['name' => 'Prueba', 'weeks_count' => 1, 'weeks' => [(object) ['1' => $otherRoutine->id]]];
    $foreign = $this->json($method, $url, $body)->assertUnprocessable()->assertJsonValidationErrors('weeks.0.1')->json();
    $body['weeks'] = [(object) ['1' => (string) Str::uuid7()]];
    expect($this->json($method, $url, $body)->assertUnprocessable()->assertJsonValidationErrors('weeks.0.1')->json())->toEqual($foreign);
    expect(TrainingSchedule::query()->count())->toBe(1);
})->with([['PUT', 'plan'], ['POST', 'plan-templates'], ['PUT', 'plan-templates/{template}']])->with([UserRole::USER, UserRole::ADMIN]);

it('isolates plan calendar protection streak and achievement reads and writes by account', function (UserRole $role) {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
    $user = zenithUser(['role' => $role]);
    $other = zenithUser();
    $routine = fixtureZenithRoutine($other);
    $plan = app(SavePlan::class)->execute($other, ['weeks_count' => 1, 'weeks' => [[1 => $routine->id]]]);
    $protection = app(PutProtection::class)->execute($other, '2026-10-12', ['reason' => 'sick', 'notes' => 'Privada']);
    fixtureWorkout($other);
    app(SyncAchievements::class)->execute($other);
    $beforePlan = $plan->fresh()->getAttributes();
    $beforeProtection = $protection->fresh()->getAttributes();
    $beforeAchievements = Achievement::query()->where('user_id', $other->id)->get()->map->getAttributes()->all();
    loginZenith($this, $user);
    $this->getJson('/api/v1/zenith/plan')->assertJsonPath('data.weeks.0.1', null);
    $this->getJson('/api/v1/zenith/plan/day?date=2026-10-12')->assertJsonPath('data.completed', false)->assertJsonPath('data.routine', null);
    $this->getJson('/api/v1/zenith/streak-protections')->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/zenith/streak')->assertJsonPath('data.current_days', 0)->assertJsonPath('data.current_week.protected_days', 0);
    $this->getJson('/api/v1/zenith/achievements')->assertJsonPath('data.0.value', 0)->assertJsonCount(0, 'data.0.unlocked');
    $missing = $this->deleteJson('/api/v1/zenith/streak-protections/2026-10-11')->assertNotFound()->json();
    expect($this->deleteJson('/api/v1/zenith/streak-protections/2026-10-12')->assertNotFound()->json())->toEqual($missing);
    $this->putJson('/api/v1/zenith/streak-protections/2026-10-12', ['reason' => 'other', 'user_id' => $other->id, 'id' => $protection->id, 'created_at' => '1900-01-01'])->assertCreated();
    $this->putJson('/api/v1/zenith/plan', ['weeks_count' => 1, 'weeks' => [(object) []], 'user_id' => $other->id])->assertOk();
    $this->postJson('/api/v1/zenith/plan/save-as-template', ['name' => 'Propia', 'user_id' => $other->id])->assertCreated();
    $this->postJson('/api/v1/zenith/achievements/sync', ['user_id' => $other->id])->assertOk()->assertJsonCount(0, 'meta.newly_unlocked');
    $this->deleteJson('/api/v1/zenith/streak-protections/2026-10-12')->assertNoContent();
    expect($plan->fresh()->getAttributes())->toEqual($beforePlan)->and($protection->fresh()->getAttributes())->toEqual($beforeProtection)
        ->and(Achievement::query()->where('user_id', $other->id)->get()->map->getAttributes()->all())->toEqual($beforeAchievements)
        ->and(StreakProtection::query()->where('user_id', $user->id)->count())->toBe(0);
})->with([UserRole::USER, UserRole::ADMIN]);

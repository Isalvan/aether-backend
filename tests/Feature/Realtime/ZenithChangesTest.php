<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Platform\Realtime\Events\ResourceChanged;

require_once __DIR__.'/../Zenith/Fixtures.php';
require_once __DIR__.'/../Zenith/ImportFixtures.php';

// RefreshDatabase: los datos de Zenith impiden deshacer las migraciones al final de cada prueba.
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = zenithUser();
    loginZenith($this, $this->user);
    $this->withoutMiddleware(ThrottleRequests::class);
    Event::fake([ResourceChanged::class]);
});

it('notifies each successful zenith write with its resource and id, and nothing for reads or failures', function () {
    $routine = $this->postJson('/api/v1/zenith/routines', zenithDocument())->assertCreated()->json('data');
    $this->putJson('/api/v1/zenith/routines/'.$routine['id'], zenithReplacement($routine))->assertOk();
    $this->putJson('/api/v1/zenith/streak-protections/2026-10-12', ['reason' => 'sick'])->assertSuccessful();
    $this->putJson('/api/v1/zenith/settings', ['rest_push_enabled' => true])->assertOk();
    $this->putJson('/api/v1/zenith/achievements/seen', ['seen' => ['volumen' => 1]])->assertOk();
    $this->deleteJson('/api/v1/zenith/routines/'.$routine['id'])->assertNoContent();
    // Reads and rejected writes do not notify.
    $this->getJson('/api/v1/zenith/routines')->assertOk();
    $this->putJson('/api/v1/zenith/settings', ['weight_unit' => 'st'])->assertUnprocessable();

    $changes = Event::dispatched(ResourceChanged::class)->map(fn (array $event): array => [$event[0]->app, $event[0]->resource, $event[0]->action, $event[0]->ids])->values()->all();
    expect($changes)->toBe([
        ['zenith', 'routines', 'created', []],
        ['zenith', 'routines', 'updated', [$routine['id']]],
        ['zenith', 'streak_protections', 'updated', []],
        ['zenith', 'settings', 'updated', []],
        ['zenith', 'achievements', 'updated', []],
        ['zenith', 'routines', 'deleted', [$routine['id']]],
    ]);
    foreach (Event::dispatched(ResourceChanged::class) as [$event]) {
        expect($event->broadcastOn()[0]->name)->toBe('private-users.'.$this->user->id);
    }
});

it('sends a single global notice after a real import and none after a dry run', function (bool $dryRun) {
    $this->travelTo('2026-10-15T12:00:00Z');
    runZenithImport($this, $this->user, zenithImportExport(false), ['--weight-unit' => 'kg', ...($dryRun ? ['--dry-run' => true] : [])]);
    cleanupZenithImportFiles($this);
    $changes = Event::dispatched(ResourceChanged::class)->map(fn (array $event): array => [$event[0]->app, $event[0]->resource, $event[0]->action])->values()->all();
    expect($changes)->toBe($dryRun ? [] : [['zenith', '*', 'imported']]);
})->with(['real' => [false], 'dry run' => [true]]);

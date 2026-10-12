<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Events\Commands\PruneEventsCommand;
use Platform\Events\Models\ConsumedMessage;
use Platform\Events\Models\OutboxMessage;

uses(RefreshDatabase::class);

afterEach(function () {
    $this->travelBack();
});

it('prunes only records strictly older than retention and preserves every unpublished event', function () {
    config(['platform.events.retention_days' => 30]);
    $this->travelTo(now()->utc()->startOfSecond());
    $cutoff = now()->subDays(30);
    $events = [];
    foreach (['old', 'boundary', 'recent', 'pending', 'retrying', 'recent_publication'] as $kind) {
        $event = DB::transaction(fn () => app(RecordOutboxMessage::class)->execute('platform.system.test', 1, 'platform', 'user', (string) Str::uuid7()));
        $event->occurred_at = now()->subDays(60);
        if (! in_array($kind, ['pending', 'retrying'], true)) {
            $event->published_at = match ($kind) {
                'old' => $cutoff->copy()->subSecond(),
                'boundary' => $cutoff,
                default => now(),
            };
        }
        if ($kind === 'retrying') {
            $event->attempts = 2;
        }
        $event->save();
        $events[$kind] = $event;
    }
    foreach (['old' => $cutoff->copy()->subSecond(), 'boundary' => $cutoff, 'recent' => now()] as $kind => $date) {
        ConsumedMessage::create(['message_id' => $events[$kind]->id, 'consumer' => 'outbox.probe', 'processed_at' => $date]);
    }
    Artisan::registerCommand(app(PruneEventsCommand::class));
    $this->artisan('aether:events:prune')->expectsOutput('Registros eliminados: 1 publicados y 1 consumidos.')->assertSuccessful();
    expect(OutboxMessage::count())->toBe(5)->and(ConsumedMessage::count())->toBe(2)
        ->and(OutboxMessage::find($events['old']->id))->toBeNull()
        ->and($events['pending']->fresh()->status())->toBe('pending')
        ->and($events['retrying']->fresh()->status())->toBe('retrying')
        ->and($events['recent_publication']->fresh()->status())->toBe('published');
    $this->artisan('aether:events:prune')->expectsOutput('Registros eliminados: 0 publicados y 0 consumidos.')->assertSuccessful();
});

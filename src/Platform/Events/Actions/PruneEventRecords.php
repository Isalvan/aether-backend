<?php

namespace Platform\Events\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Events\Models\ConsumedMessage;
use Platform\Events\Models\OutboxMessage;

class PruneEventRecords
{
    /** @return array{outbox: int, consumed: int} */
    public function execute(): array
    {
        $cutoff = now()->utc()->subDays(max(1, (int) config('platform.events.retention_days', 30)));

        return DB::transaction(fn (): array => [
            'outbox' => OutboxMessage::query()->whereNotNull('published_at')->where('published_at', '<', $cutoff)->delete(),
            // Un evento aún sin marcar como publicado puede volver a entregarse: su registro de consumo se conserva.
            'consumed' => ConsumedMessage::query()->where('processed_at', '<', $cutoff)
                ->whereNotIn('message_id', OutboxMessage::query()->select('id')->whereNull('published_at'))->delete(),
        ]);
    }
}

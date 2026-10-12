<?php

namespace Platform\Events\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Events\Models\OutboxMessage;
use Platform\Identity\Models\User;

class EmitTestEvent
{
    public function __construct(private RecordOutboxMessage $outbox, private RecordAuditEntry $audit) {}

    public function execute(User $actor, int $failForSeconds = 0, ?string $ipAddress = null): OutboxMessage
    {
        if ($failForSeconds < 0 || $failForSeconds > 600) {
            throw new InvalidArgumentException('La duración del fallo debe estar entre 0 y 600 segundos.');
        }

        return DB::transaction(function () use ($actor, $failForSeconds, $ipAddress): OutboxMessage {
            $event = $this->outbox->execute('platform.system.test', 1, 'platform', 'user', $actor->id, [
                'requested_by' => $actor->id,
                'fail_until' => $failForSeconds === 0 ? null : now()->utc()->addSeconds($failForSeconds)->toISOString(),
            ], $actor->id);
            $this->audit->execute('events.test.emitted', $actor, $event, ['event_id' => $event->id], ipAddress: $ipAddress);

            return $event;
        });
    }
}

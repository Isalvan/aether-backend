<?php

namespace Platform\Events\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Events\Broker\DeadLetters;
use Platform\Events\Broker\Topology;
use Platform\Events\Exceptions\FailedMessageNotFound;
use Platform\Identity\Models\User;

class ReprocessFailedMessage
{
    public function __construct(private DeadLetters $deadLetters, private RecordAuditEntry $audit) {}

    public function execute(string $consumer, string $messageId, ?User $actor = null, ?string $ipAddress = null): void
    {
        if (! Topology::fromConfig()->hasConsumer($consumer)) {
            throw new FailedMessageNotFound;
        }
        $items = $this->deadLetters->list($consumer, 1000)['items'];
        $item = collect($items)->first(fn (array $item): bool => $item['message_id'] === $messageId);
        if ($item === null) {
            throw new FailedMessageNotFound;
        }

        DB::transaction(function () use ($consumer, $messageId, $actor, $ipAddress, $item): void {
            // Si la escritura de auditoría falla, no se toca el mensaje del broker.
            $this->audit->execute('events.message.reprocessed', $actor, metadata: [
                'consumer' => $consumer, 'message_id' => $messageId, 'event_name' => $item['event_name'],
            ], ipAddress: $ipAddress);
            if (! $this->deadLetters->reprocess($consumer, $messageId)) {
                throw new FailedMessageNotFound;
            }
        });
    }
}

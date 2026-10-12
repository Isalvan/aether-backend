<?php

namespace Platform\Events\Actions;

use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;
use Platform\Events\Broker\DeadLetters;
use Platform\Events\Broker\Topology;
use Platform\Events\Exceptions\FailedMessageNotFound;
use Platform\Identity\Models\User;
use Throwable;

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

        $metadata = ['consumer' => $consumer, 'message_id' => $messageId, 'event_name' => $item['event_name']];
        // La auditoría se confirma antes de tocar el broker: base de datos y RabbitMQ no comparten transacción,
        // y es preferible un intento auditado de más que una operación sin rastro.
        $this->audit->execute('events.message.reprocessed', $actor, metadata: $metadata, ipAddress: $ipAddress);

        try {
            $done = $this->deadLetters->reprocess($consumer, $messageId);
        } catch (Throwable $exception) {
            $this->audit->execute('events.message.reprocessed', $actor, metadata: $metadata, result: AuditEntry::RESULT_FAILURE, ipAddress: $ipAddress);

            throw $exception;
        }

        if (! $done) {
            // Otro administrador lo gestionó entre la consulta y la operación.
            $this->audit->execute('events.message.reprocessed', $actor, metadata: $metadata, result: AuditEntry::RESULT_FAILURE, ipAddress: $ipAddress);

            throw new FailedMessageNotFound;
        }
    }
}

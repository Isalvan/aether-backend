<?php

namespace Flowt\Penalties;

use Flowt\Penalties\Models\PenaltyTransaction;
use Platform\Events\Actions\RecordOutboxMessage;

class PenaltyEvents
{
    public function __construct(private RecordOutboxMessage $outbox) {}

    public function publish(PenaltyTransaction $penalty): void
    {
        $payload = ['penalty_id' => $penalty->penalty_id, 'user_id' => $penalty->user_id];
        if ($penalty->status === 'rejected') {
            $payload['reason'] = $penalty->rejection_reason;
        } else {
            $payload['transaction_id'] = $penalty->transaction_id;
        }
        $this->outbox->execute(
            eventName: 'flowt.penalty.'.$penalty->status, eventVersion: 1, producer: 'flowt',
            aggregateType: 'flowt.penalty', aggregateId: $penalty->penalty_id,
            payload: $payload, userId: $penalty->user_id,
        );
    }
}

<?php

namespace Automation\Penalties\Consumers;

use Automation\Penalties\Actions\ApplyPenaltyResult;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Platform\Events\Contracts\EventConsumer;
use Platform\Events\Envelope;

class FlowtPenaltyResultsConsumer implements EventConsumer
{
    public function __construct(private ApplyPenaltyResult $apply) {}

    public function handle(Envelope $envelope): void
    {
        if (! in_array($envelope->name, ['flowt.penalty.posted', 'flowt.penalty.voided', 'flowt.penalty.rejected'], true)) {
            return;
        }
        $data = $envelope->payload;
        $rules = ['user_id' => 'required|uuid', 'penalty_id' => 'required|uuid'];
        $rules += match ($envelope->name) {
            'flowt.penalty.posted' => ['transaction_id' => 'required|uuid'],
            'flowt.penalty.voided' => ['transaction_id' => 'nullable|uuid'],
            default => ['reason' => 'required|string|max:255'],
        };
        if ($envelope->version !== 1 || $envelope->producer !== 'flowt' || Validator::make($data, $rules)->fails()
            || ($envelope->userId !== null && $envelope->userId !== $data['user_id'])) {
            throw new InvalidArgumentException('La respuesta de Flowt no es válida.');
        }
        $this->apply->execute($data['user_id'], $data['penalty_id'], $envelope->name, $data['transaction_id'] ?? null, $data['reason'] ?? null);
    }
}

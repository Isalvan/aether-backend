<?php

namespace Flowt\Penalties\Consumers;

use Carbon\CarbonImmutable;
use Flowt\Penalties\Actions\PostPenalty;
use Flowt\Penalties\Actions\RefundPenalty;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Platform\Events\Contracts\EventConsumer;
use Platform\Events\Envelope;

class PenaltiesConsumer implements EventConsumer
{
    public function __construct(private PostPenalty $post, private RefundPenalty $refund) {}

    public function handle(Envelope $envelope): void
    {
        if (! in_array($envelope->name, ['automation.penalty.requested', 'automation.penalty.refund_requested'], true)) {
            return;
        }
        $data = $envelope->payload;
        $rules = ['penalty_id' => 'required|uuid', 'user_id' => 'required|uuid'];
        if ($envelope->name === 'automation.penalty.requested') {
            $rules += ['week_start' => 'required|date_format:Y-m-d|after_or_equal:1900-01-01', 'unit' => 'required|integer|between:1,7',
                'amount_minor' => 'required|integer|between:1,100000', 'currency' => 'required|string|regex:/^[A-Z]{3}$/D',
                'source_wallet_id' => 'required|uuid', 'target_wallet_id' => 'required|uuid', 'missed_date' => 'sometimes|nullable|date_format:Y-m-d'];
        }
        if ($envelope->version !== 1 || $envelope->producer !== 'automation' || Validator::make($data, $rules)->fails()
            || ($envelope->userId !== null && $envelope->userId !== $data['user_id'])) {
            throw new InvalidArgumentException('El comando de penalización no es válido.');
        }
        if ($envelope->name === 'automation.penalty.refund_requested') {
            $this->refund->execute($data['user_id'], $data['penalty_id']);
        } else {
            if (! CarbonImmutable::parse($data['week_start'])->isMonday()) {
                throw new InvalidArgumentException('La semana debe comenzar en lunes.');
            }
            $data['unit'] = (int) $data['unit'];
            $data['amount_minor'] = (int) $data['amount_minor'];
            $data['source_wallet_id'] = strtolower($data['source_wallet_id']);
            $data['target_wallet_id'] = strtolower($data['target_wallet_id']);
            $this->post->execute($data, $envelope->occurredAt);
        }
    }
}

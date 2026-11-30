<?php

namespace Automation\Penalties\Consumers;

use Automation\Penalties\Actions\EvaluatePenalties;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Platform\Events\Contracts\EventConsumer;
use Platform\Events\Envelope;

class ZenithComplianceConsumer implements EventConsumer
{
    public function __construct(private EvaluatePenalties $evaluate) {}

    public function handle(Envelope $envelope): void
    {
        if (! in_array($envelope->name, ['zenith.compliance.shortfall_declared', 'zenith.compliance.shortfall_resolved'], true)) {
            return;
        }
        $data = $envelope->payload;
        if ($envelope->version !== 1 || $envelope->producer !== 'zenith'
            || Validator::make($data, ['user_id' => 'required|uuid', 'week_start' => 'required|date_format:Y-m-d|after_or_equal:1900-01-01',
                'shortfall' => 'required|integer|between:0,7', 'previous_shortfall' => 'required|integer|between:0,7',
                'missed_dates' => 'sometimes|array|max:7', 'missed_dates.*' => 'date_format:Y-m-d'])->fails()
            || ($envelope->userId !== null && $envelope->userId !== $data['user_id'])) {
            throw new InvalidArgumentException('El evento de cumplimiento semanal no es válido.');
        }
        if (! CarbonImmutable::parse($data['week_start'])->isMonday()) {
            throw new InvalidArgumentException('La semana debe comenzar en lunes.');
        }
        $this->evaluate->execute($data['user_id'], $data['week_start'], (int) $data['shortfall'], (int) $data['previous_shortfall'], array_values($data['missed_dates'] ?? []));
    }
}

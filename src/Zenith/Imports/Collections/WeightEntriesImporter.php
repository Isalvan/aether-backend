<?php

namespace Zenith\Imports\Collections;

use Zenith\BodyWeight\Actions\PutBodyWeight;
use Zenith\BodyWeight\Models\BodyWeightEntry;
use Zenith\Imports\ExportReader;
use Zenith\Imports\ImportContext;
use Zenith\Imports\Models\ImportMapping;

class WeightEntriesImporter
{
    public function __construct(private PutBodyWeight $put) {}

    /** @param array<string, mixed> $document */
    public function import(ImportContext $context, array $document): void
    {
        $id = $document['id'];
        $weight = $context->weight($document['weight'] ?? null, 0.01, 1000, $id);
        if (! ExportReader::day($id) || $weight === null) {
            $context->report->omit('weight_entries', $id, 'fecha o peso inválido');

            return;
        }
        $measured = null;
        if (isset($document['time'])) {
            if (ExportReader::time($document['time'])) {
                $measured = $context->localInstant($id, $document['time'], $id);
            } else {
                $context->report->issue('hora de pesaje inválida', $id, true);
            }
        }
        $data = ['weight_kg' => $weight, 'note' => $context->text($document['note'] ?? null, 1000, $id, 'weight.note'), 'measured_at' => $measured?->toISOString()];
        $mapping = $context->mapping('weight_entries', $id);
        $target = BodyWeightEntry::query()->where('user_id', $context->user->id)->where('log_date', $id)->first();
        $context->sync('weight_entries', $id, $document, fn (?ImportMapping $mapping): BodyWeightEntry => $this->put->execute($context->user, $id, $data),
            $target !== null && $mapping?->target_id === $target->id);
    }
}

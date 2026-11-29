<?php

namespace Zenith\Imports\Collections;

use Zenith\Imports\ExportReader;
use Zenith\Imports\ImportContext;
use Zenith\Imports\Models\ImportMapping;
use Zenith\Streak\Actions\PutProtection;
use Zenith\Streak\Models\StreakProtection;

class StreakProtectionsImporter
{
    public function __construct(private PutProtection $put) {}

    /** @param array<string, mixed> $document */
    public function import(ImportContext $context, array $document): void
    {
        $id = $document['id'];
        if (! ExportReader::day($id)) {
            $context->report->omit('streak_protections', $id, 'fecha inválida');

            return;
        }
        $reason = $document['reason'] ?? 'other';
        if (! in_array($reason, StreakProtection::REASONS, true)) {
            $reason = 'other';
            $context->report->issue('motivo de justificante desconocido', $id);
        }
        $zone = $reason === 'injury' ? $context->text($document['zone'] ?? null, 100, $id, 'protection.zone') : null;
        $data = ['reason' => $reason, 'zone' => $zone === null || trim($zone) === '' ? null : trim($zone), 'notes' => $context->text($document['notes'] ?? null, 500, $id, 'protection.notes')];
        $mapping = $context->mapping('streak_protections', $id);
        $target = StreakProtection::query()->where('user_id', $context->user->id)->where('protected_date', $id)->first();
        $context->sync('streak_protections', $id, $document, fn (?ImportMapping $mapping): StreakProtection => $this->put->execute($context->user, $id, $data),
            $target !== null && $mapping?->target_id === $target->id);
    }
}

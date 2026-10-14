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
        if (! in_array($reason, ['sick', 'vacation', 'personal', 'other'], true)) {
            $reason = 'other';
            $context->report->issue('motivo de justificante desconocido', $id);
        }
        $data = ['reason' => $reason, 'notes' => $context->text($document['notes'] ?? null, 500, $id, 'protection.notes')];
        $context->sync('streak_protections', $id, $document, fn (?ImportMapping $mapping): StreakProtection => $this->put->execute($context->user, $id, $data),
            StreakProtection::query()->where('user_id', $context->user->id)->where('protected_date', $id)->exists());
    }
}

<?php

namespace Zenith\Planning\Actions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Identity\Models\User;
use Zenith\Planning\Models\PlanVersion;
use Zenith\Planning\Models\TrainingSchedule;

/** Plan pendiente e historial de versiones, con las mismas reglas que la aplicación original. */
class PlanVersions
{
    public function __construct(private WriteScheduleDocument $write) {}

    public function monday(string $date): string
    {
        return CarbonImmutable::parse($date, 'UTC')->startOfWeek(CarbonInterface::MONDAY)->toDateString();
    }

    public function pending(string $userId): ?TrainingSchedule
    {
        return TrainingSchedule::query()->where('user_id', $userId)->where('kind', 'pending')->with('days.routine')->first();
    }

    /** Pasa a vigente el plan pendiente cuya fecha ya llegó. Abre su propia transacción con la cuenta bloqueada. */
    public function promoteDue(string $userId, string $today): void
    {
        if (! TrainingSchedule::query()->where('user_id', $userId)->where('kind', 'pending')->where('effective_from', '<=', $today)->exists()) {
            return;
        }
        DB::transaction(function () use ($userId, $today): void {
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $pending = $this->pending($userId);
            if ($pending === null || $pending->effective_from->toDateString() > $today) {
                return;
            }
            $active = TrainingSchedule::query()->where('user_id', $userId)->where('kind', 'active')->first() ?? new TrainingSchedule;
            $active->user_id = $userId;
            $active->kind = 'active';
            // Las rutinas borradas mientras esperaba quedan como descanso.
            $this->write->execute($active, $pending->document());
            $pending->forceDelete();
        });
    }

    /** La primera edición guarda como versión inicial el plan que había hasta entonces. Caller holds the account lock. */
    public function ensureBaseline(string $userId, ?TrainingSchedule $active): void
    {
        if (PlanVersion::query()->where('user_id', $userId)->exists()) {
            return;
        }
        $document = $active?->document() ?? ['weeks_count' => 1, 'start_date' => PlanVersion::BASELINE, 'manual_active_week' => null,
            'weeks' => [array_fill(0, 7, null)], 'deload_weeks' => []];
        $this->record($userId, PlanVersion::BASELINE, $document);
    }

    /** @param array<string, mixed> $document */
    public function record(string $userId, string $effectiveFrom, array $document): void
    {
        $document = ['weeks_count' => $document['weeks_count'], 'start_date' => $document['start_date'], 'manual_active_week' => $document['manual_active_week'] ?? null,
            'weeks' => array_map(static fn (array $week) => array_map(static fn (?string $id) => $id, array_values($week)), $document['weeks']),
            'deload_weeks' => array_values($document['deload_weeks'] ?? [])];
        DB::table('zenith_plan_versions')->upsert([[
            'id' => (string) Str::uuid7(), 'user_id' => $userId, 'effective_from' => $effectiveFrom,
            'document' => json_encode($document, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]], ['user_id', 'effective_from'], ['document', 'created_at']);
    }

    public function forget(string $userId, string $effectiveFrom): void
    {
        PlanVersion::query()->where('user_id', $userId)->where('effective_from', $effectiveFrom)->delete();
    }
}

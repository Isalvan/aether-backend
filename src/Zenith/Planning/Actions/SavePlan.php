<?php

namespace Zenith\Planning\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Planning\Models\TrainingSchedule;

class SavePlan
{
    public function __construct(private WriteScheduleDocument $write, private GetPlan $get, private PlanVersions $versions) {}

    /**
     * Sin effective_from (o con un lunes que ya llegó) el cambio rige desde el lunes de esta semana.
     * Con un lunes futuro queda pendiente y el plan vigente no cambia. Cada cambio guarda su versión.
     *
     * @param  array<string, mixed>  $data
     */
    public function execute(User $user, array $data): TrainingSchedule
    {
        $today = $this->get->today($user->id);
        $this->versions->promoteDue($user->id, $today);

        return DB::transaction(function () use ($user, $data, $today): TrainingSchedule {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $schedule = TrainingSchedule::query()->where('user_id', $user->id)->where('kind', 'active')->with('days.routine')->first();
            $this->versions->ensureBaseline($user->id, $schedule);
            $monday = $this->versions->monday($today);
            $effective = isset($data['effective_from']) && $data['effective_from'] > $monday ? $data['effective_from'] : $monday;
            $deferred = $effective > $today;
            $data['start_date'] ??= $schedule?->start_date?->toDateString() ?? $today;
            $pending = $this->versions->pending($user->id);
            if ($pending !== null && $pending->effective_from->toDateString() > $today && $pending->effective_from->toDateString() !== $effective) {
                $this->versions->forget($user->id, $pending->effective_from->toDateString());
            }
            if ($deferred) {
                $pending ??= new TrainingSchedule;
                $pending->user_id = $user->id;
                $pending->kind = 'pending';
                $saved = $this->write->execute($pending, [...$data, 'effective_from' => $effective]);
                $this->versions->record($user->id, $effective, $saved->document());

                return $schedule ?? $this->emptyActive($user->id, $today);
            }
            $pending?->forceDelete();
            $schedule ??= new TrainingSchedule;
            $schedule->user_id = $user->id;
            $schedule->kind = 'active';
            $saved = $this->write->execute($schedule, $data);
            $this->versions->record($user->id, $effective, $saved->document());

            return $saved;
        });
    }

    /** Un cambio diferido sin plan vigente deja vigente el plan vacío, como la aplicación original. */
    private function emptyActive(string $userId, string $today): TrainingSchedule
    {
        $schedule = new TrainingSchedule;
        $schedule->user_id = $userId;
        $schedule->kind = 'active';

        return $this->write->execute($schedule, ['weeks_count' => 1, 'weeks' => [array_fill(0, 7, null)], 'start_date' => $today, 'manual_active_week' => null]);
    }
}

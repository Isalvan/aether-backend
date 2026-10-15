<?php

namespace Zenith\Planning\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Planning\Models\TrainingSchedule;

class SavePlan
{
    public function __construct(private WriteScheduleDocument $write, private GetPlan $get) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, array $data): TrainingSchedule
    {
        return DB::transaction(function () use ($user, $data): TrainingSchedule {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $schedule = TrainingSchedule::query()->where('user_id', $user->id)->where('kind', 'active')->first() ?? new TrainingSchedule;
            $schedule->user_id = $user->id;
            $schedule->kind = 'active';
            $data['start_date'] ??= $schedule->start_date?->toDateString() ?? $this->get->today($user->id);

            return $this->write->execute($schedule, $data);
        });
    }
}

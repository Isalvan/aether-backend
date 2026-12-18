<?php

namespace Zenith\Planning\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Identity\Models\User;
use Zenith\Planning\Exceptions\TemplateNotFound;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Shared\Support\ClientKey;

class ScheduleTemplates
{
    public function __construct(private WriteScheduleDocument $write, private SavePlan $savePlan, private GetPlan $getPlan, private EffectivePlan $effectivePlan) {}

    /** @return list<array<string, mixed>> */
    public function index(string $userId, bool $full = false): array
    {
        return DB::transaction(function () use ($userId, $full): array {
            User::query()->whereKey($userId)->sharedLock()->firstOrFail();

            return TrainingSchedule::query()->where('user_id', $userId)->where('kind', 'template')->with('days.routine')
                ->orderBy('name')->orderBy('id')->get()->map(fn (TrainingSchedule $schedule) => $schedule->payload('', ! $full))->all();
        });
    }

    public function get(string $userId, string $id): TrainingSchedule
    {
        if (! Str::isUuid($id)) {
            throw new TemplateNotFound;
        }

        return DB::transaction(function () use ($userId, $id): TrainingSchedule {
            User::query()->whereKey($userId)->sharedLock()->firstOrFail();
            $schedule = TrainingSchedule::query()->where('user_id', $userId)->where('kind', 'template')->whereKey($id)->sharedLock()->first() ?? throw new TemplateNotFound;

            return $schedule->load('days.routine');
        });
    }

    /** @param array<string, mixed> $data */
    public function create(User $user, array $data): TrainingSchedule
    {
        return DB::transaction(function () use ($user, $data): TrainingSchedule {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $requested = ClientKey::requested($data);
            $already = ClientKey::existing(TrainingSchedule::class, 'user_id', $user->id, $requested);
            if ($already !== null) {
                if ($already->kind !== 'template') {
                    throw new ZenithException('Ese identificador ya está en uso.', 409);
                }

                return $already->load('days.routine');
            }
            if (TrainingSchedule::query()->where('user_id', $user->id)->where('kind', 'template')->count() >= (int) config('zenith.max_schedule_templates')) {
                throw ZenithException::invalid('name', 'Has alcanzado el límite de plantillas.');
            }
            $schedule = new TrainingSchedule;
            if ($requested !== null) {
                $schedule->id = $requested;
            }
            $schedule->user_id = $user->id;
            $schedule->kind = 'template';

            return $this->write->execute($schedule, $data);
        });
    }

    /** @param array<string, mixed> $data */
    public function replace(User $user, string $id, array $data): TrainingSchedule
    {
        return DB::transaction(function () use ($user, $id, $data): TrainingSchedule {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            return $this->write->execute($this->get($user->id, $id), $data);
        });
    }

    public function delete(User $user, string $id): void
    {
        DB::transaction(function () use ($user, $id): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->get($user->id, $id)->delete();
        });
    }

    public function apply(User $user, string $id, ?string $startDate = null): TrainingSchedule
    {
        return DB::transaction(function () use ($user, $id, $startDate): TrainingSchedule {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $template = $this->get($user->id, $id);

            return $this->savePlan->execute($user, ['weeks_count' => $template->weeks_count, 'weeks' => $template->routineWeeks(), 'deload_weeks' => $template->deloadWeeks(),
                'start_date' => $startDate ?? $this->getPlan->today($user->id), 'manual_active_week' => null]);
        });
    }

    public function savePlan(User $user, string $name): TrainingSchedule
    {
        return DB::transaction(function () use ($user, $name): TrainingSchedule {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            // Promueve un plan pendiente ya vencido bajo el mismo bloqueo antes de copiarlo.
            $schedule = $this->effectivePlan->resolveLocked($user->id, $this->getPlan->today($user->id));

            return $this->create($user, ['name' => $name, 'weeks_count' => $schedule->weeks_count ?? 1,
                'weeks' => $schedule?->routineWeeks() ?? [array_fill(0, 7, null)], 'deload_weeks' => $schedule?->deloadWeeks() ?? []]);
        });
    }
}

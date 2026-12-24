<?php

namespace Zenith\Planning\Actions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Zenith\Routines\Models\Routine;
use Zenith\Workouts\Models\Workout;

/**
 * La rutina que propone la portada de Zenith. La app la calcula sin conexión, así que la regla está en los dos sitios:
 * si cambia aquí, cambia también `pending()` en `src/metrics.ts` de zenith-fit (y su uso en `src/Home.tsx`).
 */
class ProposedRoutine
{
    /**
     * La más antigua de la semana, hasta hoy, que no cubre ningún entreno de fuerza de esa misma rutina.
     * Sin ningún día asignado en el plan, la última de la lista de rutinas, con `date` a null.
     *
     * @param  array<string, mixed>  $plan  El de GetPlan para $today.
     * @return array{routine: Routine, date: string|null}|null
     */
    public function execute(string $userId, string $today, array $plan): ?array
    {
        $routines = Routine::query()->where('user_id', $userId)->where('is_active', true)
            ->orderBy('name')->orderBy('id')->get()->keyBy('id');
        if (collect($plan['weeks'])->every(fn (object $week): bool => array_filter((array) $week) === [])) {
            $last = $routines->last();

            return $last === null ? null : ['routine' => $last, 'date' => null];
        }

        $monday = CarbonImmutable::parse($today, 'UTC')->startOfWeek(CarbonInterface::MONDAY);
        $week = (array) $plan['weeks'][$plan['active_week_index']];
        $done = Workout::query()->where('user_id', $userId)->where('status', 'completed')->where('session_type', 'strength')
            ->whereBetween('local_date', [$monday->toDateString(), $today])->pluck('routine_id')->all();

        for ($day = $monday; $day->toDateString() <= $today; $day = $day->addDay()) {
            $routine = $routines->get($week[$day->dayOfWeek]['id'] ?? '');
            if ($routine === null) {
                continue;
            }
            $match = array_search($routine->id, $done, true);
            if ($match === false) {
                return ['routine' => $routine, 'date' => $day->toDateString()];
            }
            unset($done[$match]);
        }

        return null;
    }
}

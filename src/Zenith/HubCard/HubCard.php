<?php

namespace Zenith\HubCard;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Zenith\Planning\Actions\GetPlan;
use Zenith\Planning\Actions\ProposedRoutine;
use Zenith\Routines\Models\Routine;
use Zenith\Workouts\Models\Workout;

/** Cuadro de Zenith en el Hub (docs/ecosistema/cuadro-del-hub.md). */
class HubCard
{
    private const DAYS = [['L', 'Lunes'], ['M', 'Martes'], ['X', 'Miércoles'], ['J', 'Jueves'], ['V', 'Viernes'], ['S', 'Sábado'], ['D', 'Domingo']];

    public function __construct(private GetPlan $plan, private ProposedRoutine $proposed) {}

    /** @return array<string, mixed> */
    public function forUser(string $userId): array
    {
        $today = $this->plan->today($userId);
        $plan = $this->plan->execute($userId, $today);
        // Indexada por day_of_week: 0 domingo … 6 sábado.
        $week = (array) $plan['weeks'][$plan['active_week_index']];
        $monday = CarbonImmutable::parse($today, 'UTC')->startOfWeek(CarbonInterface::MONDAY);
        $completed = Workout::query()->where('user_id', $userId)->where('status', 'completed')
            ->whereBetween('local_date', [$monday->toDateString(), $monday->addDays(6)->toDateString()])
            ->orderByDesc('completed_at')->orderByDesc('id')->get(['name', 'local_date']);
        $done = $completed->map(fn (Workout $workout): string => $workout->local_date->toDateString())->all();

        $days = [];
        foreach (self::DAYS as $index => [$label, $name]) {
            $date = $monday->addDays($index)->toDateString();
            $days[] = [
                'label' => $label, 'name' => $name,
                'state' => in_array($date, $done, true) ? 'done' : (($week[($index + 1) % 7] ?? null) !== null ? 'planned' : 'rest'),
                'today' => $date === $today,
            ];
        }

        $current = Workout::query()->where('user_id', $userId)->where('status', 'in_progress')->first();
        $last = $completed->first(fn (Workout $workout): bool => $workout->local_date->toDateString() === $today);
        $proposal = $current === null && $last === null ? $this->proposed->execute($userId, $today, $plan) : null;

        [$label, $title, $button] = match (true) {
            $current !== null => ['Entreno a medias', $current->name, 'Seguir'],
            $last !== null => ['Hecho', $last->name, 'Ver'],
            $proposal !== null => [$this->label($proposal['date'], $today), $proposal['routine']->name, 'Empezar'],
            default => ['Hoy', 'Descanso', 'Abrir'],
        };
        $detail = $proposal === null ? null : $this->detail($proposal['routine']);

        return [
            'version' => 1,
            'look' => ['background' => ['#ff895b', '#f2512f'], 'ink' => '#2a0f06', 'button' => '#2a0f06', 'button_ink' => '#ffffff',
                'title_font' => 'condensed', 'size' => 'wide', 'art' => '/hub/zenith.svg'],
            'label' => $label,
            'title' => $title,
            'title_private' => false,
            ...($detail === null ? [] : ['detail' => $detail]),
            'days' => $days,
            'action' => ['label' => $button, 'path' => '/#home'],
        ];
    }

    private function label(?string $date, string $today): string
    {
        return match ($date) {
            null => 'Última rutina',
            $today => 'Hoy toca',
            default => 'Pendiente del '.mb_strtolower(self::DAYS[CarbonImmutable::parse($date, 'UTC')->dayOfWeekIso - 1][1]),
        };
    }

    private function detail(Routine $routine): ?string
    {
        $slots = $routine->slots()->withCount('sets')->get();
        if ($slots->isEmpty()) {
            return null;
        }
        $exercises = $slots->count();
        $sets = (int) $slots->sum('sets_count');

        return $exercises.($exercises === 1 ? ' ejercicio, ' : ' ejercicios, ').$sets.($sets === 1 ? ' serie' : ' series');
    }
}

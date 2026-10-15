<?php

namespace Zenith\Imports\Collections;

use Illuminate\Support\Carbon;
use Zenith\Imports\ExportReader;
use Zenith\Imports\ImportContext;
use Zenith\Imports\Models\ImportMapping;
use Zenith\Planning\Actions\WriteScheduleDocument;
use Zenith\Planning\Models\TrainingSchedule;

class WeeklyPlanImporter
{
    public function __construct(private WriteScheduleDocument $write) {}

    /** @param array<string, mixed> $document */
    public function import(ImportContext $context, array $document): void
    {
        $this->save($context, $document, 'weekly_plan', 'active');
    }

    /** @param array<string, mixed> $document */
    public function save(ImportContext $context, array $document, string $entity, string $kind): void
    {
        $id = $document['id'];
        $mapping = $context->mapping($entity, $id);
        $target = $mapping === null ? null : TrainingSchedule::withTrashed()->where('user_id', $context->user->id)->where('kind', $kind)->find($mapping->target_id);
        if ($kind === 'active' && $target === null) {
            $target = TrainingSchedule::query()->where('user_id', $context->user->id)->where('kind', 'active')->first();
        }
        if ($kind === 'template' && ($target === null || $target->trashed()) && TrainingSchedule::query()->where('user_id', $context->user->id)->where('kind', 'template')->count() >= (int) config('zenith.max_schedule_templates')) {
            $context->report->omit($entity, $id, 'límite de plantillas');

            return;
        }
        $modern = array_key_exists('weeks', $document);
        $weeks = $modern ? $document['weeks'] : [$document['days'] ?? $document['plan'] ?? $document];
        if (! is_array($weeks)) {
            $context->report->omit($entity, $id, 'semanas inválidas');

            return;
        }
        $bounded = $context->boundedInteger($modern ? ($document['weeksCount'] ?? count($weeks)) : 1, 1, min(12, (int) config('zenith.max_schedule_weeks')), $id, 'número de semanas acotado');
        if ($bounded === null) {
            $context->report->omit($entity, $id, 'número de semanas inválido');

            return;
        }
        $data = ['weeks_count' => $bounded, 'weeks' => []];
        foreach ($weeks as $index => $week) {
            if (! ctype_digit((string) $index) || (int) $index >= $bounded) {
                $context->report->issue('semana fuera del plan descartada', $id, true);
            }
        }
        for ($index = 0; $index < $bounded; $index++) {
            $week = $weeks[$index] ?? [];
            if (! is_array($week)) {
                $context->report->issue('semana inválida convertida en descanso', $id, true);
                $week = [];
            }
            $days = [];
            foreach ($week as $day => $routine) {
                if (! in_array((string) $day, ['0', '1', '2', '3', '4', '5', '6'], true)) {
                    // Legacy root documents also carry their id and timestamps.
                    if ($modern || in_array($day, ['days', 'plan'], true)) {
                        $context->report->issue('día de plan inválido', $id, true);
                    }

                    continue;
                }
                if ($routine === null) {
                    continue;
                }
                if (! is_string($routine) || ! isset($context->routines[$routine])) {
                    $context->report->issue('rutina no importada convertida en descanso', $id, true);

                    continue;
                }
                $days[(int) $day] = $context->routines[$routine];
            }
            $data['weeks'][] = $days;
        }
        if ($kind === 'template') {
            $name = $context->text($document['name'] ?? null, 160, $id, 'template.name');
            if ($name === null || trim($name) === '') {
                $context->report->omit($entity, $id, 'nombre ausente');

                return;
            }
            $data['name'] = trim($name);
        } else {
            $date = $document['startDate'] ?? null;
            if ($date === null && ! $modern) {
                $date = Carbon::parse($context->exportedAt)->setTimezone($context->timezone)->startOfWeek()->toDateString();
                $context->report->issue('plan antiguo anclado al lunes de la exportación', $id);
            }
            if (! ExportReader::day($date)) {
                $context->report->omit($entity, $id, 'fecha inicial inválida');

                return;
            }
            $data['start_date'] = $date;
            $manual = $document['manualActiveWeek'] ?? null;
            $data['manual_active_week'] = $context->integer($manual, 0, $bounded - 1, $id, 'manualActiveWeek');
        }
        // A legacy plan has no cycle anchor. Keep the first inferred anchor across later exports.
        if (! $modern && $kind === 'active' && $target !== null) {
            $data['start_date'] = $target->start_date->toDateString();
        }
        $context->sync($entity, $id, ['source' => $document, 'resolved' => $data], function (?ImportMapping $mapping) use ($context, $kind, $target, $data): TrainingSchedule {
            $schedule = $target ?? new TrainingSchedule;
            $schedule->user_id = $context->user->id;
            $schedule->kind = $kind;
            $schedule->setAttribute('deleted_at', null);

            return $this->write->execute($schedule, $data);
        }, $target !== null && ! $target->trashed());
    }
}

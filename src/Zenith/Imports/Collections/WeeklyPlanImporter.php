<?php

namespace Zenith\Imports\Collections;

use Illuminate\Support\Carbon;
use Zenith\Imports\ExportReader;
use Zenith\Imports\ImportContext;
use Zenith\Imports\Models\ImportMapping;
use Zenith\Planning\Actions\PlanVersions;
use Zenith\Planning\Actions\WriteScheduleDocument;
use Zenith\Planning\Models\PlanVersion;
use Zenith\Planning\Models\TrainingSchedule;

class WeeklyPlanImporter
{
    public function __construct(private WriteScheduleDocument $write, private PlanVersions $versions) {}

    /** @param array<string, mixed> $document */
    public function import(ImportContext $context, array $document): void
    {
        $pending = $document['pendingPlan'] ?? null;
        $pending = is_array($pending) && is_array($pending['plan'] ?? null) && ExportReader::day($pending['effectiveFrom'] ?? null) ? $pending : null;
        if ($pending !== null && $pending['effectiveFrom'] <= Carbon::now($context->timezone)->toDateString()) {
            // Ya rige: la aplicación original lo trata como plan vigente.
            $document = [...$pending['plan'], 'id' => $document['id']];
            $pending = null;
        }
        $this->save($context, $document, 'weekly_plan', 'active');
        $existing = TrainingSchedule::query()->where('user_id', $context->user->id)->where('kind', 'pending')->first();
        if ($pending === null) {
            $existing?->forceDelete();

            return;
        }
        $data = $this->convert($context, [...$pending['plan'], 'id' => $document['id']], 'weekly_plan', 'active', null);
        if ($data === null) {
            $context->report->issue('plan pendiente no importable', $document['id']);
            $existing?->forceDelete();

            return;
        }
        $schedule = $existing ?? new TrainingSchedule;
        $schedule->user_id = $context->user->id;
        $schedule->kind = 'pending';
        $this->write->execute($schedule, [...$data, 'effective_from' => $pending['effectiveFrom']]);
    }

    /**
     * Historial del plan (weekly_plans/{uid}/versions): sustituye al de la cuenta.
     * Las rutinas que no se importaron conservan su id original para que el día siga contando como planificado.
     *
     * @param  list<array<string, mixed>>  $versions
     */
    public function importVersions(ImportContext $context, array $versions): void
    {
        PlanVersion::query()->where('user_id', $context->user->id)->delete();
        foreach ($versions as $version) {
            $id = $version['id'];
            $weeks = is_array($version['weeks'] ?? null) ? $version['weeks'] : null;
            $count = $context->boundedInteger($version['weeksCount'] ?? ($weeks === null ? null : count($weeks)), 1, 12, $id, 'versión: número de semanas acotado');
            if (! ExportReader::day($id) || $weeks === null || $count === null) {
                $context->report->issue('versión del plan omitida', $id);

                continue;
            }
            $document = ['weeks_count' => $count, 'start_date' => ExportReader::day($version['startDate'] ?? null) ? $version['startDate'] : PlanVersion::BASELINE,
                'manual_active_week' => $context->integer($version['manualActiveWeek'] ?? null, 0, $count - 1, $id, 'versión: manualActiveWeek'), 'weeks' => [], 'deload_weeks' => []];
            for ($index = 0; $index < $count; $index++) {
                $week = is_array($weeks[$index] ?? null) ? $weeks[$index] : [];
                if (($week['deload'] ?? false) === true) {
                    $document['deload_weeks'][] = $index;
                }
                $days = [];
                for ($day = 0; $day < 7; $day++) {
                    $routine = $week[$day] ?? $week[(string) $day] ?? null;
                    $days[] = is_string($routine) && $routine !== '' ? ($context->routines[$routine] ?? mb_substr($routine, 0, 200)) : null;
                }
                $document['weeks'][] = $days;
            }
            $this->versions->record($context->user->id, $id, $document);
        }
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
        $data = $this->convert($context, $document, $entity, $kind, $target);
        if ($data === null) {
            return;
        }
        $context->sync($entity, $id, ['source' => $document, 'resolved' => $data], function (?ImportMapping $mapping) use ($context, $kind, $target, $data): TrainingSchedule {
            $schedule = $target ?? new TrainingSchedule;
            $schedule->user_id = $context->user->id;
            $schedule->kind = $kind;
            $schedule->setAttribute('deleted_at', null);

            return $this->write->execute($schedule, $data);
        }, $target !== null && ! $target->trashed());
    }

    /** @param array<string, mixed> $document
     * @return array<string, mixed>|null
     */
    private function convert(ImportContext $context, array $document, string $entity, string $kind, ?TrainingSchedule $target): ?array
    {
        $id = $document['id'];
        $modern = array_key_exists('weeks', $document);
        $weeks = $modern ? $document['weeks'] : [$document['days'] ?? $document['plan'] ?? $document];
        if (! is_array($weeks)) {
            $context->report->omit($entity, $id, 'semanas inválidas');

            return null;
        }
        $bounded = $context->boundedInteger($modern ? ($document['weeksCount'] ?? count($weeks)) : 1, 1, min(12, (int) config('zenith.max_schedule_weeks')), $id, 'número de semanas acotado');
        if ($bounded === null) {
            $context->report->omit($entity, $id, 'número de semanas inválido');

            return null;
        }
        $data = ['weeks_count' => $bounded, 'weeks' => [], 'deload_weeks' => []];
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
            if ($modern && ($week['deload'] ?? false) === true) {
                $data['deload_weeks'][] = $index;
            }
            foreach ($week as $day => $routine) {
                if ($modern && $day === 'deload') {
                    continue;
                }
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

                return null;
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

                return null;
            }
            $data['start_date'] = $date;
            $manual = $document['manualActiveWeek'] ?? null;
            $data['manual_active_week'] = $context->integer($manual, 0, $bounded - 1, $id, 'manualActiveWeek');
        }
        // A legacy plan has no cycle anchor. Keep the first inferred anchor across later exports.
        if (! $modern && $kind === 'active' && $target !== null) {
            $data['start_date'] = $target->start_date->toDateString();
        }

        return $data;
    }
}

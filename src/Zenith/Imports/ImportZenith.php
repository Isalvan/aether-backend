<?php

namespace Zenith\Imports;

use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Accounts\Models\UserPreference;
use Platform\Applications\ApplicationAccess;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;
use Throwable;
use Zenith\Achievements\Actions\SeenAchievements;
use Zenith\BodyWeight\Models\BodyWeightEntry;
use Zenith\Compliance\Actions\EvaluateAffectedWeeks;
use Zenith\Compliance\Actions\SnapshotWeeklyTarget;
use Zenith\Exercises\Models\Exercise;
use Zenith\Imports\Collections\ExercisesImporter;
use Zenith\Imports\Collections\HealthDaysImporter;
use Zenith\Imports\Collections\RoutinesImporter;
use Zenith\Imports\Collections\SettingsImporter;
use Zenith\Imports\Collections\StreakProtectionsImporter;
use Zenith\Imports\Collections\WeeklyPlanImporter;
use Zenith\Imports\Collections\WeeklyTemplatesImporter;
use Zenith\Imports\Collections\WeightEntriesImporter;
use Zenith\Imports\Collections\WorkoutsImporter;
use Zenith\Imports\Models\ImportMapping;
use Zenith\Imports\Models\ImportRun;
use Zenith\PersonalBests\Actions\RebuildPersonalBests;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Push\Actions\PushSubscriptions;
use Zenith\Push\Models\PushSubscription;
use Zenith\Push\WebPush;
use Zenith\Routines\Models\Routine;
use Zenith\Settings\Models\UserSettings;
use Zenith\Streak\Models\StreakProtection;
use Zenith\Workouts\Models\Workout;

class ImportZenith
{
    public function __construct(
        private ApplicationAccess $access,
        private SettingsImporter $settings,
        private ExercisesImporter $exercises,
        private RoutinesImporter $routines,
        private WeeklyPlanImporter $plan,
        private WeeklyTemplatesImporter $templates,
        private WorkoutsImporter $workouts,
        private WeightEntriesImporter $weights,
        private StreakProtectionsImporter $protections,
        private HealthDaysImporter $healthDays,
        private RebuildPersonalBests $bests,
        private RecordAuditEntry $audit,
        private EvaluateAffectedWeeks $compliance,
        private SnapshotWeeklyTarget $targets,
    ) {}

    /** @param array<string, mixed> $export
     * @param  Closure(ImportReport): void|null  $beforeCommit  Allows a report write failure to roll back the import.
     */
    public function execute(array $export, string $email, bool $dryRun = false, bool $prune = false, string $weightUnit = 'kg', ?Closure $beforeCommit = null): ImportReport
    {
        if (! in_array($weightUnit, ['kg', 'lb'], true) || trim($email) === '') {
            throw new InvalidArgumentException('Es obligatorio indicar --user y una unidad kg o lb.');
        }
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $user = User::query()->where('email', strtolower(trim($email)))->where('status', UserStatus::ACTIVE)->lockForUpdate()->first();
            if ($user === null || ! $user->isActive() || $this->access->availableFor($user)->where('key', config('zenith.application_key'))->first() === null) {
                throw new InvalidArgumentException('La cuenta debe estar activa y tener Zenith disponible.');
            }
            $report = new ImportReport($weightUnit, $dryRun, $prune);
            $run = $dryRun ? null : ImportRun::create(['source' => ImportRun::SOURCE_ZENITH_FIRESTORE, 'user_id' => $user->id,
                'status' => 'running', 'started_at' => now()->startOfSecond()]);
            $context = new ImportContext($user, $export['owner_uid'], UserPreference::forUser($user->id)->timezone, $export['exported_at'], $report, $run);
            $context->effortScale = (string) (UserSettings::query()->whereKey($user->id)->value('effort_scale') ?? 'rpe');
            $importers = ['user_settings' => $this->settings, 'custom_exercises' => $this->exercises, 'routines' => $this->routines,
                'weekly_plan' => $this->plan, 'weekly_templates' => $this->templates, 'workouts' => $this->workouts,
                'weight_entries' => $this->weights, 'streak_protections' => $this->protections];
            foreach ($importers as $collection => $importer) {
                foreach ($export['collections'][$collection] as $document) {
                    $report->count($collection, 'read');
                    // Even an omitted or foreign document is present, so pruning cannot remove its old mapping.
                    $context->seen[$collection][] = $document['id'];
                    if (array_key_exists('userId', $document) && $document['userId'] !== $context->ownerUid) {
                        $report->count($collection, 'foreign');
                        $report->count($collection, 'omitted');
                        $report->issue($collection.': documento de otro propietario ignorado', $document['id']);

                        continue;
                    }
                    $this->sourceTotals($report, $collection, $document);
                    $importer->import($context, ExportReader::stable($document));
                }
            }
            if (array_key_exists('weekly_plan_versions', $export['collections'])) {
                /** @var list<array<string, mixed>> $versions */
                $versions = array_map(ExportReader::stable(...), $export['collections']['weekly_plan_versions']);
                $this->plan->importVersions($context, $versions);
            }
            if (is_array($export['collections']['push_devices'] ?? null)) {
                $this->importPushDevices($context, $export['collections']['push_devices']);
            }
            if (is_array($export['collections']['health_days'] ?? null)) {
                $this->healthDays->import($context, $export['collections']['health_days']);
            }
            if (is_array($export['collections']['achievements_seen'] ?? null)) {
                $this->importSeen($context, $export['collections']['achievements_seen']);
            }
            $this->prune($context);
            $this->bests->execute($user->id);
            $report->destinationTotals = [
                'strength_sessions' => Workout::query()->where('user_id', $user->id)->where('status', 'completed')->where('session_type', 'strength')->count(),
                'cardio_sessions' => Workout::query()->where('user_id', $user->id)->where('status', 'completed')->where('session_type', 'cardio')->count(),
                'completed_sets' => DB::table('zenith_workout_sets as sets')->join('zenith_workout_exercises as exercises', 'exercises.id', '=', 'sets.workout_exercise_id')
                    ->join('zenith_workouts as workouts', 'workouts.id', '=', 'exercises.workout_id')->where('workouts.user_id', $user->id)
                    ->where('workouts.status', 'completed')->whereNull('sets.parent_set_id')->where('sets.reps', '>', 0)->count(),
                'weight_entries' => BodyWeightEntry::query()->where('user_id', $user->id)->count(),
            ];
            if ($run !== null) {
                $run->status = 'completed';
                $run->completed_at = now()->startOfSecond();
                $run->summary = $report->payload(false);
                $run->save();
                $counts = ['read' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'omitted' => $report->omissions, 'pruned' => 0];
                foreach ($report->collections as $collection) {
                    foreach (['read', 'created', 'updated', 'unchanged', 'pruned'] as $counter) {
                        $counts[$counter] += $collection[$counter];
                    }
                }
                $this->audit->execute('zenith.import.completed', metadata: $counts);
            }
            if ($beforeCommit !== null) {
                $beforeCommit($report);
            }
            if ($dryRun) {
                DB::rollBack();
            } else {
                DB::commit();
                // Un único aviso de tiempo real para toda la importación: los dispositivos abiertos recargan.
                app(NotifyChange::class)->execute($user->id, 'zenith', '*', 'imported');
            }

            return $report;
        } catch (Throwable $exception) {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Dispositivos con notificaciones. Si el mismo endpoint ya existe se actualizan sus claves; nunca se registran.
     *
     * @param  array<int, mixed>  $devices
     */
    private function importPushDevices(ImportContext $context, array $devices): void
    {
        foreach ($devices as $device) {
            if (! is_array($device) || ! self::validPushDevice($device['endpoint'] ?? null, $device['keys'] ?? null)) {
                $context->report->issue('dispositivo push no válido', $context->ownerUid);

                continue;
            }
            /** @var string $endpoint */
            $endpoint = $device['endpoint'];
            /** @var array{p256dh: string, auth: string} $keys */
            $keys = $device['keys'];
            $hash = PushSubscription::hash($endpoint);
            $subscription = PushSubscription::query()->where('endpoint_hash', $hash)->first();
            if ($subscription === null && PushSubscription::query()->where('user_id', $context->user->id)->count() >= PushSubscriptions::MAX_DEVICES) {
                $context->report->issue('demasiados dispositivos push', $context->ownerUid);

                continue;
            }
            $subscription ??= new PushSubscription;
            $subscription->user_id = $context->user->id;
            $subscription->endpoint = $endpoint;
            $subscription->endpoint_hash = $hash;
            $subscription->p256dh = $keys['p256dh'];
            $subscription->auth = $keys['auth'];
            $agent = $device['userAgent'] ?? null;
            $subscription->user_agent = is_string($agent) ? mb_substr($agent, 0, 300) : $subscription->user_agent;
            $subscription->save();
        }
    }

    private static function validPushDevice(mixed $endpoint, mixed $keys): bool
    {
        if (! is_string($endpoint) || ! str_starts_with($endpoint, 'https://') || strlen($endpoint) > 2000 || filter_var($endpoint, FILTER_VALIDATE_URL) === false
            || ! is_array($keys) || ! is_string($keys['p256dh'] ?? null) || ! is_string($keys['auth'] ?? null)
            || preg_match('/^[A-Za-z0-9_-]{16,50}$/D', $keys['auth']) !== 1) {
            return false;
        }
        try {
            WebPush::point($keys['p256dh']);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * Niveles ya celebrados: se guardan los válidos y se conserva el mayor nivel si ya había uno.
     *
     * @param  array<string, mixed>  $document
     */
    private function importSeen(ImportContext $context, array $document): void
    {
        $source = $document['seen'] ?? null;
        if (! is_array($source) || ($source !== [] && array_is_list($source))) {
            $context->report->issue('logros vistos no válidos', $context->ownerUid);

            return;
        }
        $settings = UserSettings::query()->whereKey($context->user->id)->first() ?? new UserSettings;
        $seen = $settings->achievements_seen ?? [];
        foreach ($source as $code => $level) {
            if (is_float($level) && floor($level) === $level) {
                $level = (int) $level;
            }
            if (! is_string($code) || preg_match('/^[a-z0-9_-]{1,100}$/D', $code) !== 1 || ! is_int($level) || $level < 1 || $level > 1000) {
                $context->report->issue('logro visto no válido', $context->ownerUid);

                continue;
            }
            $seen[$code] = max($seen[$code] ?? 0, $level);
        }
        if (count($seen) > SeenAchievements::MAX_ENTRIES) {
            $context->report->issue('demasiados logros vistos', $context->ownerUid);

            return;
        }
        ksort($seen, SORT_STRING);
        $settings->user_id = $context->user->id;
        $settings->achievements_seen = $seen;
        $settings->save();
    }

    /** @param array<string, mixed> $document */
    private function sourceTotals(ImportReport $report, string $collection, array $document): void
    {
        if ($collection === 'weight_entries') {
            $report->sourceTotals['weight_entries']++;
        }
        if ($collection !== 'workouts') {
            return;
        }
        if (($document['sessionType'] ?? 'strength') === 'cardio') {
            $report->sourceTotals['cardio_sessions']++;

            return;
        }
        $report->sourceTotals['strength_sessions']++;
        foreach (is_array($document['exercises'] ?? null) ? $document['exercises'] : [] as $exercise) {
            foreach (is_array($exercise) && is_array($exercise['sets'] ?? null) ? $exercise['sets'] : [] as $set) {
                $reps = is_array($set) ? ($set['reps'] ?? null) : null;
                if (is_numeric($reps) && is_finite((float) $reps) && (float) $reps > 0 && floor((float) $reps) === (float) $reps) {
                    $report->sourceTotals['completed_sets']++;
                }
            }
        }
    }

    private function prune(ImportContext $context): void
    {
        $mappings = ImportMapping::query()->where('user_id', $context->user->id)->where('source', ImportRun::SOURCE_ZENITH_FIRESTORE)->get();
        $retainedTargets = $mappings->filter(fn (ImportMapping $mapping) => in_array($mapping->source_id, $context->seen[$mapping->source_entity] ?? [], true))->pluck('target_id')->all();
        // Delete history and schedules before considering exercise usage.
        foreach (['workouts', 'weight_entries', 'streak_protections', 'routines', 'weekly_templates', 'custom_exercises', 'exercise_snapshots', 'user_settings', 'weekly_plan'] as $entity) {
            foreach ($mappings->where('source_entity', $entity) as $mapping) {
                if (in_array($mapping->source_id, $context->seen[$entity] ?? [], true)) {
                    continue;
                }
                $context->report->count($entity, 'missing');
                $context->report->issue($entity.': desaparecido de la exportación', $mapping->source_id);
                if (! $context->report->prune || in_array($entity, ['user_settings', 'weekly_plan'], true) || $mapping->source_hash === null) {
                    continue;
                }
                if ($mapping->created_by_import === false) {
                    $context->report->issue($entity.': destino existente no eliminado por la poda', $mapping->source_id);

                    continue;
                }
                if (in_array($mapping->target_id, $retainedTargets, true)) {
                    $context->report->issue($entity.': destino compartido conservado', $mapping->source_id);

                    continue;
                }
                $target = match ($entity) {
                    'workouts' => Workout::query()->where('user_id', $context->user->id)->find($mapping->target_id),
                    'weight_entries' => BodyWeightEntry::query()->where('user_id', $context->user->id)->find($mapping->target_id),
                    'streak_protections' => StreakProtection::query()->where('user_id', $context->user->id)->find($mapping->target_id),
                    'routines' => Routine::query()->where('user_id', $context->user->id)->find($mapping->target_id),
                    'weekly_templates' => TrainingSchedule::query()->where('user_id', $context->user->id)->where('kind', 'template')->find($mapping->target_id),
                    default => Exercise::query()->where('owner_user_id', $context->user->id)->find($mapping->target_id),
                };
                if ($target instanceof Exercise) {
                    $used = DB::table('zenith_workout_exercises')->where('user_id', $context->user->id)->where('exercise_id', $target->id)->exists()
                        || DB::table('zenith_routine_slot_options as options')->join('zenith_routine_slots as slots', 'slots.id', '=', 'options.routine_slot_id')
                            ->join('zenith_routines as routines', 'routines.id', '=', 'slots.routine_id')->where('routines.user_id', $context->user->id)
                            ->whereNull('routines.deleted_at')->where('options.exercise_id', $target->id)->exists();
                    $target->is_active = false;
                    $target->save();
                    if (! $used) {
                        $target->delete();
                    }
                } elseif ($target !== null) {
                    if ($target instanceof Routine) {
                        // La poda también modifica el plan cuando retira sus días asignados.
                        $changesActivePlan = DB::table('zenith_training_schedule_days as days')
                            ->join('zenith_training_schedules as schedules', 'schedules.id', '=', 'days.schedule_id')
                            ->where('days.routine_id', $target->id)->where('schedules.user_id', $context->user->id)
                            ->where('schedules.kind', 'active')->whereNull('schedules.deleted_at')->exists();
                        if ($changesActivePlan) {
                            $this->targets->execute($context->user->id);
                        }
                        $target->is_active = false;
                        $target->save();
                        DB::table('zenith_training_schedule_days')->where('routine_id', $target->id)->delete();
                    }
                    $target->delete();
                    if ($target instanceof Workout) {
                        $this->compliance->execute($context->user->id, $target->local_date->toDateString());
                    } elseif ($target instanceof StreakProtection) {
                        $this->compliance->execute($context->user->id, $target->protected_date->toDateString());
                    }
                }
                // Keep the correspondence as a tombstone; a reappearing document can be imported again.
                $mapping->source_hash = null;
                $mapping->migration_run_id = $context->run?->id;
                $mapping->save();
                $context->report->count($entity, 'pruned');
            }
        }
    }
}

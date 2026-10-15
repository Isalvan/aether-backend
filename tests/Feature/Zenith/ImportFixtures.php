<?php

use Platform\Identity\Models\User;
use Tests\TestCase;

/** @return array<string, mixed> */
function zenithImportExport(bool $incomplete = true): array
{
    $snapshot = ['id' => 'snapshot-old', 'name' => 'Elevación sintética', 'muscle' => 'HOMBROS', 'type' => 'CABLE'];
    $sets = [['setType' => 'R', 'setKind' => 'dropset', 'weight' => 100, 'reps' => 5, 'rpe' => 8.5, 'targetRpe' => 9,
        'timestamp' => '2026-10-12T08:30:00.999Z', 'drops' => [['weight' => 80, 'reps' => 5, 'rpe' => 9], ['weight' => 60, 'reps' => 10]]]];
    if ($incomplete) {
        $sets[] = ['setType' => 'R', 'weight' => 120, 'reps' => null];
    }

    return ['format' => 'zenith-firestore-export', 'version' => 1, 'exported_at' => '2026-10-14T17:00:00.000Z', 'owner_uid' => 'synthetic-owner',
        'collections' => [
            'user_settings' => ['id' => 'synthetic-owner', 'unit' => 'kg', 'effortScale' => 'RIR', 'weeklyTarget' => 0,
                'availableDays' => [1, 3, 5], 'notificationDays' => [1, 5], 'notificationEnabled' => true, 'notificationTime' => '07:15',
                'height' => '175 cm', 'birthDate' => '1990-01-02', 'goal' => 'Objetivo sintético', 'injuries' => 'Texto sintético',
                'description' => 'Descripción sintética', 'targetWeight' => 75, 'theme' => 'dark',
                'mcpKey' => 'synthetic-forbidden-value', 'mcpCreatedAt' => '2020-01-01T00:00:00Z', 'mcpRevokedAt' => null],
            'custom_exercises' => [['id' => 'custom-source', 'exerciseId' => 'custom-alias', 'userId' => 'synthetic-owner',
                'name' => 'Ejercicio sintético propio', 'muscle' => 'ESPALDA', 'type' => 'MANCUERNA']],
            'routines' => [['id' => 'routine-source', 'userId' => 'synthetic-owner', 'name' => 'Rutina sintética', 'exercises' => [
                ['mainExerciseId' => 'bench-press', 'mainName' => 'PRESS DE BANCA', 'mainMuscle' => 'PECHO', 'mainType' => 'BARRA',
                    'alternatives' => [['id' => 'custom-source'], $snapshot], 'sets' => [
                        ['setType' => 'W', 'setKind' => 'dropset', 'weight' => 80, 'reps' => 8, 'rpe' => 8, 'restSeconds' => 120, 'drops' => [[], []]],
                    ]],
            ]]],
            'weekly_plan' => ['id' => 'synthetic-owner', 'weeksCount' => 2, 'startDate' => '2026-10-12', 'manualActiveWeek' => 1,
                'weeks' => ['0' => ['1' => 'routine-source', '3' => 'routine-source'], '1' => ['0' => 'routine-source', '6' => 'routine-source']]],
            'weekly_templates' => [['id' => 'template-source', 'name' => 'Plantilla sintética', 'weeksCount' => 2,
                'weeks' => ['0' => ['1' => 'routine-source'], '1' => ['6' => 'routine-source']]]],
            'workouts' => [
                ['id' => 'strength-source', 'userId' => 'synthetic-owner', 'name' => 'Sesión sintética', 'date' => '2026-10-12',
                    'startTime' => '10:00', 'endTime' => '11:00', 'notes' => 'Nota sintética', 'effortScale' => 'rIr', 'exercises' => [
                        ['id' => 'bench-press', 'name' => 'Instantánea sintética anterior', 'muscle' => 'PECHO', 'type' => 'BARRA', 'sets' => $sets],
                        ['exerciseId' => 'custom-alias', 'name' => 'Ejercicio sintético propio', 'muscle' => 'ESPALDA', 'type' => 'MANCUERNA',
                            'sets' => [['weight' => 20, 'reps' => 10]]],
                        ['id' => 'unknown-exact', 'name' => ' press  de banca ', 'muscle' => 'PECHO', 'type' => 'BARRA', 'sets' => [['weight' => 50, 'reps' => 8]]],
                        [...$snapshot, 'sets' => [['weight' => 30, 'reps' => 10]]],
                    ]],
                ['id' => 'cardio-source', 'title' => 'Cardio sintético', 'date' => '2026-10-13', 'startTime' => '23:30', 'endTime' => '00:15', 'sessionType' => 'cardio',
                    'cardioStats' => ['type' => 'Correr', 'duration' => 45, 'distance' => 5.1236, 'calories' => 300, 'heartRate' => 150, 'steps' => 6000]],
            ],
            'weight_entries' => [['id' => '2026-10-12', 'weight' => 80.25, 'note' => 'Pesaje sintético', 'time' => '07:15']],
            'streak_protections' => [['id' => '2026-10-11', 'reason' => 'sick', 'notes' => 'Justificante sintético']],
        ]];
}

/** @return array<string, mixed> */
function emptyZenithImportExport(): array
{
    $export = zenithImportExport(false);
    foreach ($export['collections'] as $name => $_) {
        $export['collections'][$name] = in_array($name, ['user_settings', 'weekly_plan'], true) ? null : [];
    }

    return $export;
}

/** @param array<string, mixed> $data */
function zenithImportFile(TestCase $test, array $data): string
{
    $file = tempnam(sys_get_temp_dir(), 'zenith-import-');
    if ($file === false) {
        throw new RuntimeException('No se pudo crear la exportación sintética.');
    }
    file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    rememberZenithImportFile($test, $file);

    return $file;
}

/** @param array<string, mixed> $export
 * @param  array<string, mixed>  $options
 * @return array<string, mixed>
 */
function runZenithImport(TestCase $test, User $user, array $export, array $options = [], int $exit = 0): array
{
    $file = zenithImportFile($test, $export);
    $report = $file.'-report.json';
    rememberZenithImportFile($test, $report);
    $test->artisan('zenith:import', ['file' => $file, '--user' => $user->email, '--report' => $report, ...$options])->assertExitCode($exit);

    return json_decode(file_get_contents($report), true, 128, JSON_THROW_ON_ERROR);
}

function cleanupZenithImportFiles(TestCase $test): void
{
    rememberZenithImportFile($test);
}

function rememberZenithImportFile(TestCase $test, ?string $file = null): void
{
    /** @var array<int, list<string>> $files */
    static $files = [];
    $key = spl_object_id($test);
    if ($file !== null) {
        $files[$key][] = $file;

        return;
    }
    foreach ($files[$key] ?? [] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    unset($files[$key]);
}

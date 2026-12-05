<?php

namespace Platform\System\Commands;

use Flowt\Imports\ExportReader as FlowtExportReader;
use Flowt\Imports\ImportFlowt;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Platform\Applications\Models\Application;
use Platform\Applications\Models\UserApplication;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;
use Throwable;
use Zenith\Imports\ExportReader as ZenithExportReader;
use Zenith\Imports\ImportZenith;

/**
 * Rellena un entorno de pruebas (sandbox) con una cuenta y datos inventados de Flowt y Zenith.
 *
 * Reutiliza los importadores de Flowt y Zenith con exportaciones sintéticas, así que los datos pasan por las
 * mismas reglas que una migración real. Es repetible: volver a ejecutarlo deja los mismos movimientos y sesiones.
 * Nunca se ejecuta en producción.
 */
class SeedDemoCommand extends Command
{
    protected $signature = 'aether:demo
                            {--email=demo@aether.test : Correo de la cuenta de demostración}
                            {--password= : Contraseña; si se omite se genera una y se muestra una vez}
                            {--admin : Da a la cuenta el rol de administrador}';

    protected $description = 'Crea una cuenta de demostración con datos inventados de Flowt y Zenith (solo fuera de producción).';

    private const OWNER = 'demo-owner';

    public function handle(FlowtExportReader $flowtReader, ImportFlowt $flowt, ZenithExportReader $zenithReader, ImportZenith $zenith): int
    {
        if (app()->environment('production')) {
            $this->error('aether:demo no se puede ejecutar en producción.');

            return self::FAILURE;
        }
        $email = strtolower(trim((string) $this->option('email')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('El correo electrónico proporcionado no es válido.');

            return self::FAILURE;
        }
        $password = $this->option('password');
        $generated = ! is_string($password) || $password === '';
        $password = $generated ? Str::password(20, symbols: false) : $password;

        $user = DB::transaction(function () use ($email, $password): User {
            $user = User::query()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->first() ?? new User(['email' => $email]);
            $user->fill(['name' => 'Cuenta demo', 'password' => Hash::make($password), 'status' => UserStatus::ACTIVE,
                'role' => $this->option('admin') ? UserRole::ADMIN : ($user->role ?? UserRole::USER)]);
            $user->email_verified_at ??= now();
            $user->save();
            foreach (['flowt' => 'Flowt', 'zenith' => 'Zenith'] as $key => $name) {
                $application = Application::query()->firstOrCreate(['key' => $key], ['name' => $name, 'status' => 'active', 'availability' => 'everyone']);
                UserApplication::query()->updateOrCreate(['user_id' => $user->id, 'application_id' => $application->id],
                    ['granted_at' => now(), 'activated_at' => now()]);
            }

            return $user;
        });

        try {
            $flowtReport = $flowt->execute($user, $flowtReader->read($this->temporary($this->flowtExport())), adjust: true);
            $zenith->execute($zenithReader->read($this->temporary($this->zenithExport())), $user->email);
            app(NotifyChange::class)->flush();
        } catch (Throwable $exception) {
            $this->error('No se pudieron importar los datos de demostración: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info("✓ Cuenta de demostración lista: {$user->email}");
        if ($generated) {
            $this->warn('CONTRASEÑA (solo se muestra una vez):');
            $this->line(" {$password} ");
        }
        $this->line("Movimientos de Flowt omitidos: {$flowtReport->skippedMovements()}");

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $export */
    private function temporary(array $export): string
    {
        $file = tempnam(sys_get_temp_dir(), 'aether-demo-');
        file_put_contents((string) $file, json_encode($export, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        register_shutdown_function(static fn () => is_file((string) $file) && unlink((string) $file));

        return (string) $file;
    }

    /** @return array<string, mixed> */
    private function flowtExport(): array
    {
        mt_srand(20261205);
        $today = Carbon::now('UTC')->startOfDay();
        $balances = ['principal' => 0.0, 'ahorro' => 0.0, 'ocio' => 0.0, 'suscripciones' => 0.0, 'metalico' => 0.0];
        $movements = [];
        $add = function (string $id, string $type, float $amount, string $wallet, string $concept, string $category, Carbon $date, array $extra = [])
        use (&$movements, &$balances): void {
            $amount = round($amount, 2);
            $balances[$wallet] = round($balances[$wallet] + ($type === 'ingreso' ? $amount : -$amount), 2);
            $movements[] = ['id' => $id, 'id_propietario' => self::OWNER, 'tipo' => $type, 'importe' => $amount, 'hucha_id' => $wallet,
                'concepto' => $concept, 'categoria' => $category, 'fecha_operacion' => $date->copy()->setTime(12, 0)->toIso8601ZuluString(),
                'banco' => 'Banco Demo', ...$extra];
        };
        $expenses = [
            ['Mercadona', 'alimentacion', 25, 90], ['Lidl', 'alimentacion', 15, 60], ['Gasolinera Repsol', 'transporte', 35, 70],
            ['Bar La Esquina', 'restaurantes', 8, 30], ['Restaurante Sakura', 'restaurantes', 20, 55], ['Cine Yelmo', 'ocio', 9, 25],
            ['Farmacia', 'salud', 5, 30], ['Amazon', 'compras', 12, 80], ['Renfe Cercanías', 'transporte', 2, 15],
        ];
        for ($month = 3; $month >= 0; $month--) {
            $start = $today->copy()->subMonthsNoOverflow($month)->startOfMonth();
            $key = $start->format('Y-m');
            if ($start->copy()->addDays(0)->lessThanOrEqualTo($today)) {
                $add("nomina-{$key}", 'ingreso', 1850, 'principal', 'Nómina Empresa Demo S.L.', 'nomina', $start->copy());
                $add("traspaso-ahorro-{$key}-out", 'gasto', 300, 'principal', 'Traspaso a ahorro', 'otros_gastos', $start->copy()->addDay(), ['transfer_id' => "ahorro-{$key}"]);
                $add("traspaso-ahorro-{$key}-in", 'ingreso', 300, 'ahorro', 'Traspaso a ahorro', 'otros_ingresos', $start->copy()->addDay(), ['transfer_id' => "ahorro-{$key}"]);
                $add("traspaso-ocio-{$key}-out", 'gasto', 120, 'principal', 'Traspaso a ocio', 'otros_gastos', $start->copy()->addDay(), ['transfer_id' => "ocio-{$key}"]);
                $add("traspaso-ocio-{$key}-in", 'ingreso', 120, 'ocio', 'Traspaso a ocio', 'otros_ingresos', $start->copy()->addDay(), ['transfer_id' => "ocio-{$key}"]);
                $add("alquiler-{$key}", 'gasto', 650, 'principal', 'Alquiler piso', 'vivienda', $start->copy()->addDays(2));
                $add("luz-{$key}", 'gasto', mt_rand(4000, 7500) / 100, 'principal', 'Iberdrola factura luz', 'vivienda', $start->copy()->addDays(6));
                $add("streaming-{$key}", 'gasto', 12.99, 'suscripciones', 'Netflix', 'ocio', $start->copy()->addDays(4));
                $add("gym-{$key}", 'gasto', 29.9, 'principal', 'Gimnasio Demo', 'salud', $start->copy()->addDays(3));
            }
            for ($i = 0; $i < 14; $i++) {
                $date = $start->copy()->addDays(mt_rand(2, 27));
                if ($date->greaterThan($today)) {
                    continue;
                }
                [$concept, $category, $min, $max] = $expenses[mt_rand(0, count($expenses) - 1)];
                $wallet = in_array($category, ['ocio', 'restaurantes'], true) && mt_rand(0, 1) === 1 ? 'ocio' : 'principal';
                $add("gasto-{$key}-{$i}", 'gasto', mt_rand($min * 100, $max * 100) / 100, $wallet, $concept, $category, $date);
            }
        }
        $add('retirada-efectivo', 'gasto', 50, 'principal', 'Retirada cajero', 'otros_gastos', $today->copy()->subDays(10), ['transfer_id' => 'cajero']);
        $add('entrada-efectivo', 'ingreso', 50, 'metalico', 'Retirada cajero', 'otros_ingresos', $today->copy()->subDays(10), ['transfer_id' => 'cajero']);
        $add('bizum-cena', 'ingreso', 18.5, 'ocio', 'Bizum de Laura: cena', 'reembolsos', $today->copy()->subDays(5));

        $wallet = fn (string $id, string $name, int $order, array $data = []): array => ['id' => $id, 'id_propietario' => self::OWNER,
            'nombre' => $name, 'orden' => $order, 'saldo_acumulado' => $balances[$id], 'tipo_aportacion' => 'flat', 'valor_aportacion' => 0,
            'deuda_pendiente' => 0, ...$data];

        return ['format' => 'flowt-firestore-export', 'version' => 1, 'owner_uid' => self::OWNER,
            'exported_at' => Carbon::now('UTC')->toIso8601ZuluString(), 'collections' => [
                'huchas' => [
                    $wallet('principal', 'Principal', 0, ['es_principal' => true, 'tipo_aportacion' => 'resto']),
                    $wallet('ahorro', 'Ahorro', 1, ['valor_aportacion' => 300, 'objetivo' => 3000]),
                    $wallet('ocio', 'Ocio', 2, ['valor_aportacion' => 120]),
                    $wallet('suscripciones', 'Suscripciones', 3, ['es_suscripciones' => true]),
                    $wallet('metalico', 'Metálico', 4, ['es_metalico' => true]),
                ],
                'categorias' => [],
                'bancos' => [['id' => 'banco-demo', 'id_propietario' => self::OWNER, 'nombre' => 'Banco Demo']],
                'settings' => ['divisa' => 'EUR', 'inicio_periodo' => 'nomina', 'horas_semanales' => 40],
                'suscripciones' => [['id' => 'netflix', 'id_propietario' => self::OWNER, 'nombre' => 'Netflix', 'importe' => 12.99,
                    'mi_parte' => 12.99, 'frecuencia' => 'mensual', 'created_at' => $today->copy()->subMonths(4)->toIso8601ZuluString(),
                    'categoria' => 'streaming', 'color' => '#e50914', 'hucha_id' => 'suscripciones']],
                'movimientos' => $movements,
            ]];
    }

    /** @return array<string, mixed> */
    private function zenithExport(): array
    {
        mt_srand(20261206);
        $today = Carbon::now('UTC')->startOfDay();
        $monday = $today->copy()->startOfWeek();
        $days = [
            'torso' => ['Torso', [['bench-press', 'PRESS DE BANCA', 'PECHO', 'BARRA', 60], ['barbell-row', 'REMO CON BARRA', 'ESPALDA', 'BARRA', 50],
                ['overhead-press', 'PRESS MILITAR', 'HOMBROS', 'BARRA', 35], ['lat-pulldown', 'JALÓN AL PECHO', 'ESPALDA', 'MAQUINA', 45]]],
            'pierna' => ['Pierna', [['squat', 'SENTADILLA', 'PIERNAS', 'BARRA', 70], ['leg-press', 'PRENSA DE PIERNAS', 'PIERNAS', 'MAQUINA', 120],
                ['leg-curl', 'CURL FEMORAL', 'PIERNAS', 'MAQUINA', 35], ['calf-raise', 'ELEVACIÓN DE TALONES', 'PIERNAS', 'MAQUINA', 50]]],
        ];
        $routines = [];
        foreach ($days as $id => [$name, $exercises]) {
            $routines[] = ['id' => $id, 'userId' => self::OWNER, 'name' => $name, 'exercises' => array_map(fn (array $e): array => [
                'mainExerciseId' => $e[0], 'mainName' => $e[1], 'mainMuscle' => $e[2], 'mainType' => $e[3], 'alternatives' => [],
                'sets' => array_fill(0, 3, ['setType' => 'R', 'weight' => $e[4], 'reps' => 10, 'rpe' => 8, 'restSeconds' => 120])], $exercises)];
        }
        $workouts = [];
        $weights = [];
        for ($week = 6; $week >= 0; $week--) {
            foreach ([0 => 'torso', 2 => 'pierna', 4 => 'torso'] as $offset => $routine) {
                $date = $monday->copy()->subWeeks($week)->addDays($offset);
                if ($date->greaterThanOrEqualTo($today)) {
                    continue;
                }
                $progress = (6 - $week) * 2.5;
                $workouts[] = ['id' => "sesion-{$date->toDateString()}", 'userId' => self::OWNER, 'name' => $days[$routine][0],
                    'date' => $date->toDateString(), 'startTime' => '18:30', 'endTime' => '19:35', 'effortScale' => 'RPE',
                    'exercises' => array_map(fn (array $e): array => ['id' => $e[0], 'name' => $e[1], 'muscle' => $e[2], 'type' => $e[3],
                        'sets' => array_map(fn (int $set): array => ['setType' => 'R', 'weight' => $e[4] + $progress, 'reps' => 10 - $set,
                            'rpe' => 7 + $set, 'timestamp' => $date->copy()->setTime(18, 35 + $set * 3)->toIso8601ZuluString()], [0, 1, 2])],
                        $days[$routine][1])];
            }
            $cardio = $monday->copy()->subWeeks($week)->addDays(5);
            if ($cardio->lessThan($today)) {
                $workouts[] = ['id' => "cardio-{$cardio->toDateString()}", 'title' => 'Carrera suave', 'date' => $cardio->toDateString(),
                    'startTime' => '10:00', 'endTime' => '10:40', 'sessionType' => 'cardio',
                    'cardioStats' => ['type' => 'Correr', 'duration' => 40, 'distance' => round(6 + mt_rand(0, 150) / 100, 2), 'calories' => 420, 'heartRate' => 148]];
            }
            $weighDay = $monday->copy()->subWeeks($week);
            if ($weighDay->lessThan($today)) {
                $weights[] = ['id' => $weighDay->toDateString(), 'weight' => round(78.4 - (6 - $week) * 0.3, 1), 'time' => '07:30'];
            }
        }

        return ['format' => 'zenith-firestore-export', 'version' => 1, 'exported_at' => Carbon::now('UTC')->toIso8601ZuluString(), 'owner_uid' => self::OWNER,
            'collections' => [
                'user_settings' => ['id' => self::OWNER, 'unit' => 'kg', 'effortScale' => 'RPE', 'weeklyTarget' => 3, 'availableDays' => [1, 3, 5],
                    'notificationDays' => [], 'notificationEnabled' => false, 'notificationTime' => '18:00', 'height' => '178 cm',
                    'goal' => 'Ganar fuerza', 'targetWeight' => 76],
                'custom_exercises' => [],
                'routines' => $routines,
                'weekly_plan' => ['id' => self::OWNER, 'weeksCount' => 1, 'startDate' => $monday->toDateString(), 'manualActiveWeek' => 1,
                    'weeks' => ['0' => ['1' => 'torso', '3' => 'pierna', '5' => 'torso']]],
                'weekly_templates' => [],
                'workouts' => $workouts,
                'weight_entries' => $weights,
                'streak_protections' => [],
            ]];
    }
}

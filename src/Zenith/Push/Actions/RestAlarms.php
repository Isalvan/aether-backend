<?php

namespace Zenith\Push\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Platform\Applications\ApplicationAccess;
use Throwable;
use Zenith\Push\Models\RestAlarm;

/** Aviso de fin de descanso: uno pendiente por cuenta; programar otro sustituye al anterior. */
class RestAlarms
{
    public function __construct(private SendToDevices $send, private ApplicationAccess $access) {}

    public function schedule(string $userId, CarbonImmutable $fireAt, string $exerciseName, int $targetSeconds): RestAlarm
    {
        $now = CarbonImmutable::now()->utc()->format('Y-m-d H:i:s.uP');
        $saved = DB::selectOne(<<<'SQL'
            INSERT INTO zenith_rest_alarms (user_id, fire_at, exercise_name, target_seconds, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?)
            ON CONFLICT (user_id) DO UPDATE SET
                fire_at = EXCLUDED.fire_at,
                exercise_name = EXCLUDED.exercise_name,
                target_seconds = EXCLUDED.target_seconds,
                updated_at = EXCLUDED.updated_at
            RETURNING *
            SQL, [$userId, $fireAt->utc()->format('Y-m-d H:i:s.uP'), mb_substr(trim($exerciseName), 0, 120), $targetSeconds, $now, $now], false);

        return (new RestAlarm)->newFromBuilder((array) $saved);
    }

    public function cancel(string $userId): void
    {
        RestAlarm::query()->whereKey($userId)->delete();
    }

    /** Envía las alarmas vencidas. Cada una se reclama al borrarla, así que dos procesos no la envían dos veces. */
    public function sendDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $sent = 0;
        $due = DB::select('DELETE FROM zenith_rest_alarms WHERE user_id IN (SELECT user_id FROM zenith_rest_alarms WHERE fire_at <= ? ORDER BY fire_at LIMIT 100 FOR UPDATE SKIP LOCKED) RETURNING user_id, exercise_name, target_seconds',
            [$now->utc()->format('Y-m-d H:i:s.u')]);
        foreach ($due as $alarm) {
            // Caducan en segundos: a quien le han quitado Zenith se le descartan.
            if ($this->access->isBlocked((string) $alarm->user_id, (string) config('zenith.application_key'))) {
                continue;
            }
            try {
                $this->send->execute((string) $alarm->user_id, self::payload((string) $alarm->exercise_name, (int) $alarm->target_seconds));
                $sent++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $sent;
    }

    /** @return array<string, string> */
    public static function payload(string $exerciseName, int $targetSeconds): array
    {
        return [
            'title' => 'Descanso terminado',
            'body' => $exerciseName !== '' ? $exerciseName.' · '.self::formatRest($targetSeconds).' — a por la siguiente serie' : 'A por la siguiente serie',
            'url' => '/', 'tag' => 'zenith-rest',
        ];
    }

    /** Igual que formatRest de la aplicación: «1:30», «0:45». */
    public static function formatRest(int $seconds): string
    {
        $total = max(0, $seconds);

        return intdiv($total, 60).':'.str_pad((string) ($total % 60), 2, '0', STR_PAD_LEFT);
    }
}

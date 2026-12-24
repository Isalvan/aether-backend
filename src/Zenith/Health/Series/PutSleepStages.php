<?php

namespace Zenith\Health\Series;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;

/** Sustituye las fases del sueño que empiezan dentro de [from, to) por las que trae la sincronización. */
class PutSleepStages
{
    /**
     * @param  list<array{start: string, end: string, stage: string}>  $stages
     */
    public function execute(User $user, string $from, string $to, array $stages): int
    {
        $rows = [];
        foreach ($stages as $s) {
            $start = Carbon::parse($s['start'])->utc()->startOfSecond();
            $rows[$start->toISOString().'|'.$s['stage']] = ['user_id' => $user->id, 'start' => $start,
                'end' => Carbon::parse($s['end'])->utc()->startOfSecond(), 'stage' => $s['stage']];
        }
        $rows = array_values(array_filter($rows, fn (array $r): bool => $r['end']->gt($r['start'])));
        DB::transaction(function () use ($user, $from, $to, $rows): void {
            DB::table('zenith_health_sleep_stages')->where('user_id', $user->id)
                ->where('start', '>=', Carbon::parse($from)->utc())->where('start', '<', Carbon::parse($to)->utc())->delete();
            foreach (array_chunk($rows, 1000) as $chunk) {
                DB::table('zenith_health_sleep_stages')->upsert($chunk, ['user_id', 'start', 'stage'], ['end']);
            }
        });

        return count($rows);
    }
}

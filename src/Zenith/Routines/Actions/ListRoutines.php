<?php

namespace Zenith\Routines\Actions;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Zenith\Routines\Models\Routine;

class ListRoutines
{
    /** @return Collection<int, Routine> */
    public function execute(string $userId, string $status, bool $full = false): Collection
    {
        $query = Routine::query()->where('user_id', $userId)->withCount('slots');
        if ($full) {
            // Documentos completos de una vez (la app los necesita todos al arrancar).
            $query->with(['slots.options.exercise', 'slots.sets']);
        }
        $query->addSelect(['sets_count' => DB::table('zenith_routine_sets as sets')
            ->join('zenith_routine_slots as slots', 'slots.id', '=', 'sets.routine_slot_id')
            ->selectRaw('count(*)')->whereColumn('slots.routine_id', 'zenith_routines.id')]);
        if ($status !== 'all') {
            $query->where('is_active', $status === 'active');
        }

        return $query->orderBy('name')->orderBy('id')->get();
    }
}

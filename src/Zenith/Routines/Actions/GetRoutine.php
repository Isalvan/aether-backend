<?php

namespace Zenith\Routines\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Zenith\Routines\Exceptions\RoutineNotFound;
use Zenith\Routines\Models\Routine;

class GetRoutine
{
    public function execute(string $userId, string $id, bool $lock = false): Routine
    {
        if (! Str::isUuid($id)) {
            throw new RoutineNotFound;
        }
        $query = Routine::query()->where('user_id', $userId)->whereKey($id);
        if ($lock) {
            return $query->lockForUpdate()->first() ?? throw new RoutineNotFound;
        }

        // La lectura completa son varias consultas: el bloqueo compartido impide que un guardado simultáneo
        // (que bloquea la rutina para escribir) deje a medias el documento que se devuelve.
        return DB::transaction(function () use ($query): Routine {
            $routine = $query->sharedLock()->first() ?? throw new RoutineNotFound;

            return $routine->load(['slots.options.exercise', 'slots.sets']);
        });
    }
}

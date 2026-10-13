<?php

namespace Zenith\Routines\Actions;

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
            $query->lockForUpdate();
        } else {
            $query->with(['slots.options.exercise', 'slots.sets']);
        }

        return $query->first() ?? throw new RoutineNotFound;
    }
}

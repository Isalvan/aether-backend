<?php

namespace Zenith\Routines\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Routines\Models\Routine;

class SetRoutineActive
{
    public function __construct(private GetRoutine $get) {}

    public function execute(User $user, string $id, bool $active): Routine
    {
        return DB::transaction(function () use ($user, $id, $active): Routine {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $routine = $this->get->execute($user->id, $id, true);
            $routine->is_active = $active;
            $routine->save();

            return $routine->load(['slots.options.exercise', 'slots.sets']);
        });
    }
}

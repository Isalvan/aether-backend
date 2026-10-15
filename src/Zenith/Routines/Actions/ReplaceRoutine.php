<?php

namespace Zenith\Routines\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Routines\Exceptions\RoutineVersionConflict;
use Zenith\Routines\Models\Routine;

class ReplaceRoutine
{
    public function __construct(private GetRoutine $get, private SaveRoutineDocument $save) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, string $id, array $data): Routine
    {
        return DB::transaction(function () use ($user, $id, $data): Routine {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $routine = $this->get->execute($user->id, $id, true);
            if ($data['version'] !== $routine->version) {
                throw new RoutineVersionConflict($routine->version);
            }

            return $this->save->execute($routine, $data, true);
        });
    }
}

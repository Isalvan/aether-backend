<?php

namespace Zenith\Routines\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Zenith\Routines\Models\Routine;

class CreateRoutine
{
    public function __construct(private SaveRoutineDocument $save, private EnsureRoutineLimit $limit, private RecordAuditEntry $audit) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, array $data): Routine
    {
        return DB::transaction(function () use ($user, $data): Routine {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->limit->execute($user->id);
            $routine = new Routine(['name' => $data['name'], 'notes' => $data['notes'] ?? null]);
            $routine->user_id = $user->id;
            $routine->save();
            $routine = $this->save->execute($routine, $data, false);
            $this->audit->execute('zenith.routine.created', $user, $routine);

            return $routine;
        });
    }
}

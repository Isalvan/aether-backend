<?php

namespace Zenith\Routines\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class DeleteRoutine
{
    public function __construct(private GetRoutine $get, private RecordAuditEntry $audit) {}

    public function execute(User $user, string $id): void
    {
        DB::transaction(function () use ($user, $id): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $routine = $this->get->execute($user->id, $id, true);
            $routine->delete();
            $this->audit->execute('zenith.routine.deleted', $user, $routine);
        });
    }
}

<?php

namespace Zenith\Routines\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Zenith\Routines\Models\Routine;
use Zenith\Shared\Support\ClientKey;

class CreateRoutine
{
    public function __construct(private SaveRoutineDocument $save, private EnsureRoutineLimit $limit, private RecordAuditEntry $audit) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, array $data): Routine
    {
        return DB::transaction(function () use ($user, $data): Routine {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $requested = ClientKey::requested($data);
            $already = ClientKey::existing(Routine::class, 'user_id', $user->id, $requested);
            if ($already !== null) {
                return $already->load(['slots.options.exercise', 'slots.sets']);
            }
            $clientId = $data['client_id'] ?? null;
            if (is_string($clientId) && $clientId !== '') {
                // Reintento de un alta hecha sin conexión: se devuelve la rutina ya creada.
                $existing = Routine::withTrashed()->where('user_id', $user->id)->where('client_id', $clientId)->first();
                if ($existing !== null) {
                    return $existing->load(['slots.options.exercise', 'slots.sets']);
                }
            }
            $this->limit->execute($user->id);
            $routine = new Routine(['name' => $data['name'], 'notes' => $data['notes'] ?? null]);
            $routine->user_id = $user->id;
            if ($requested !== null) {
                $routine->id = $requested;
            }
            $routine->client_id = is_string($clientId) && $clientId !== '' ? $clientId : null;
            $routine->save();
            $routine = $this->save->execute($routine, $data, false);
            $this->audit->execute('zenith.routine.created', $user, $routine);

            return $routine;
        });
    }
}

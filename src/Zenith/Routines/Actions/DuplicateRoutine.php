<?php

namespace Zenith\Routines\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Zenith\Routines\Models\Routine;
use Zenith\Routines\Models\RoutineSet;
use Zenith\Routines\Models\RoutineSlot;
use Zenith\Routines\Models\RoutineSlotOption;

class DuplicateRoutine
{
    public function __construct(private GetRoutine $get, private EnsureRoutineLimit $limit, private RecordAuditEntry $audit) {}

    public function execute(User $user, string $id): Routine
    {
        return DB::transaction(function () use ($user, $id): Routine {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $source = $this->get->execute($user->id, $id, true)->load(['slots.options', 'slots.sets']);
            $this->limit->execute($user->id);
            $copy = new Routine(['name' => mb_substr($source->name.' (copia)', 0, 160), 'notes' => $source->notes]);
            $copy->user_id = $user->id;
            $copy->rest = $source->rest;
            $copy->save();
            // A copy preserves every option, including archived exercises already in the source.
            foreach ($source->slots as $sourceSlot) {
                $slot = new RoutineSlot(['notes' => $sourceSlot->notes]);
                $slot->routine_id = $copy->id;
                $slot->position = $sourceSlot->position;
                $slot->save();
                foreach ($sourceSlot->options as $sourceOption) {
                    $option = new RoutineSlotOption;
                    $option->routine_slot_id = $slot->id;
                    $option->exercise_id = $sourceOption->exercise_id;
                    $option->position = $sourceOption->position;
                    $option->save();
                }
                foreach ($sourceSlot->sets as $sourceSet) {
                    $set = new RoutineSet($sourceSet->only(RoutineSet::FIELDS));
                    $set->routine_slot_id = $slot->id;
                    $set->position = $sourceSet->position;
                    $set->save();
                }
            }
            $this->audit->execute('zenith.routine.created', $user, $copy);

            return $copy->load(['slots.options.exercise', 'slots.sets']);
        });
    }
}

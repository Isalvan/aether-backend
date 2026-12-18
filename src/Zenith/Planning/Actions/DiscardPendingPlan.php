<?php

namespace Zenith\Planning\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;

class DiscardPendingPlan
{
    public function __construct(private PlanVersions $versions, private GetPlan $get, private EffectivePlan $effectivePlan) {}

    /** Descarta el cambio que aún no ha entrado en vigor y su versión; uno que ya llegó no se puede descartar. */
    public function execute(User $user): void
    {
        DB::transaction(function () use ($user): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $today = $this->get->today($user->id);
            $this->effectivePlan->resolveLocked($user->id, $today);
            $pending = $this->versions->pending($user->id);
            if ($pending === null || $pending->effective_from->toDateString() <= $today) {
                return;
            }
            $this->versions->forget($user->id, $pending->effective_from->toDateString());
            $pending->forceDelete();
        });
    }
}

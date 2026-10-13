<?php

namespace Zenith\Routines\Actions;

use Zenith\Routines\Models\Routine;
use Zenith\Shared\Exceptions\ZenithException;

class EnsureRoutineLimit
{
    public function execute(string $userId): void
    {
        if (Routine::query()->where('user_id', $userId)->count() >= config('zenith.max_routines')) {
            throw ZenithException::invalid('name', 'Se ha alcanzado el límite de rutinas.');
        }
    }
}

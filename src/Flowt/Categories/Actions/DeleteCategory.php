<?php

namespace Flowt\Categories\Actions;

use Platform\Identity\Models\User;

class DeleteCategory
{
    public function __construct(private CategoryMutation $mutation) {}

    public function execute(User $user, string $id): void
    {
        $this->mutation->execute($user, function () use ($user, $id): void {
            $this->mutation->find($user, $id)->delete();
        });
    }
}

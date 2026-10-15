<?php

namespace Flowt\Categories\Actions;

use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class DeleteCategory
{
    public function __construct(private CategoryMutation $mutation) {}

    public function execute(User $user, string $id): void
    {
        $this->mutation->execute($user, function () use ($user, $id): void {
            $category = $this->mutation->find($user, $id);
            $category->delete();
            app(NotifyChange::class)->execute($user->id, 'flowt', 'categories', 'deleted', [$category->id]);
        });
    }
}

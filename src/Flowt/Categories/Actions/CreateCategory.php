<?php

namespace Flowt\Categories\Actions;

use Flowt\Categories\Exceptions\CategoryException;
use Flowt\Categories\Models\Category;
use Platform\Identity\Models\User;

class CreateCategory
{
    public function __construct(private CategoryMutation $mutation) {}

    /** @param array<string, mixed> $attributes */
    public function execute(User $user, array $attributes): Category
    {
        return $this->mutation->execute($user, function () use ($user, $attributes): Category {
            if (Category::query()->where('user_id', $user->id)->count() >= config('flowt.max_custom_categories')) {
                throw CategoryException::field('label', 'Se ha alcanzado el límite de categorías.');
            }
            $attributes['label'] = trim($attributes['label']);
            $this->mutation->validateLabel($user, $attributes['label']);

            return Category::query()->create([...$attributes, 'user_id' => $user->id]);
        });
    }
}

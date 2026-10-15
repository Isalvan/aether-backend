<?php

namespace Flowt\Categories\Actions;

use Flowt\Categories\Exceptions\CategoryException;
use Flowt\Categories\Models\Category;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class CreateCategory
{
    public function __construct(private CategoryMutation $mutation) {}

    /**
     * historicalImport admite el volumen de categorías de una exportación existente.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function execute(User $user, array $attributes, bool $historicalImport = false): Category
    {
        return $this->mutation->execute($user, function () use ($user, $attributes, $historicalImport): Category {
            if (! $historicalImport && Category::query()->where('user_id', $user->id)->count() >= config('flowt.max_custom_categories')) {
                throw CategoryException::field('label', 'Se ha alcanzado el límite de categorías.');
            }
            $attributes['label'] = trim($attributes['label']);
            $this->mutation->validateLabel($user, $attributes['label']);

            $category = Category::query()->create([...$attributes, 'user_id' => $user->id]);
            app(NotifyChange::class)->execute($user->id, 'flowt', 'categories', 'created', [$category->id]);

            return $category;
        });
    }
}

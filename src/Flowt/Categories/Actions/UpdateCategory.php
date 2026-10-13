<?php

namespace Flowt\Categories\Actions;

use Flowt\Categories\Exceptions\CategoryException;
use Flowt\Categories\Models\Category;
use Flowt\Transactions\Models\Transaction;
use Platform\Identity\Models\User;

class UpdateCategory
{
    public function __construct(private CategoryMutation $mutation) {}

    /** @param array<string, mixed> $attributes */
    public function execute(User $user, string $id, array $attributes): Category
    {
        return $this->mutation->execute($user, function () use ($user, $id, $attributes): Category {
            $category = $this->mutation->find($user, $id);
            if (isset($attributes['label'])) {
                $attributes['label'] = trim($attributes['label']);
                $this->mutation->validateLabel($user, $attributes['label'], $id);
            }
            if (isset($attributes['kind']) && $attributes['kind'] !== $category->kind &&
                Transaction::query()->where('user_id', $user->id)->where('category_id', $id)->exists()) {
                throw CategoryException::field('kind', 'No se puede cambiar el tipo de una categoría usada en movimientos.');
            }
            $category->update($attributes);

            return $category;
        });
    }
}

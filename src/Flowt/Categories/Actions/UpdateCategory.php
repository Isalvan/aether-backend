<?php

namespace Flowt\Categories\Actions;

use Flowt\Categories\Exceptions\CategoryException;
use Flowt\Categories\Models\Category;
use Flowt\Transactions\Models\Transaction;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class UpdateCategory
{
    public function __construct(private CategoryMutation $mutation) {}

    /**
     * historicalImport permite reproducir el tipo vigente de una categoría de origen.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function execute(User $user, string $id, array $attributes, bool $historicalImport = false): Category
    {
        return $this->mutation->execute($user, function () use ($user, $id, $attributes, $historicalImport): Category {
            $category = $this->mutation->find($user, $id);
            if (isset($attributes['label'])) {
                $attributes['label'] = trim($attributes['label']);
                $this->mutation->validateLabel($user, $attributes['label'], $id);
            }
            if (! $historicalImport && isset($attributes['kind']) && $attributes['kind'] !== $category->kind &&
                Transaction::query()->where('user_id', $user->id)->where('category_id', $id)->exists()) {
                throw CategoryException::field('kind', 'No se puede cambiar el tipo de una categoría usada en movimientos.');
            }
            $category->update($attributes);

            app(NotifyChange::class)->execute($user->id, 'flowt', 'categories', 'updated', [$category->id]);

            return $category;
        });
    }
}

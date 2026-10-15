<?php

namespace Flowt\Categories\Actions;

use Closure;
use Flowt\Categories\Exceptions\CategoryException;
use Flowt\Categories\Models\Category;
use Flowt\Wallets\Actions\WalletMutation;
use Illuminate\Database\QueryException;
use Platform\Identity\Models\User;

class CategoryMutation
{
    public function __construct(private WalletMutation $walletMutation) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public function execute(User $user, Closure $change): mixed
    {
        try {
            return $this->walletMutation->execute($user, fn () => $change());
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23505' && str_contains($exception->getMessage(), 'flowt_categories_user_label_index')) {
                throw CategoryException::field('label', 'Ya existe una categoría con esta etiqueta.');
            }

            throw $exception;
        }
    }

    public function find(User $user, string $id): Category
    {
        $category = Category::query()->visibleTo($user->id)->whereKey($id)->lockForUpdate()->first()
            ?? throw new CategoryException('Categoría no encontrada.', 404);
        if ($category->isSystem()) {
            throw new CategoryException('Las categorías del sistema no se pueden modificar.', 403);
        }

        return $category;
    }

    public function validateLabel(User $user, string $label, ?string $except = null): void
    {
        if (Category::query()->where('user_id', $user->id)->whereRaw('LOWER(label) = LOWER(?)', [$label])
            ->when($except !== null, fn ($query) => $query->where('id', '!=', $except))->exists()) {
            throw CategoryException::field('label', 'Ya existe una categoría con esta etiqueta.');
        }
    }
}

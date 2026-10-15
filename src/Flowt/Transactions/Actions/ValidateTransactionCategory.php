<?php

namespace Flowt\Transactions\Actions;

use Flowt\Categories\Models\Category;
use Flowt\Transactions\Exceptions\CategoryNotApplicable;
use Flowt\Transactions\Models\Transaction;

class ValidateTransactionCategory
{
    /** Se ejecuta dentro de la transacción del caso de uso. */
    public function execute(string $userId, string $kind, ?string $categoryId): void
    {
        if ($categoryId === null) {
            return;
        }

        if ($kind === Transaction::KIND_TRANSFER) {
            throw new CategoryNotApplicable;
        }

        // Serializa el uso con la edición/eliminación de la categoría.
        $category = Category::query()->visibleTo($userId)->whereKey($categoryId)->lockForUpdate()->first();
        if ($category === null || ! $category->appliesTo($kind)) {
            throw new CategoryNotApplicable;
        }
    }
}

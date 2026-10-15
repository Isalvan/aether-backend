<?php

namespace Flowt\Imports\Collections;

use Flowt\Categories\Actions\CreateCategory;
use Flowt\Categories\Actions\UpdateCategory;
use Flowt\Categories\Models\Category;
use Flowt\Imports\ImportContext;
use Flowt\Imports\ImportSkipped;
use Flowt\Imports\SourceValue;

class CategoryImporter
{
    public function __construct(private CreateCategory $create, private UpdateCategory $update) {}

    public function execute(ImportContext $context): void
    {
        foreach ($context->documents('categorias') as $id => $document) {
            try {
                if (preg_match('/^custom_[0-9a-fA-F]{64}$/D', $id) !== 1) {
                    throw new ImportSkipped('categoria_id_invalido');
                }
                $kind = match ($document['tipo'] ?? null) {
                    'gasto' => 'expense', 'ingreso' => 'income', 'ambos' => 'both', default => throw new ImportSkipped('categoria_tipo_invalido'),
                };
                $label = SourceValue::text($document['label'] ?? null, 50);
                $mapping = $context->mapping('categorias', $id);
                $category = $mapping === null ? new Category : Category::withTrashed()->where('user_id', $context->user->id)
                    ->whereKey($mapping->getAttribute('target_id'))->firstOrFail();
                if ($context->unchanged($mapping, $document) && ! $category->trashed()) {
                    $context->report->count('categorias', 'unchanged');

                    continue;
                }
                if (Category::query()->where('user_id', $context->user->id)->whereRaw('LOWER(label) = LOWER(?)', [$label])
                    ->when($category->exists, fn ($query) => $query->where('id', '!=', $category->id))->exists()) {
                    throw new ImportSkipped('categoria_etiqueta_duplicada');
                }
                $new = ! $category->exists;
                $restoring = $category->trashed();
                $category->fill(['user_id' => $context->user->id, 'label' => $label, 'kind' => $kind]);
                $category->deleted_at = null;
                if ($new) {
                    $category = $this->create->execute($context->user, ['label' => $label, 'kind' => $kind], historicalImport: true);
                } elseif ($restoring) {
                    $category->save();
                } else {
                    $category = $this->update->execute($context->user, $category->id, ['label' => $label, 'kind' => $kind], historicalImport: true);
                }
                $context->remember('categorias', $id, $document, $category);
                $context->report->count('categorias', $new ? 'created' : 'updated');
            } catch (ImportSkipped $exception) {
                $context->report->skip('categorias', $id, $exception->getMessage());
            }
        }
    }
}

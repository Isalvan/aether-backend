<?php

namespace Flowt\Categories\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Categoría de movimientos. Las del sistema (user_id nulo, con código estable) son comunes a todas
 * las cuentas y no se modifican; las propias pertenecen a una cuenta.
 *
 * @property string $id
 * @property string|null $user_id
 * @property string|null $code
 * @property string $label
 * @property string $kind
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Category extends Model
{
    use HasUuidV7;
    use SoftDeletes;

    public const KINDS = ['expense', 'income', 'both'];

    protected $table = 'flowt_categories';

    protected $fillable = ['user_id', 'label', 'kind'];

    public function isSystem(): bool
    {
        return $this->user_id === null;
    }

    /** Indica si la categoría sirve para un movimiento de ese tipo (income o expense). */
    public function appliesTo(string $transactionKind): bool
    {
        return $this->kind === 'both' || $this->kind === $transactionKind;
    }

    /**
     * Categorías que una cuenta puede usar: las del sistema y las suyas.
     *
     * @param  Builder<Category>  $query
     */
    public function scopeVisibleTo(Builder $query, string $userId): void
    {
        $query->where(function (Builder $query) use ($userId): void {
            $query->whereNull('user_id')->orWhere('user_id', $userId);
        });
    }
}

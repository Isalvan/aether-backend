<?php

namespace Flowt\Transactions\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Aviso descartado por el usuario: un posible duplicado (se guarda en las dos direcciones)
 * o una propuesta de compensación de un ingreso (transaction_id es el ingreso).
 *
 * @property string $id
 * @property string $user_id
 * @property string $kind
 * @property string $transaction_id
 * @property string $other_transaction_id
 * @property Carbon $created_at
 */
class TransactionDismissal extends Model
{
    use HasUuidV7;

    public const KIND_DUPLICATE = 'duplicate';

    public const KIND_COMPENSATION = 'compensation';

    /** Igual que la aplicación Flowt: un ingreso guarda como mucho 200 propuestas descartadas, las más recientes. */
    public const MAX_COMPENSATIONS = 200;

    public const UPDATED_AT = null;

    protected $table = 'flowt_transaction_dismissals';

    protected $fillable = ['user_id', 'kind', 'transaction_id', 'other_transaction_id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}

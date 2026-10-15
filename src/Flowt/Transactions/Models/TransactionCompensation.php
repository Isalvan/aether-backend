<?php

namespace Flowt\Transactions\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Parte de un ingreso que cubre parte de un gasto. No mueve dinero entre carteras.
 * Solo cuenta mientras los dos movimientos sigan contabilizados.
 *
 * @property string $id
 * @property string $user_id
 * @property string $income_transaction_id
 * @property string $expense_transaction_id
 * @property int $amount_minor
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class TransactionCompensation extends Model
{
    use HasUuidV7;

    protected $table = 'flowt_transaction_compensations';

    protected $fillable = ['user_id', 'income_transaction_id', 'expense_transaction_id', 'amount_minor'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }

    /** @return BelongsTo<Transaction, $this> */
    public function income(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'income_transaction_id');
    }

    /** @return BelongsTo<Transaction, $this> */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'expense_transaction_id');
    }
}

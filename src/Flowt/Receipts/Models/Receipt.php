<?php

namespace Flowt\Receipts\Models;

use Flowt\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Detalle de ticket de un gasto propio. El importe del gasto sigue siendo el total pagado;
 * el reparto entre personas es informativo y no mueve saldos.
 *
 * @property string $id
 * @property string $user_id
 * @property string $transaction_id
 * @property string $merchant
 * @property list<array{description: string, quantity: float|int, amount_minor: int, people: list<int>}> $lines
 * @property list<array{name: string, is_me: bool, amount_minor: int}>|null $people
 * @property Carbon|null $scanned_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Receipt extends Model
{
    use HasUuidV7;

    protected $table = 'flowt_receipts';

    protected $fillable = ['user_id', 'transaction_id', 'merchant', 'lines', 'people', 'scanned_at'];

    protected function casts(): array
    {
        return ['lines' => 'array', 'people' => 'array', 'scanned_at' => 'datetime'];
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}

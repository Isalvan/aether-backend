<?php

namespace Flowt\Transactions\Models;

use Flowt\Wallets\Models\Wallet;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;
use Platform\System\Traits\HasUuidV7;

/**
 * Asiento: efecto con signo de un movimiento sobre una cartera. Es inmutable.
 *
 * @property string $id
 * @property string $transaction_id
 * @property string $user_id
 * @property string $wallet_id
 * @property int $amount_minor
 * @property Carbon $created_at
 */
class TransactionEntry extends Model
{
    use HasUuidV7;

    public const UPDATED_AT = null;

    protected $table = 'flowt_transaction_entries';

    protected $fillable = ['transaction_id', 'user_id', 'wallet_id', 'amount_minor'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Los asientos no se modifican.'));
        static::deleting(fn () => throw new LogicException('Los asientos no se eliminan.'));
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /** @return BelongsTo<Wallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class)->withTrashed();
    }
}

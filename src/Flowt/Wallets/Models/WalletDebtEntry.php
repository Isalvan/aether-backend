<?php

namespace Flowt\Wallets\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;
use Platform\System\Traits\HasUuidV7;

/**
 * Apunte de deuda entre carteras: préstamo (importe positivo) o devolución (negativo), ligado al
 * movimiento que lo produjo. Es inmutable; lo pendiente lo calcula WalletDebts.
 *
 * @property string $id
 * @property string $user_id
 * @property string $borrower_wallet_id
 * @property string $lender_wallet_id
 * @property string $transaction_id
 * @property int $amount_minor
 * @property Carbon $created_at
 */
class WalletDebtEntry extends Model
{
    use HasUuidV7;

    public const UPDATED_AT = null;

    protected $table = 'flowt_wallet_debt_entries';

    protected $fillable = ['user_id', 'borrower_wallet_id', 'lender_wallet_id', 'transaction_id', 'amount_minor'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Los apuntes de deuda no se modifican.'));
        static::deleting(fn () => throw new LogicException('Los apuntes de deuda no se eliminan.'));
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }
}

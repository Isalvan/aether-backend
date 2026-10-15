<?php

namespace Flowt\Wallets\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;
use Platform\System\Traits\HasUuidV7;

/**
 * Registro de que un movimiento aplicó la aportación extra de una cartera en un mes (AAAA-MM).
 *
 * @property string $id
 * @property string $user_id
 * @property string $wallet_id
 * @property string $month
 * @property string $transaction_id
 * @property Carbon $created_at
 */
class WalletExtraApplication extends Model
{
    use HasUuidV7;

    public const UPDATED_AT = null;

    protected $table = 'flowt_wallet_extra_applications';

    protected $fillable = ['user_id', 'wallet_id', 'month', 'transaction_id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las aplicaciones de aportación extra no se modifican.'));
        static::deleting(fn () => throw new LogicException('Las aplicaciones de aportación extra no se eliminan.'));
    }
}

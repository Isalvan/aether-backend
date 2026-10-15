<?php

namespace Flowt\Subscriptions\Models;

use Flowt\Wallets\Models\Wallet;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Suscripción periódica del usuario. Los importes derivados (equivalente mensual, próximo cobro)
 * no se guardan: se calculan.
 *
 * @property string $id
 * @property string $user_id
 * @property string|null $wallet_id
 * @property string $name
 * @property int $total_amount_minor
 * @property int|null $user_amount_minor
 * @property string $currency
 * @property string $frequency
 * @property Carbon $start_date
 * @property int $payment_day
 * @property string $category
 * @property string $color
 * @property bool $is_active
 * @property Carbon|null $cancel_effective_date
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Wallet|null $wallet
 */
class Subscription extends Model
{
    use HasUuidV7;
    use SoftDeletes;

    /** Meses entre cobros de cada frecuencia. */
    public const FREQUENCY_MONTHS = ['monthly' => 1, 'quarterly' => 3, 'semiannual' => 6, 'annual' => 12];

    public const CATEGORIES = ['streaming', 'musica', 'software', 'gaming', 'fitness', 'noticias', 'otros'];

    public const DEFAULT_COLOR = '#8b5cf6';

    protected $table = 'flowt_subscriptions';

    protected $fillable = [
        'user_id', 'wallet_id', 'name', 'total_amount_minor', 'user_amount_minor', 'currency', 'frequency',
        'start_date', 'payment_day', 'category', 'color', 'is_active', 'cancel_effective_date',
    ];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'total_amount_minor' => 'integer',
            'user_amount_minor' => 'integer',
            'start_date' => 'date:Y-m-d',
            'payment_day' => 'integer',
            'is_active' => 'boolean',
            'cancel_effective_date' => 'date:Y-m-d',
        ];
    }

    /** Lo que paga realmente el usuario en cada cobro: su parte si la comparte, o el total. */
    public function userAmountMinor(): int
    {
        return $this->user_amount_minor ?? $this->total_amount_minor;
    }

    /** @return BelongsTo<Wallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class)->withTrashed();
    }
}

<?php

namespace Automation\Penalties\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property Carbon $week_start
 * @property int $unit
 * @property Carbon|null $missed_date
 * @property int $amount_minor
 * @property string $currency
 * @property string|null $source_wallet_id
 * @property string|null $target_wallet_id
 * @property string $status
 * @property string|null $rejection_reason
 * @property string|null $transaction_id
 * @property Carbon|null $requested_at
 * @property Carbon|null $posted_at
 * @property Carbon|null $refund_requested_at
 * @property Carbon|null $refunded_at
 */
class Penalty extends Model
{
    use HasUuidV7;

    public const REQUESTED = 'requested';

    public const POSTED = 'posted';

    public const REFUND_REQUESTED = 'refund_requested';

    public const REFUNDED = 'refunded';

    public const REJECTED = 'rejected';

    public const SKIPPED = 'skipped';

    /** Ya cobrada por el worker antiguo: ocupa la unidad, sin movimiento propio. */
    public const IMPORTED = 'imported';

    protected $table = 'automation_penalties';

    protected $fillable = ['user_id', 'week_start', 'unit', 'missed_date', 'amount_minor', 'currency', 'source_wallet_id', 'target_wallet_id', 'status', 'rejection_reason', 'transaction_id', 'requested_at', 'posted_at', 'refund_requested_at', 'refunded_at'];

    protected function casts(): array
    {
        return ['week_start' => 'date', 'unit' => 'integer', 'missed_date' => 'date', 'amount_minor' => 'integer', 'requested_at' => 'datetime', 'posted_at' => 'datetime', 'refund_requested_at' => 'datetime', 'refunded_at' => 'datetime'];
    }
}

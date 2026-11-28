<?php

namespace Flowt\Wallets\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Cartera (hucha) de Flowt. Su saldo no se guarda: lo calcula WalletBalances a partir de los asientos.
 *
 * @property string $id
 * @property string $user_id
 * @property string $name
 * @property string $currency
 * @property string $wallet_type
 * @property string $allocation_type
 * @property int|null $fixed_allocation_minor
 * @property int|null $allocation_basis_points
 * @property int|null $goal_amount_minor
 * @property bool $cap_at_goal
 * @property int $sort_order
 * @property bool $is_active
 * @property string|null $top_up_source_wallet_id
 * @property int|null $top_up_target_minor
 * @property int|null $extra_allocation_minor
 * @property list<int>|null $extra_allocation_months
 * @property int|null $debt_installment_minor
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Wallet extends Model
{
    use HasUuidV7;
    use SoftDeletes;

    public const TYPES = ['standard', 'primary', 'subscriptions', 'cash', 'internal'];

    /** Tipos de los que solo puede haber una cartera activa por usuario y divisa. */
    public const UNIQUE_TYPES = ['primary', 'subscriptions'];

    public const ALLOCATION_TYPES = ['fixed', 'percentage', 'remainder', 'none'];

    protected $table = 'flowt_wallets';

    protected $fillable = [
        'user_id', 'name', 'currency', 'wallet_type', 'allocation_type', 'fixed_allocation_minor',
        'allocation_basis_points', 'goal_amount_minor', 'cap_at_goal', 'sort_order', 'is_active',
        'top_up_source_wallet_id', 'top_up_target_minor', 'extra_allocation_minor', 'extra_allocation_months',
        'debt_installment_minor',
    ];

    protected $attributes = [
        'wallet_type' => 'standard',
        'allocation_type' => 'none',
        'cap_at_goal' => false,
        'sort_order' => 0,
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'fixed_allocation_minor' => 'integer',
            'allocation_basis_points' => 'integer',
            'goal_amount_minor' => 'integer',
            'cap_at_goal' => 'boolean',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'top_up_target_minor' => 'integer',
            'extra_allocation_minor' => 'integer',
            'extra_allocation_months' => 'array',
            'debt_installment_minor' => 'integer',
        ];
    }
}

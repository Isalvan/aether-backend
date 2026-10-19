<?php

namespace Flowt\Penalties\Models;

use Illuminate\Database\Eloquent\Model;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $penalty_id
 * @property string $user_id
 * @property string|null $transaction_id
 * @property string $status
 * @property string|null $rejection_reason
 */
class PenaltyTransaction extends Model
{
    use HasUuidV7;

    protected $table = 'flowt_penalty_transactions';

    protected $fillable = ['penalty_id', 'user_id', 'transaction_id', 'status', 'rejection_reason'];
}

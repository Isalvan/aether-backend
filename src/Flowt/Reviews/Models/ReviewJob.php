<?php

namespace Flowt\Reviews\Models;

use Flowt\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Revisión pendiente de un movimiento llegado por correo. Se abre cuando el correo termina de procesarse.
 *
 * @property string $id
 * @property string $user_id
 * @property string $transaction_id
 * @property string|null $bank_email_id
 * @property string $state
 * @property int $attempts
 * @property Carbon|null $next_attempt_at
 * @property string|null $last_error
 * @property string|null $question_id
 * @property string|null $user_answer
 * @property string|null $review_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ReviewJob extends Model
{
    use HasUuidV7;

    public const OPEN_STATES = ['pending', 'retryable_error', 'waiting_evidence'];

    protected $table = 'flowt_review_jobs';

    protected $fillable = ['user_id', 'transaction_id', 'bank_email_id', 'state', 'attempts', 'next_attempt_at', 'last_error', 'question_id', 'user_answer', 'review_id'];

    protected $attributes = ['state' => 'pending', 'attempts' => 0];

    protected function casts(): array
    {
        return ['attempts' => 'integer', 'next_attempt_at' => 'datetime'];
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}

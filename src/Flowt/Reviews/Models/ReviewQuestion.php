<?php

namespace Flowt\Reviews\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Pregunta agrupada al usuario sobre uno o varios movimientos que la revisión no puede decidir sola.
 *
 * @property string $id
 * @property string $user_id
 * @property string $client_id
 * @property string $question
 * @property list<string> $transaction_ids
 * @property string $state
 * @property string|null $answer
 * @property Carbon|null $resolved_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ReviewQuestion extends Model
{
    use HasUuidV7;

    protected $table = 'flowt_review_questions';

    protected $fillable = ['user_id', 'client_id', 'question', 'transaction_ids', 'state', 'answer', 'resolved_at'];

    protected $attributes = ['state' => 'open'];

    protected function casts(): array
    {
        return ['transaction_ids' => 'array', 'resolved_at' => 'datetime'];
    }
}

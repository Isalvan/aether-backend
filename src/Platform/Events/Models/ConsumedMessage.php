<?php

namespace Platform\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $message_id
 * @property string $consumer
 * @property Carbon $processed_at
 */
class ConsumedMessage extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $fillable = ['message_id', 'consumer', 'processed_at'];

    protected function casts(): array
    {
        return ['processed_at' => 'datetime'];
    }
}

<?php

namespace Platform\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $event_name
 * @property int $event_version
 * @property string $producer
 * @property string $aggregate_type
 * @property string $aggregate_id
 * @property string|null $user_id
 * @property string $correlation_id
 * @property array<string, mixed> $payload
 * @property Carbon $occurred_at
 * @property Carbon $available_at
 * @property Carbon|null $published_at
 * @property int $attempts
 * @property string|null $last_error
 */
class OutboxMessage extends Model
{
    use HasUuidV7;

    public const STATUS_PENDING = 'pending';

    public const STATUS_RETRYING = 'retrying';

    public const STATUS_PUBLISHED = 'published';

    public $timestamps = false;

    protected $fillable = [
        'event_name',
        'event_version',
        'producer',
        'aggregate_type',
        'aggregate_id',
        'user_id',
        'correlation_id',
        'payload',
        'occurred_at',
        'available_at',
    ];

    protected function casts(): array
    {
        return [
            'event_version' => 'integer',
            'payload' => 'array',
            'occurred_at' => 'datetime',
            'available_at' => 'datetime',
            'published_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function status(): string
    {
        if ($this->published_at !== null) {
            return self::STATUS_PUBLISHED;
        }

        return $this->attempts > 0 ? self::STATUS_RETRYING : self::STATUS_PENDING;
    }
}

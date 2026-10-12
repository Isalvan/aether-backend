<?php

namespace Platform\Notifications\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Platform\Applications\Models\Application;
use Platform\Identity\Models\User;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property string|null $application_id
 * @property string $type
 * @property string $title
 * @property string $body
 * @property string|null $action_url
 * @property array<string, mixed> $context
 * @property Carbon|null $read_at
 * @property Carbon $created_at
 * @property Carbon|null $expires_at
 * @property-read Application|null $application
 */
class Notification extends Model
{
    use HasUuidV7;

    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'application_id',
        'type',
        'title',
        'body',
        'action_url',
        'context',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'read_at' => 'datetime',
            'created_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }
}

<?php

namespace Platform\Audit\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;
use Platform\Identity\Models\User;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string|null $actor_user_id
 * @property string $actor_type
 * @property string $action
 * @property string|null $target_type
 * @property string|null $target_id
 * @property string $result
 * @property array<string, mixed> $metadata
 * @property string|null $ip_address
 * @property Carbon $created_at
 */
class AuditEntry extends Model
{
    use HasUuidV7;

    public const UPDATED_AT = null;

    public const ACTOR_USER = 'user';

    public const ACTOR_SYSTEM = 'system';

    public const RESULT_SUCCESS = 'success';

    public const RESULT_FAILURE = 'failure';

    protected $fillable = [
        'actor_user_id',
        'actor_type',
        'action',
        'target_type',
        'target_id',
        'result',
        'metadata',
        'ip_address',
    ];

    protected static function booted(): void
    {
        // El registro de auditoría es inmutable: solo se añaden entradas.
        static::updating(fn () => throw new LogicException('Las entradas de auditoría no se modifican.'));
        static::deleting(fn () => throw new LogicException('Las entradas de auditoría no se eliminan.'));
    }

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id')->withTrashed();
    }
}

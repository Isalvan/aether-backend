<?php

namespace Platform\Identity\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Identidad externa vinculada a una cuenta local. La cuenta local sigue siendo la identidad principal.
 *
 * @property string $id
 * @property string $user_id
 * @property string $provider
 * @property string $provider_subject
 * @property string|null $provider_email
 * @property Carbon $linked_at
 * @property Carbon|null $last_used_at
 */
class UserIdentity extends Model
{
    use HasUuidV7;

    public const PROVIDER_GOOGLE = 'google';

    protected $fillable = [
        'user_id',
        'provider',
        'provider_subject',
        'provider_email',
        'linked_at',
        'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'linked_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}

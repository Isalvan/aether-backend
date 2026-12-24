<?php

namespace Platform\Applications\Models;

use Database\Factories\UserApplicationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Platform\Identity\Models\User;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property string $application_id
 * @property Carbon|null $granted_at
 * @property string|null $granted_by_user_id
 * @property Carbon|null $activated_at
 * @property Carbon|null $blocked_at
 * @property string|null $blocked_by_user_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property User $user
 */
class UserApplication extends Model
{
    /** @use HasFactory<UserApplicationFactory> */
    use HasFactory, HasUuidV7;

    protected $fillable = [
        'user_id', 'application_id', 'granted_at', 'granted_by_user_id', 'activated_at', 'blocked_at', 'blocked_by_user_id',
    ];

    protected static function newFactory(): UserApplicationFactory
    {
        return UserApplicationFactory::new();
    }

    protected function casts(): array
    {
        return ['granted_at' => 'datetime', 'activated_at' => 'datetime', 'blocked_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }
}

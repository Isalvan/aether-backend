<?php

namespace Platform\Notifications\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property string $application_key
 * @property string $token_hash
 * @property string $token
 * @property string $platform
 * @property Carbon $last_seen_at
 */
class PushDevice extends Model
{
    use HasUuidV7;

    protected $fillable = ['user_id', 'application_key', 'token_hash', 'token', 'platform', 'last_seen_at'];

    protected $hidden = ['token', 'token_hash'];

    protected function casts(): array
    {
        return ['token' => 'encrypted', 'last_seen_at' => 'datetime'];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}

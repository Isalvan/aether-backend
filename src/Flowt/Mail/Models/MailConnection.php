<?php

namespace Flowt\Mail\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property string $gmail_account
 * @property array{access_token: string, refresh_token: string, expires_at: int}|null $token
 * @property string $status
 * @property string|null $last_history_id
 * @property string|null $watch_history_id
 * @property Carbon|null $watch_expires_at
 * @property Carbon|null $read_from_at
 * @property Carbon|null $last_read_at
 * @property Carbon|null $created_at
 */
class MailConnection extends Model
{
    use HasUuidV7;

    protected $table = 'flowt_mail_connections';

    protected $fillable = ['user_id', 'gmail_account', 'token', 'status', 'last_history_id', 'read_from_at', 'last_read_at', 'watch_history_id', 'watch_expires_at'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['token' => 'encrypted:array', 'read_from_at' => 'datetime', 'last_read_at' => 'datetime', 'watch_expires_at' => 'datetime'];
    }
}

<?php

namespace Flowt\Mail\Models;

use Illuminate\Database\Eloquent\Model;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property string|null $gemini_api_key
 * @property string $model
 * @property list<string> $senders
 * @property int $retention_days
 * @property int $confidence_threshold
 * @property bool $enabled
 */
class MailSettings extends Model
{
    use HasUuidV7;

    protected $table = 'flowt_mail_settings';

    protected $fillable = ['user_id', 'gemini_api_key', 'model', 'senders', 'retention_days', 'confidence_threshold', 'enabled'];

    protected $hidden = ['gemini_api_key'];

    protected $attributes = ['model' => 'gemini-3.5-flash-lite', 'senders' => '[]', 'retention_days' => 90, 'confidence_threshold' => 90, 'enabled' => false];

    protected function casts(): array
    {
        return ['gemini_api_key' => 'encrypted', 'senders' => 'array', 'retention_days' => 'integer', 'confidence_threshold' => 'integer', 'enabled' => 'boolean'];
    }

    public static function forUser(string $userId): self
    {
        return self::query()->where('user_id', $userId)->first() ?? new self(['user_id' => $userId]);
    }
}

<?php

namespace Zenith\Push\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property string $endpoint
 * @property string $endpoint_hash
 * @property string $p256dh
 * @property string $auth
 * @property string|null $user_agent
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class PushSubscription extends Model
{
    use HasUuidV7;

    protected $table = 'zenith_push_subscriptions';

    protected $hidden = ['p256dh', 'auth'];

    public static function hash(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    /** @return array{endpoint: string, p256dh: string, auth: string} */
    public function device(): array
    {
        return ['endpoint' => $this->endpoint, 'p256dh' => $this->p256dh, 'auth' => $this->auth];
    }

    /**
     * Las claves del dispositivo nunca salen en las respuestas.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return ['id' => $this->id, 'user_agent' => $this->user_agent, 'created_at' => $this->created_at->toISOString(), 'updated_at' => $this->updated_at->toISOString()];
    }
}

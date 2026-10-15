<?php

namespace Platform\Realtime\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class ResourceChanged implements ShouldBroadcastNow
{
    /** @param list<string> $ids */
    public function __construct(
        private string $userId,
        public string $app,
        public string $resource,
        public string $action,
        public array $ids,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('users.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'resource.changed';
    }

    /** @return array{app: string, resource: string, action: string, ids: list<string>} */
    public function broadcastWith(): array
    {
        return ['app' => $this->app, 'resource' => $this->resource, 'action' => $this->action, 'ids' => $this->ids];
    }
}

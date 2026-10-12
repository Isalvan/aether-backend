<?php

namespace Platform\Notifications\Actions;

use Platform\Notifications\Models\Notification;

class PruneNotifications
{
    public function execute(): int
    {
        return Notification::query()->where('expires_at', '<=', now())->delete();
    }
}

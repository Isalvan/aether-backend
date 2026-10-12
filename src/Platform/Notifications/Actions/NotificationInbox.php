<?php

namespace Platform\Notifications\Actions;

use Illuminate\Database\Eloquent\Builder;
use Platform\Notifications\Models\Notification;

class NotificationInbox
{
    /** @return Builder<Notification> */
    public function query(string $userId): Builder
    {
        return Notification::query()->where('user_id', $userId)
            ->where(function (Builder $query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }

    public function readAll(string $userId): void
    {
        $this->query($userId)->whereNull('read_at')->update(['read_at' => now()->utc()]);
    }

    public function read(string $userId, string $id): ?Notification
    {
        $notification = $this->query($userId)->whereKey($id)->first();
        if ($notification === null) {
            return null;
        }

        $this->query($userId)->whereKey($id)->whereNull('read_at')->update(['read_at' => now()->utc()]);

        return $this->query($userId)->with('application')->whereKey($id)->first();
    }

    public function delete(string $userId, string $id): bool
    {
        return $this->query($userId)->whereKey($id)->delete() > 0;
    }
}

<?php

namespace Flowt\Mail\Actions;

use Flowt\Mail\Models\MailSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class UpdateMailSettings
{
    public function __construct(private NotifyChange $notify) {}

    /** @param array<string, mixed> $data */
    public function execute(string $userId, array $data): MailSettings
    {
        return DB::transaction(function () use ($userId, $data): MailSettings {
            $user = User::query()->whereKey($userId)->lock('FOR NO KEY UPDATE')->firstOrFail();
            if (! $user->isActive()) {
                throw new AuthorizationException;
            }
            $settings = MailSettings::forUser($userId);
            if (isset($data['senders'])) {
                $data['senders'] = array_values(array_unique(array_map(fn (string $sender): string => strtolower(trim($sender)), $data['senders'])));
            }
            $settings->fill($data)->save();
            $this->notify->execute($userId, 'flowt', 'mail_settings', 'updated');

            return $settings;
        });
    }
}

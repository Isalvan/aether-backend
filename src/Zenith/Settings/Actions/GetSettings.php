<?php

namespace Zenith\Settings\Actions;

use Zenith\Settings\Models\UserSettings;

class GetSettings
{
    public function execute(string $userId): UserSettings
    {
        return UserSettings::query()->find($userId) ?? new UserSettings;
    }
}

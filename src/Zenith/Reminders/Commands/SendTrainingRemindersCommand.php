<?php

namespace Zenith\Reminders\Commands;

use Illuminate\Console\Command;
use Platform\Applications\ApplicationAccess;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;
use Zenith\Reminders\Actions\SendTrainingReminder;

class SendTrainingRemindersCommand extends Command
{
    protected $signature = 'zenith:reminders:send';

    protected $description = 'Envía el recordatorio de entrenamiento del día a las cuentas que lo tienen activado';

    public function handle(SendTrainingReminder $send, ApplicationAccess $access): int
    {
        $sent = 0;
        $users = User::query()->where('status', UserStatus::ACTIVE)
            ->whereIn('id', fn ($query) => $query->select('user_id')->from('zenith_user_settings')
                ->where('internal_reminders_enabled', true)->whereNotNull('reminder_time'));
        foreach ($users->lazyById(100) as $user) {
            $application = $access->availableFor($user)->where('key', config('zenith.application_key'))->first();
            if ($application === null || ! $access->hasAccess($user, $application)) {
                continue;
            }
            if ($send->execute($user->id)) {
                $sent++;
            }
        }
        $this->info('Recordatorios enviados: '.$sent.'.');

        return self::SUCCESS;
    }
}

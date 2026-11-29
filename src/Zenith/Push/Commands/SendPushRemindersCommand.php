<?php

namespace Zenith\Push\Commands;

use Illuminate\Console\Command;
use Platform\Applications\ApplicationAccess;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;
use Throwable;
use Zenith\Push\Actions\SendPushReminder;
use Zenith\Push\WebPush;

class SendPushRemindersCommand extends Command
{
    protected $signature = 'zenith:push:reminders';

    protected $description = 'Envía el recordatorio push de entrenamiento a los dispositivos de las cuentas que lo tienen activado';

    public function handle(SendPushReminder $send, ApplicationAccess $access): int
    {
        if (! WebPush::configured()) {
            $this->info('Push sin configurar (claves VAPID): no se envía nada.');

            return self::SUCCESS;
        }
        $sent = 0;
        $users = User::query()->where('status', UserStatus::ACTIVE)
            ->whereIn('id', fn ($query) => $query->select('user_id')->from('zenith_user_settings')
                ->where('internal_reminders_enabled', true)->whereNotNull('reminder_time'))
            ->whereIn('id', fn ($query) => $query->select('user_id')->from('zenith_push_subscriptions'));
        foreach ($users->lazyById(100) as $user) {
            $application = $access->availableFor($user)->where('key', config('zenith.application_key'))->first();
            if ($application === null || ! $access->hasAccess($user, $application)) {
                continue;
            }
            try {
                if ($send->execute($user->id) !== null) {
                    $sent++;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        $this->info('Recordatorios push enviados: '.$sent.'.');

        return self::SUCCESS;
    }
}

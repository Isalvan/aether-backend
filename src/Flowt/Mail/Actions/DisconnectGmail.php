<?php

namespace Flowt\Mail\Actions;

use Flowt\Mail\Contracts\GmailClient;
use Flowt\Mail\Models\MailConnection;
use Flowt\Mail\Models\MailSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;
use Throwable;

class DisconnectGmail
{
    public function __construct(private GmailClient $gmail, private WatchGmailMailbox $watch, private NotifyChange $notify) {}

    public function execute(string $userId, bool $disableMail = false): void
    {
        DB::transaction(function () use ($userId, $disableMail): void {
            User::withTrashed()->whereKey($userId)->lock('FOR NO KEY UPDATE')->firstOrFail();
            if ($disableMail && MailSettings::query()->where('user_id', $userId)->where('enabled', true)->update(['enabled' => false]) > 0) {
                $this->notify->execute($userId, 'flowt', 'mail_settings', 'updated');
            }

            $connection = MailConnection::query()->where('user_id', $userId)->lockForUpdate()->first();
            if ($connection !== null && $connection->status === 'active' && $connection->token !== null
                && filled(config('flowt.mail.pubsub_topic'))) {
                $gmailAccount = $connection->gmail_account;
                try {
                    $this->gmail->stop($connection);
                } catch (Throwable) {
                    // Una caída de Google no debe impedir borrar las credenciales locales.
                    Log::warning('No se pudo detener la vigilancia de Gmail al desconectar.');
                }
                DB::afterCommit(fn () => $this->watch->restartMailbox($gmailAccount));
            }

            $connection?->update(['status' => 'disconnected', 'token' => null, 'watch_history_id' => null, 'watch_expires_at' => null]);
            if ($connection !== null || ! $disableMail) {
                $this->notify->execute($userId, 'flowt', 'mail_connection', 'disconnected');
            }
        });
    }
}

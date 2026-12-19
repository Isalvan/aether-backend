<?php

namespace Flowt\Mail\Actions;

use Flowt\Mail\Contracts\GmailClient;
use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\Models\MailConnection;
use Flowt\Mail\Models\MailSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Platform\Applications\ApplicationAccess;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;
use Throwable;

class SyncBankEmails
{
    public function __construct(private GmailClient $gmail, private ProcessBankEmail $process, private ApplicationAccess $access, private NotifyChange $notify) {}

    public function execute(MailConnection $connection): bool
    {
        $lockKey = 'flowt:mail:sync:'.$connection->user_id;
        $lock = Cache::lock($lockKey, 600);
        if (! $lock->get()) {
            // El lector no confirma un aviso omitido: Pub/Sub podrá volver a entregarlo.
            return false;
        }
        $databaseLocked = false;
        try {
            // La exclusión de PostgreSQL no caduca si el lote supera los diez minutos de caché.
            // Es de sesión: conserva los commits de 7.5a y se libera si muere el proceso.
            $databaseLocked = (int) DB::selectOne('SELECT CASE WHEN pg_try_advisory_lock(hashtextextended(?, 0)) THEN 1 ELSE 0 END AS acquired', [$lockKey], false)->acquired === 1;
            if (! $databaseLocked) {
                return false;
            }
            $connection->refresh();
            $settings = MailSettings::forUser($connection->user_id);
            $user = User::query()->find($connection->user_id);
            $application = $user === null ? null : $this->access->catalogFor($user)->where('key', 'flowt')->first();
            if ($connection->status !== 'active' || $connection->token === null || ! $settings->enabled
                || blank($settings->gemini_api_key) || $settings->senders === [] || $user === null || ! $user->isActive()
                || $application === null || ! $this->access->hasAccess($user, $application)) {
                return true;
            }
            $startedAt = now()->utc();
            $success = true;
            try {
                foreach ($this->gmail->listMessageIds($connection, $settings->senders) as $id) {
                    if (preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $id) !== 1) {
                        continue;
                    }
                    $email = BankEmail::query()->firstOrCreate(['user_id' => $connection->user_id, 'gmail_message_id' => $id], [
                        'gmail_account' => $connection->gmail_account,
                        'gmail_url' => 'https://mail.google.com/mail/u/0/#all/'.$id,
                    ]);
                    if ($email->wasRecentlyCreated) {
                        $this->notify->execute($email->user_id, 'flowt', 'bank_emails', 'created', [$email->id]);
                    }
                }
                // Solo avanzar tras registrar toda la página/lista. Los fallos de lectura ya tienen recibo.
                MailConnection::query()->whereKey($connection->id)->where('status', 'active')
                    ->where('gmail_account', $connection->gmail_account)->update(['last_read_at' => $startedAt]);
            } catch (Throwable $exception) {
                // Solo la clase: los mensajes de transporte pueden llevar tokens o texto de correos.
                Log::warning('No se pudo buscar avisos nuevos en Gmail.', ['connection_id' => $connection->id, 'error' => class_basename($exception)]);
                $success = false;
            }
            // Los fallos antiguos se reintentan aunque falle la búsqueda de nuevos correos.
            BankEmail::query()->where('user_id', $connection->user_id)->where(function ($query): void {
                $query->where(function ($query): void {
                    $query->whereIn('status', ['pending', 'failed'])->where('attempts', '<', 3);
                })->orWhere(function ($query): void {
                    $query->where('status', 'processing')->where('processing_started_at', '<', now()->subMinutes(10));
                });
            })->orderBy('id')->chunkById(100, function ($emails) use ($connection, $settings): void {
                foreach ($emails as $email) {
                    $this->process->execute($email->id, $connection, $settings);
                }
            });

            return $success;
        } finally {
            try {
                if ($databaseLocked) {
                    DB::selectOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$lockKey], false);
                }
            } finally {
                $lock->release();
            }
        }
    }
}

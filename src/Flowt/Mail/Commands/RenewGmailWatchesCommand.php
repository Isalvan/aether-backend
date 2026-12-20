<?php

namespace Flowt\Mail\Commands;

use Flowt\Mail\Actions\WatchGmailMailbox;
use Flowt\Mail\Models\MailConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class RenewGmailWatchesCommand extends Command
{
    protected $signature = 'flowt:mail:watch-renew';

    protected $description = 'Renueva la vigilancia Gmail que caduca en menos de dos días.';

    public function handle(WatchGmailMailbox $watch): int
    {
        if (blank(config('flowt.mail.pubsub_topic'))) {
            $this->info('Sin tema Pub/Sub configurado; se mantiene solo el sondeo.');

            return self::SUCCESS;
        }
        $failed = 0;
        MailConnection::query()->where('status', 'active')->whereNotNull('token')
            ->where(function ($query): void {
                $query->whereNull('watch_expires_at')->orWhere('watch_expires_at', '<', now()->addDays(2));
            })->orderBy('id')->chunkById(100, function ($connections) use ($watch, &$failed): void {
                foreach ($connections as $connection) {
                    try {
                        $watch->execute($connection);
                    } catch (Throwable $exception) {
                        Log::warning('No se pudo renovar la vigilancia de Gmail de una cuenta.', ['connection_id' => $connection->id, 'error' => class_basename($exception)]);
                        $failed++;
                    }
                }
            });
        $this->info($failed === 0 ? 'Vigilancias de Gmail actualizadas.' : 'No se pudieron renovar algunas vigilancias; el sondeo sigue disponible.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

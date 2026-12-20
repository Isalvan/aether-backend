<?php

namespace Flowt\Mail\Actions;

use Carbon\CarbonImmutable;
use Flowt\Mail\Contracts\GmailClient;
use Flowt\Mail\MailUserAccess;
use Flowt\Mail\Models\MailConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class WatchGmailMailbox
{
    public function __construct(private GmailClient $gmail, private MailUserAccess $access) {}

    public function execute(MailConnection $connection, bool $force = false): bool
    {
        $topic = trim((string) config('flowt.mail.pubsub_topic'));
        if ($topic === '') {
            return false;
        }

        // Comparte el bloqueo de fila con conectar y desconectar para no reactivar una baja.
        return DB::transaction(function () use ($connection, $topic, $force): bool {
            $current = MailConnection::query()->whereKey($connection->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== 'active' || $current->token === null || ! $this->access->allows($current->user_id)
                || (! $force && $current->watch_expires_at !== null && $current->watch_expires_at->greaterThanOrEqualTo(now()->addDays(2)))) {
                return false;
            }
            $watch = $this->gmail->watch($current, $topic);
            $current->update([
                'watch_history_id' => $watch['history_id'],
                'watch_expires_at' => CarbonImmutable::createFromTimestampUTC($watch['expires_at']),
            ]);

            return true;
        });
    }

    public function restartMailbox(string $gmailAccount): void
    {
        if (blank(config('flowt.mail.pubsub_topic'))) {
            return;
        }
        try {
            // users.stop afecta al buzón: reponer watch si otra cuenta local aún lo tiene conectado.
            MailConnection::query()->where('status', 'active')->whereNotNull('token')
                ->whereRaw('LOWER(gmail_account) = ?', [strtolower($gmailAccount)])
                ->orderBy('id')->chunkById(100, function ($connections): void {
                    foreach ($connections as $connection) {
                        try {
                            // Si Google falla, dejar la conexión pendiente de la renovación diaria.
                            MailConnection::query()->whereKey($connection->id)->where('status', 'active')->update(['watch_expires_at' => null]);
                            $this->execute($connection, force: true);
                        } catch (Throwable) {
                            Log::warning('No se pudo reponer la vigilancia de un buzón Gmail compartido; se mantiene el sondeo.');
                        }
                    }
                });
        } catch (Throwable) {
            Log::warning('No se pudo reponer la vigilancia de un buzón Gmail compartido; se mantiene el sondeo.');
        }
    }
}

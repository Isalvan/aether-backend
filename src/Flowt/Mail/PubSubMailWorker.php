<?php

namespace Flowt\Mail;

use Flowt\Mail\Actions\SyncBankEmails;
use Flowt\Mail\Contracts\PubSubClient;
use Flowt\Mail\Models\MailConnection;
use Illuminate\Support\Facades\Log;
use Platform\Realtime\Actions\NotifyChange;
use Throwable;

class PubSubMailWorker
{
    public function __construct(private PubSubClient $pubsub, private SyncBankEmails $sync, private NotifyChange $notify) {}

    /** @param (callable(): bool)|null $shouldStop */
    public function run(int $maxMessages = 0, int $maxSeconds = 0, bool $stopWhenEmpty = false, ?callable $shouldStop = null): int
    {
        $startedAt = microtime(true);
        $processed = 0;
        $stop = function () use ($shouldStop, $maxSeconds, $startedAt, $maxMessages, &$processed): bool {
            return ($shouldStop !== null && $shouldStop())
                || ($maxSeconds > 0 && microtime(true) - $startedAt >= $maxSeconds)
                // $processed llega por referencia y crece en el bucle; Larastan lo da por fijo en 0.
                || ($maxMessages > 0 && $processed >= $maxMessages); // @phpstan-ignore greaterOrEqual.alwaysFalse, booleanAnd.alwaysFalse
        };
        $subscription = trim((string) config('flowt.mail.pubsub_subscription'));
        while (! $stop()) {
            try {
                // Un solo aviso por pull: no agotar el plazo de ack esperando detrás de otras cuentas.
                $messages = $subscription === '' ? [] : $this->pubsub->pull($subscription, 1);
                if ($messages === [] && $stopWhenEmpty) {
                    break;
                }
                foreach ($messages as $message) {
                    if ($stop()) {
                        break;
                    }
                    $this->process($subscription, $message);
                    $processed++;
                }
                if ($messages === []) {
                    $this->pause(1, $stop);
                }
            } catch (Throwable) {
                Log::warning('No se pudo leer Pub/Sub; se reintentará la conexión.');
                if ($stopWhenEmpty) {
                    break;
                }
                $this->pause(5, $stop);
            }
        }

        return $processed;
    }

    public function process(string $subscription, PubSubMessage $message): bool
    {
        try {
            $decoded = base64_decode($message->data, true);
            $data = $decoded === false ? null : json_decode($decoded, true);
            $historyId = is_array($data) ? ($data['historyId'] ?? null) : null;
            if (! is_array($data) || ! is_string($data['emailAddress'] ?? null)
                || strlen($data['emailAddress']) > 254 || ! filter_var($data['emailAddress'], FILTER_VALIDATE_EMAIL)
                || (! is_string($historyId) && ! is_int($historyId)) || ! ctype_digit((string) $historyId)) {
                // Un aviso mal formado no debe bloquear indefinidamente la suscripción.
                $this->pubsub->acknowledge($subscription, $message->ackId);

                return true;
            }
            // Gmail permite conectar el mismo buzón a varias cuentas locales: atenderlas todas.
            $connections = MailConnection::query()->where('status', 'active')->whereNotNull('token')
                ->whereRaw('LOWER(gmail_account) = ?', [strtolower($data['emailAddress'])])->get();
            $success = true;
            foreach ($connections as $connection) {
                try {
                    if (! $this->sync->execute($connection)) {
                        $success = false;
                    }
                } catch (Throwable) {
                    $success = false;
                } finally {
                    $this->notify->flush();
                }
            }
            if (! $success) {
                return false;
            }
            // Una dirección desconocida también llega aquí y se confirma sin sincronizar.
            $this->pubsub->acknowledge($subscription, $message->ackId);

            return true;
        } catch (Throwable) {
            // No confirmar si fallan la base de datos, la sincronización o el propio ack.
            Log::warning('No se pudo atender un aviso de Gmail; Pub/Sub podrá reentregarlo.');

            return false;
        }
    }

    /** @param callable(): bool $shouldStop */
    private function pause(float $seconds, callable $shouldStop): void
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until && ! $shouldStop()) {
            usleep((int) (min(0.05, max(0, $until - microtime(true))) * 1_000_000));
        }
    }
}

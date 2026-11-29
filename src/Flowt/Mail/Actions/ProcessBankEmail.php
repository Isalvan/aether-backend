<?php

namespace Flowt\Mail\Actions;

use Flowt\Categories\Models\Category;
use Flowt\Mail\Clients\RestGmailClient;
use Flowt\Mail\Contracts\BankEmailParser;
use Flowt\Mail\Contracts\GmailClient;
use Flowt\Mail\Exceptions\MailReviewRequired;
use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\Models\MailConnection;
use Flowt\Mail\Models\MailSettings;
use Flowt\Mail\RegexBankEmailParser;
use Flowt\Mail\SanitizeBankEmail;
use Flowt\Mail\ValidateMailMovements;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Accounts\Models\UserPreference;
use Platform\Applications\ApplicationAccess;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;
use RuntimeException;
use Throwable;

class ProcessBankEmail
{
    /** Fragmento del remitente => asuntos (en minúsculas) de avisos que duplican el aviso de cargo. */
    private const DUPLICATE_NOTICE_SUBJECTS = ['unicaja' => ['transferencia realizada']];

    public function __construct(
        private GmailClient $gmail,
        private BankEmailParser $parser,
        private RegexBankEmailParser $fallback,
        private SanitizeBankEmail $sanitize,
        private ValidateMailMovements $validate,
        private PostMailMovements $post,
        private NotifyChange $notify,
        private ApplicationAccess $access,
    ) {}

    public function execute(string $emailId, MailConnection $connection, MailSettings $settings): void
    {
        $connection->refresh();
        if ($settings->user_id !== $connection->user_id
            || ! MailConnection::query()->whereKey($connection->id)->where('status', 'active')->whereNotNull('token')->exists()) {
            return;
        }
        $settings = MailSettings::forUser($connection->user_id);
        if (! $settings->enabled || blank($settings->gemini_api_key) || ! $this->hasAccess($connection->user_id)) {
            return;
        }
        $email = DB::transaction(function () use ($emailId, $connection): ?BankEmail {
            $email = BankEmail::query()->where('user_id', $connection->user_id)->whereKey($emailId)->lockForUpdate()->firstOrFail();
            $stale = $email->status === 'processing' && $email->processing_started_at?->lt(now()->subMinutes(10));
            if ((! in_array($email->status, ['pending', 'failed'], true) && ! $stale) || $email->attempts >= 3) {
                // Un proceso interrumpido en su tercer intento queda visible como fallo definitivo.
                if ($stale && $email->attempts >= 3) {
                    $email->update(['status' => 'failed', 'error_reason' => 'Se interrumpió el último intento.', 'processing_token' => null, 'processing_started_at' => null]);
                    $this->notify->execute($email->user_id, 'flowt', 'bank_emails', 'failed', [$email->id]);
                }

                return null;
            }
            $email->update(['status' => 'processing', 'attempts' => $email->attempts + 1, 'processing_token' => (string) Str::uuid7(), 'processing_started_at' => now()->utc(), 'error_reason' => null]);

            return $email;
        });
        if ($email === null) {
            return;
        }
        $lease = $email->processing_token;
        $stage = 'read';
        try {
            if ($email->gmail_account !== null && strcasecmp($email->gmail_account, $connection->gmail_account) !== 0) {
                throw new MailReviewRequired('El correo pertenece a una cuenta Gmail conectada anteriormente.');
            }
            if ($email->received_at === null) {
                $message = $this->gmail->readMessage($connection, $email->gmail_message_id);
                $updated = BankEmail::query()->whereKey($email->id)->where('processing_token', $lease)->where('status', 'processing')->update([
                    'gmail_thread_id' => $message->threadId, 'sender' => $message->sender, 'subject' => $message->subject,
                    'received_at' => $message->receivedAt,
                    'body' => $message->receivedAt->lt(now()->utc()->subDays($settings->retention_days)) ? null : $message->body,
                    'authenticated' => $message->authenticated,
                ]);
                if ($updated !== 1) {
                    return;
                }
                $email->refresh();
            }
            $address = RestGmailClient::senderAddress($email->sender);
            if ($address === null) {
                throw new MailReviewRequired('El remitente del correo es ambiguo o no es válido.');
            }
            if (! in_array($address, array_map('strtolower', $settings->senders), true)) {
                throw new MailReviewRequired('El remitente no coincide con los bancos configurados.');
            }
            if (self::isDuplicateNotice($address, $email->subject)) {
                // Sin IA ni revisión: el aviso de cargo del mismo pago es el que se contabiliza.
                $this->finish($email, $lease, 'discarded', 'Aviso duplicado: el banco envía también el aviso de cargo de esta transferencia, que es el que se contabiliza.');

                return;
            }
            if ($email->body === null) {
                throw new MailReviewRequired('El cuerpo ha caducado según la retención de la cuenta.');
            }
            if ($connection->read_from_at !== null && $email->received_at?->lt($connection->read_from_at)) {
                throw new MailReviewRequired('El aviso es anterior al inicio de la conexión Gmail.');
            }
            if (! $email->authenticated) {
                throw new MailReviewRequired('El remitente no tiene autenticación DMARC alineada verificada por Gmail.');
            }
            $stage = 'parse';
            $text = $this->sanitize->execute($email->subject."\n".($email->body ?? ''));
            $date = $email->received_at?->copy()->setTimezone(UserPreference::forUser($email->user_id)->timezone)->toDateString() ?? now()->toDateString();
            $categories = Category::query()->visibleTo($email->user_id)->get()->map(fn (Category $category): array => [
                'id' => $category->id, 'label' => $category->label, 'kind' => $category->kind,
            ])->all();
            $parserFailed = false;
            try {
                $raw = $this->parser->parse($text, $date, $settings->gemini_api_key ?? '', $settings->model, $categories);
            } catch (Throwable $exception) {
                $parserFailed = true;
                $raw = [];
            }
            $usedFallback = $raw === [];
            if ($usedFallback) {
                $raw = $this->fallback->parse($text, $date);
            }
            if ($raw === [] && $parserFailed) {
                throw new RuntimeException('No fue posible extraer el movimiento ni con IA ni con el respaldo.');
            }
            // Guardar únicamente campos admitidos y acotados; nunca contenido arbitrario ni texto libre sin límite.
            $raw = array_map(fn (array $movement): array => array_intersect_key($movement, array_flip(['kind', 'amount', 'currency', 'date', 'description', 'confidence', 'category_id', 'category_confidence', 'cash_withdrawal', 'tax_kind'])), $raw);
            BankEmail::query()->whereKey($email->id)->where('processing_token', $lease)->update([
                'extracted_movements' => json_encode($this->boundExtraction($raw), JSON_THROW_ON_ERROR),
            ]);
            $movements = $this->validate->execute($email, $raw);
            // Una respuesta confiada no debe saltarse exclusiones expresas del producto.
            if (preg_match('/recarga|pendiente|fallid[oa]|rechazad[oa]|anulad[oa]|traspaso interno|transferencia interna/iu', $text) === 1) {
                throw new MailReviewRequired('El aviso menciona una operación excluida o sin confirmar.');
            }
            if ($usedFallback) {
                throw new MailReviewRequired('Se utilizó el respaldo por expresiones regulares, de confianza baja. Confirma los datos.');
            }
            if (collect($movements)->contains(fn (array $movement): bool => $movement['confidence'] < max(90, $settings->confidence_threshold))) {
                throw new MailReviewRequired('La extracción requiere revisión por confianza insuficiente.');
            }
            $stage = 'post';
            DB::transaction(function () use ($email, $lease, $movements, $address): void {
                $current = BankEmail::query()->whereKey($email->id)->lockForUpdate()->firstOrFail();
                if ($current->status !== 'processing' || $current->processing_token !== $lease) {
                    return;
                }
                $active = MailConnection::query()->where('user_id', $email->user_id)->lockForUpdate()->first();
                $currentSettings = MailSettings::query()->where('user_id', $email->user_id)->lockForUpdate()->first();
                if ($active === null || $active->status !== 'active' || $currentSettings === null || ! $currentSettings->enabled || blank($currentSettings->gemini_api_key)) {
                    throw new MailReviewRequired('El procesado automático se ha desactivado.');
                }
                if (! $this->hasAccess($email->user_id)) {
                    throw new MailReviewRequired('La cuenta ya no tiene acceso activo a Flowt.');
                }
                if ($current->gmail_account !== null && strcasecmp($current->gmail_account, $active->gmail_account) !== 0) {
                    throw new MailReviewRequired('La cuenta Gmail ha cambiado durante el procesado.');
                }
                if (! in_array($address, array_map('strtolower', $currentSettings->senders), true)
                    || collect($movements)->contains(fn (array $movement): bool => $movement['confidence'] < max(90, $currentSettings->confidence_threshold))) {
                    throw new MailReviewRequired('Los ajustes han cambiado; revisa el movimiento antes de contabilizar.');
                }
                $this->post->execute($current, $movements);
            });
        } catch (MailReviewRequired $exception) {
            $this->finish($email, $lease, 'needs_review', $exception->getMessage());
        } catch (Throwable $exception) {
            // No persistir ni registrar mensajes de proveedores: pueden contener secretos o el cuerpo.
            $reason = match ($stage) {
                'read' => 'No se pudo leer el correo de Gmail.',
                'parse' => 'No fue posible extraer el movimiento con IA ni con el respaldo.',
                default => 'No se pudo contabilizar el movimiento.',
            };
            $this->finish($email, $lease, 'failed', $reason.' Se reintentará hasta tres intentos.');
        }
    }

    /**
     * @param  list<array<string, mixed>>  $raw
     * @return list<array<string, mixed>>
     */
    private function boundExtraction(array $raw): array
    {
        return array_map(fn (array $movement): array => [
            'kind' => is_string($movement['kind'] ?? null) ? mb_substr(trim($movement['kind']), 0, 16) : null,
            'amount' => is_string($movement['amount'] ?? null) ? mb_substr(trim($movement['amount']), 0, 16) : null,
            'currency' => is_string($movement['currency'] ?? null) ? mb_substr(trim($movement['currency']), 0, 3) : null,
            'date' => is_string($movement['date'] ?? null) ? mb_substr(trim($movement['date']), 0, 32) : null,
            'description' => is_string($movement['description'] ?? null)
                ? mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $movement['description'])), 0, 100)
                : null,
            'confidence' => is_int($movement['confidence'] ?? null) ? max(0, min(100, $movement['confidence'])) : null,
            'category_id' => is_string($movement['category_id'] ?? null) ? mb_substr(trim($movement['category_id']), 0, 36) : null,
            'category_confidence' => is_string($movement['category_confidence'] ?? null) ? mb_substr(trim($movement['category_confidence']), 0, 8) : null,
            'cash_withdrawal' => ($movement['cash_withdrawal'] ?? false) === true,
        ], array_slice($raw, 0, 20));
    }

    /**
     * Unicaja manda dos avisos por cada transferencia saliente, con segundos de diferencia: «Transferencia realizada»
     * y «Nuevo pago y cargo en tu cuenta» por el mismo importe. El de cargo llega para todo pago desde la cuenta
     * (Bizum, transferencias), así que se descarta el de transferencia para apuntar el dinero una sola vez.
     */
    public static function isDuplicateNotice(string $senderAddress, ?string $subject): bool
    {
        $normalized = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $subject ?? '')));
        foreach (self::DUPLICATE_NOTICE_SUBJECTS as $bank => $prefixes) {
            if (str_contains($senderAddress, $bank)) {
                foreach ($prefixes as $prefix) {
                    if (str_starts_with($normalized, $prefix)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function finish(BankEmail $email, ?string $lease, string $status, string $reason): void
    {
        $updated = BankEmail::query()->whereKey($email->id)->where('status', 'processing')->where('processing_token', $lease)
            ->update(['status' => $status, 'error_reason' => $reason, 'processing_token' => null, 'processing_started_at' => null]);
        if ($updated === 1) {
            $this->notify->execute($email->user_id, 'flowt', 'bank_emails', $status, [$email->id]);
        }
    }

    private function hasAccess(string $userId): bool
    {
        $user = User::query()->find($userId);
        if ($user === null || ! $user->isActive()) {
            return false;
        }
        $application = $this->access->catalogFor($user)->where('key', 'flowt')->first();

        return $application !== null && $this->access->hasAccess($user, $application);
    }
}

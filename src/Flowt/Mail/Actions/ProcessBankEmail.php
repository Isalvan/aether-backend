<?php

namespace Flowt\Mail\Actions;

use Flowt\Categories\Models\Category;
use Flowt\Mail\Clients\RestGmailClient;
use Flowt\Mail\Contracts\BankEmailParser;
use Flowt\Mail\Contracts\GmailClient;
use Flowt\Mail\Exceptions\MailReviewRequired;
use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\Models\MailConnection;
use Flowt\Mail\Models\MailMovement;
use Flowt\Mail\Models\MailSettings;
use Flowt\Mail\RegexBankEmailParser;
use Flowt\Mail\SanitizeBankEmail;
use Flowt\Mail\UnicajaNoticeParser;
use Flowt\Mail\ValidateMailMovements;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Accounts\Models\UserPreference;
use Platform\Applications\ApplicationAccess;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;
use Throwable;

class ProcessBankEmail
{
    /** Fragmento del remitente => asuntos (en minúsculas) de avisos que duplican el aviso de cargo. */
    private const DUPLICATE_NOTICE_SUBJECTS = ['unicaja' => ['transferencia realizada']];

    /** Como en Flowt: un correo con más movimientos va entero a revisión. */
    private const MAX_MOVEMENTS = 10;

    /** Minutos entre dos avisos para sospechar que cuentan el mismo pago (los bancos los mandan con segundos de diferencia). */
    private const DUPLICATE_WINDOW_MINUTES = 30;

    private const DUPLICATE_REASON = 'Posible duplicado: otro aviso de los mismos minutos ya apuntó un movimiento del mismo tipo e importe. Revisa el correo y apúntalo a mano si es otro pago.';

    /** Confianza «alta»: Flowt solo contabiliza solo lo que la IA da por seguro (MIN_CONFIDENCE=alta). */
    private const MIN_CONFIDENCE = 90;

    public function __construct(
        private GmailClient $gmail,
        private BankEmailParser $parser,
        private RegexBankEmailParser $fallback,
        private UnicajaNoticeParser $templates,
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
            // Como el lector de Flowt: solo el cuerpo limpio (sin asunto) y la fecha del correo en RFC 2822.
            $text = $this->sanitize->clean($email->body ?? '');
            $timezone = UserPreference::forUser($email->user_id)->timezone;
            $emailDate = ($email->received_at ?? now())->toImmutable()->setTimezone($timezone);
            $categories = Category::query()->whereNull('user_id')->whereNotNull('code')->pluck('id', 'code')->all();
            try {
                $raw = $this->parser->parse($text, $emailDate->toRfc2822String(), $settings->gemini_api_key ?? '', $settings->model, $categories);
                $usedFallback = false;
            } catch (Throwable) {
                // Si falla Gemini: primero las plantillas fijas de Unicaja (se contabilizan como con la IA) y, si el
                // aviso no encaja, el respaldo por expresiones regulares (confianza baja: nunca se contabiliza solo).
                $raw = str_contains($address, 'unicaja') ? $this->templates->parse($text, $emailDate, $categories) : null;
                $usedFallback = $raw === null;
                $raw ??= $this->fallback->parse(SanitizeBankEmail::htmlToText($email->body ?? ''), $emailDate->toDateString());
            }
            // Guardar únicamente campos admitidos y acotados; nunca contenido arbitrario ni texto libre sin límite.
            $raw = array_map(fn (array $movement): array => array_intersect_key($movement, array_flip(['kind', 'amount', 'currency', 'date', 'description', 'confidence', 'category_id', 'category_confidence', 'cash_withdrawal', 'tax_kind'])), $raw);
            BankEmail::query()->whereKey($email->id)->where('processing_token', $lease)->update([
                'extracted_movements' => json_encode($this->boundExtraction($raw), JSON_THROW_ON_ERROR),
            ]);
            if ($raw === []) {
                throw new MailReviewRequired('Fallo total en extracción automática.');
            }
            if (count($raw) > self::MAX_MOVEMENTS) {
                throw new MailReviewRequired('Excede máximo de movimientos por correo.');
            }
            // Cada movimiento se valida por separado: uno inválido, de confianza baja o con fecha lejana se
            // descarta y el correo vuelve a revisión, pero los demás se contabilizan (como en Flowt).
            $threshold = max(self::MIN_CONFIDENCE, $settings->confidence_threshold);
            $movements = [];
            foreach ($raw as $index => $movement) {
                $valid = $this->validate->branch($movement, $text, $emailDate, $timezone);
                if ($valid !== null && $valid['confidence'] >= $threshold) {
                    $movements[$index] = $valid;
                }
            }
            if ($movements === []) {
                throw new MailReviewRequired($usedFallback
                    ? 'Fallo en la IA: el respaldo por expresiones regulares es de confianza baja. Confirma los datos.'
                    : 'Movimiento descartado por baja confianza o datos inválidos.');
            }
            $partial = count($movements) < count($raw)
                ? 'Extracción parcial: algún movimiento del correo era inválido o de baja confianza y no se ha apuntado. Revisa el correo.'
                : null;
            $stage = 'post';
            DB::transaction(function () use ($email, $lease, $movements, $address, $partial): void {
                User::query()->whereKey($email->user_id)->lock('FOR NO KEY UPDATE')->firstOrFail();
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
                    || collect($movements)->contains(fn (array $movement): bool => $movement['confidence'] < max(self::MIN_CONFIDENCE, $currentSettings->confidence_threshold))) {
                    throw new MailReviewRequired('Los ajustes han cambiado; revisa el movimiento antes de contabilizar.');
                }
                // Con la conexión bloqueada, dos avisos del mismo pago no pueden contabilizarse a la vez sin verse.
                $duplicates = array_filter($movements, fn (array $movement): bool => $this->postedFromAnotherNotice($current, $movement));
                if ($duplicates !== []) {
                    $movements = array_diff_key($movements, $duplicates);
                    if ($movements === []) {
                        throw new MailReviewRequired(self::DUPLICATE_REASON);
                    }
                    $partial = $partial === null ? self::DUPLICATE_REASON : $partial.' '.self::DUPLICATE_REASON;
                }
                $this->post->execute($current, $movements, partialReason: $partial);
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
            'amount' => is_string($movement['amount'] ?? null) || is_int($movement['amount'] ?? null) || is_float($movement['amount'] ?? null) ? mb_substr(trim((string) $movement['amount']), 0, 24) : null,
            'currency' => is_string($movement['currency'] ?? null) ? mb_substr(trim($movement['currency']), 0, 3) : null,
            'date' => is_string($movement['date'] ?? null) ? mb_substr(trim($movement['date']), 0, 32) : null,
            'description' => is_string($movement['description'] ?? null)
                ? mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $movement['description'])), 0, 100)
                : null,
            'confidence' => is_int($movement['confidence'] ?? null) ? max(0, min(100, $movement['confidence'])) : null,
            'category_id' => is_string($movement['category_id'] ?? null) ? mb_substr(trim($movement['category_id']), 0, 36) : null,
            'category_confidence' => is_string($movement['category_confidence'] ?? null) ? mb_substr(trim($movement['category_confidence']), 0, 8) : null,
            'cash_withdrawal' => ($movement['cash_withdrawal'] ?? false) === true,
            'tax_kind' => is_string($movement['tax_kind'] ?? null) ? mb_substr($movement['tax_kind'], 0, 32) : null,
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

    /**
     * Otro aviso recibido a pocos minutos ya apuntó un movimiento vigente del mismo tipo e importe: el banco suele
     * mandar dos correos por un pago (autorización y cargo, transferencia y cargo). No se descarta: va a revisión.
     *
     * @param  array<string, mixed>  $movement
     */
    private function postedFromAnotherNotice(BankEmail $email, array $movement): bool
    {
        $receivedAt = $email->received_at;
        if ($receivedAt === null) {
            return false;
        }
        $window = self::DUPLICATE_WINDOW_MINUTES;

        return Transaction::query()
            ->where('user_id', $email->user_id)
            ->where('status', '!=', Transaction::STATUS_VOIDED)
            ->where('kind', ($movement['cash_withdrawal'] ?? false) === true ? Transaction::KIND_TRANSFER : $movement['kind'])
            ->where('amount_minor', $movement['amount_minor'])
            ->whereIn('id', MailMovement::query()->select('transaction_id')->whereIn('bank_email_id', BankEmail::query()->select('id')
                ->where('user_id', $email->user_id)->whereKeyNot($email->id)
                ->whereBetween('received_at', [$receivedAt->copy()->subMinutes($window), $receivedAt->copy()->addMinutes($window)])))
            ->exists();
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

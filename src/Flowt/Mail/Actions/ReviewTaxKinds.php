<?php

namespace Flowt\Mail\Actions;

use Carbon\CarbonImmutable;
use Flowt\Mail\Contracts\TaxKindClassifier;
use Flowt\Mail\MailUserAccess;
use Flowt\Mail\Models\MailSettings;
use Flowt\Mail\SanitizeBankEmail;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\TaxKind;
use Platform\Accounts\Models\UserPreference;
use Platform\Realtime\Actions\NotifyChange;
use Throwable;

/**
 * Pide a la IA la marca «Renta» de los ingresos y gastos de este año y el anterior que aún no la tienen.
 * Solo escribe la propuesta y la fecha de revisión: la marca del usuario no se toca, y un movimiento con ella no se envía.
 */
class ReviewTaxKinds
{
    public const BATCH = 60;

    public const MAX_PER_RUN = 300;

    public function __construct(
        private TaxKindClassifier $classifier,
        private NotifyChange $notify,
        private MailUserAccess $access,
        private SanitizeBankEmail $sanitize,
    ) {}

    /** @return int Movimientos revisados. */
    public function execute(string $userId): int
    {
        $settings = MailSettings::forUser($userId);
        if (! $settings->enabled || blank($settings->gemini_api_key) || ! $this->access->allows($userId)) {
            return 0;
        }
        $timezone = UserPreference::forUser($userId)->timezone;
        $since = CarbonImmutable::now($timezone)->subYear()->startOfYear()->utc();
        $pending = Transaction::query()->where('user_id', $userId)
            ->where('status', Transaction::STATUS_POSTED)
            ->whereIn('kind', [Transaction::KIND_INCOME, Transaction::KIND_EXPENSE])
            ->where('occurred_at', '>=', $since->toISOString())
            ->whereNull('tax_reviewed_at')->whereNull('tax_kind')
            ->with('category')->orderBy('occurred_at')->orderBy('id')->limit(self::MAX_PER_RUN)->get();

        $reviewed = [];
        foreach ($pending->chunk(self::BATCH) as $batch) {
            $rows = $batch->map(fn (Transaction $transaction): array => [
                'id' => $transaction->id, 'kind' => $transaction->kind,
                'amount' => number_format($transaction->amount_minor / 100, 2, '.', ''), 'currency' => $transaction->currency,
                'date' => $transaction->occurred_at->copy()->setTimezone($timezone)->toDateString(),
                'category' => $transaction->category?->label, 'concept' => mb_substr($this->sanitize->execute($transaction->concept), 0, 120),
            ])->values()->all();
            try {
                $result = $this->classifier->classify($rows, (string) $settings->gemini_api_key, $settings->model);
            } catch (Throwable) {
                // Cuota agotada o IA caída: lo que falta se revisa en la siguiente pasada.
                break;
            }
            foreach ($result as $id => $value) {
                $updated = Transaction::query()->where('user_id', $userId)->whereKey($id)
                    ->whereNull('tax_kind')->whereNull('tax_reviewed_at')
                    ->update(['suggested_tax_kind' => TaxKind::tryFrom($value)?->value, 'tax_reviewed_at' => now()->utc()]);
                if ($updated > 0) {
                    $reviewed[] = $id;
                }
            }
        }
        if ($reviewed !== []) {
            $this->notify->execute($userId, 'flowt', 'transactions', 'updated', $reviewed);
            $this->notify->flush();
        }

        return count($reviewed);
    }
}

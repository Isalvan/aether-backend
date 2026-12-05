<?php

namespace Flowt\Receipts\Actions;

use Flowt\Categories\Models\Category;
use Flowt\Mail\Models\MailSettings;
use Flowt\Receipts\Clients\GeminiReceiptReader;
use Flowt\Receipts\FindReceiptMatch;
use Flowt\Receipts\ReceiptRejected;
use Flowt\Receipts\SanitizeReceiptScan;
use Flowt\Transactions\Models\Transaction;
use Platform\Accounts\Models\UserPreference;

/**
 * Lee un ticket con la clave de Gemini de la propia cuenta (la misma de los correos bancarios) y propone
 * el gasto ya registrado al que corresponde. No guarda nada: guardar es `SaveReceipt` o crear el gasto.
 */
class ScanReceipt
{
    public function __construct(
        private GeminiReceiptReader $reader,
        private SanitizeReceiptScan $sanitize,
        private FindReceiptMatch $match,
    ) {}

    /** @return array<string, mixed> */
    public function execute(string $userId, string $image, string $mime): array
    {
        $settings = MailSettings::forUser($userId);
        if (blank($settings->gemini_api_key)) {
            throw new ReceiptRejected('Añade tu clave de Gemini en los ajustes de correo de Flowt para escanear tickets.', 'image', 409);
        }
        $categories = Category::query()->visibleTo($userId)->whereIn('kind', ['expense', 'both'])->orderBy('label')->get()
            ->mapWithKeys(fn (Category $category): array => [$category->id => $category->label])->all();
        $raw = $this->reader->read(
            $image, $mime, (string) $settings->gemini_api_key, (string) ($settings->model ?: config('flowt.receipts.model')),
            array_map(fn (string $id, string $label): array => ['id' => $id, 'label' => $label], array_keys($categories), $categories),
        );
        $today = now(UserPreference::forUser($userId)->timezone)->toDateString();
        $scan = $this->sanitize->execute($raw, $today, $categories);
        if ($scan['category'] !== null) {
            $scan['category']['code'] = Category::query()->whereKey($scan['category']['id'])->value('code');
        }
        $match = $this->match->execute($userId, $scan['merchant'], $scan['date'], $scan['total_minor'], $scan['currency']);

        return [...$scan, 'match' => $match === null ? null : self::summary($match)];
    }

    /** @return array{id: string, concept: string, amount_minor: int, currency: string, occurred_at: string} */
    private static function summary(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id, 'concept' => $transaction->concept, 'amount_minor' => $transaction->amount_minor,
            'currency' => $transaction->currency, 'occurred_at' => $transaction->occurred_at->copy()->utc()->toISOString(),
        ];
    }
}

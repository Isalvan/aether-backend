<?php

namespace Flowt\Mail;

use Carbon\CarbonImmutable;
use Flowt\Mail\Exceptions\MailReviewRequired;
use Flowt\Mail\Models\BankEmail;
use Flowt\Transactions\TaxKind;
use Illuminate\Support\Facades\Validator;
use Platform\Accounts\Models\UserPreference;

class ValidateMailMovements
{
    /** AAAA-MM-DD, o con hora y desfase obligatorio (Z o ±HH:MM), como pide el prompt. */
    private const DATE_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,6})?)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d))?$/D';

    public function __construct(private SanitizeBankEmail $sanitize) {}

    /**
     * @param  array<array-key, array<string, mixed>>  $movements
     * @return list<array{kind: string, amount_minor: int, currency: string, concept: string, occurred_at: string, confidence: int, category_id: string|null, category_confidence: string, cash_withdrawal: bool, suggested_tax_kind: string|null, tax_reviewed: bool}>
     */
    public function execute(BankEmail $email, array $movements): array
    {
        if ($movements === [] || count($movements) > 20 || ! array_is_list($movements)) {
            throw new MailReviewRequired('No se identificaron entre uno y veinte movimientos confirmados.');
        }
        $timezone = UserPreference::forUser($email->user_id)->timezone;
        $body = $this->sanitize->execute($email->body ?? '');
        $valid = [];
        $seen = [];
        foreach ($movements as $movement) {
            $validator = Validator::make($movement, [
                'kind' => ['required', 'string', 'in:income,expense'],
                'amount' => ['required', 'string', 'regex:/^(?:0|[1-9]\d{0,4})\.\d{2}$/D'],
                'currency' => ['required', 'string', 'in:EUR'],
                'description' => ['required', 'string', 'max:100', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
                'date' => ['required', 'string', 'regex:'.self::DATE_PATTERN, 'after_or_equal:1900-01-01'],
                'confidence' => ['required', 'integer', 'min:0', 'max:100'],
                'category_id' => ['sometimes', 'nullable', 'uuid'],
                'cash_withdrawal' => ['sometimes', 'boolean'],
            ]);
            // Una sugerencia de categoría inválida no invalida el movimiento.
            if (isset($movement['category_id']) && (! is_string($movement['category_id'])
                || ! Validator::make(['id' => $movement['category_id']], ['id' => 'uuid'])->passes())) {
                $movement['category_id'] = null;
                $validator->setData($movement);
            }
            if ($validator->fails() || ! is_int($movement['confidence'] ?? null)) {
                throw new MailReviewRequired('La extracción contiene datos incompletos o inválidos.');
            }
            $cashWithdrawal = ($movement['cash_withdrawal'] ?? false) === true;
            // Un reintegro sale de la cuenta: solo puede llegar como expense, y con un booleano JSON estricto.
            if ((isset($movement['cash_withdrawal']) && ! is_bool($movement['cash_withdrawal'])) || ($cashWithdrawal && $movement['kind'] !== 'expense')) {
                throw new MailReviewRequired('La extracción contiene datos incompletos o inválidos.');
            }
            $amount = (int) str_replace('.', '', $movement['amount']);
            if ($amount < 1 || $amount >= 10_000_000 || ! $this->amountIsPresent($amount, $body)) {
                throw new MailReviewRequired('El importe no es válido o no está respaldado por el cuerpo del correo.');
            }
            $date = self::occurredAt($movement['date'], $timezone);
            if ($date === null || $date->greaterThan(CarbonImmutable::now($timezone)->addDay())) {
                throw new MailReviewRequired('La fecha de la operación no es válida.');
            }
            $concept = trim($movement['description']);
            $signature = ($cashWithdrawal ? 'cash' : $movement['kind']).'|'.$amount.'|'.$movement['date'].'|'.mb_strtolower($concept);
            if (isset($seen[$signature])) {
                throw new MailReviewRequired('La extracción contiene movimientos duplicados.');
            }
            $seen[$signature] = true;
            $valid[] = [
                'kind' => $movement['kind'], 'amount_minor' => $amount, 'currency' => $movement['currency'],
                'concept' => $concept, 'occurred_at' => $date->utc()->toISOString(),
                'confidence' => $movement['confidence'], 'category_id' => $cashWithdrawal ? null : ($movement['category_id'] ?? null),
                // Como en Flowt, una confianza de categoría ausente o inválida cuenta como baja.
                'category_confidence' => in_array($movement['category_confidence'] ?? null, ['alta', 'media', 'baja'], true) ? $movement['category_confidence'] : 'baja',
                'cash_withdrawal' => $cashWithdrawal,
                // Una propuesta de Renta inválida no invalida el movimiento; sin respuesta, queda para la revisión del histórico.
                'suggested_tax_kind' => $cashWithdrawal ? null : TaxKind::tryFrom(is_string($movement['tax_kind'] ?? null) ? $movement['tax_kind'] : '')?->value,
                'tax_reviewed' => ! $cashWithdrawal && is_string($movement['tax_kind'] ?? null),
            ];
        }

        return $valid;
    }

    /**
     * Una fecha sola es el inicio de ese día en la zona del usuario; con hora, el instante indicado por su desfase.
     * Devuelve null si la fecha u hora no existen (31 de febrero, 25:00).
     */
    public static function occurredAt(string $value, string $timezone): ?CarbonImmutable
    {
        if (preg_match(self::DATE_PATTERN, $value, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }
        if (! isset($parts[4])) {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone) ?: null;
        }
        if ((int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) ($parts[6] ?? 0) > 59) {
            return null;
        }

        return CarbonImmutable::parse($value);
    }

    private function amountIsPresent(int $minor, string $body): bool
    {
        return in_array($minor, $this->extractAmounts($body), true);
    }

    /**
     * Extrae todas las cantidades completas del cuerpo y las normaliza a unidades menores enteras.
     *
     * @return list<int>
     */
    private function extractAmounts(string $body): array
    {
        $pattern = '/(?<![\d.,]|\d[\x20\x{00A0}\x{202F}])(?:[1-9]\d{0,2}(?:[.\x20\x{00A0}\x{202F}]\d{3})+(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?)(?!\d|[.,]\d|[\x20\x{00A0}\x{202F}]\d{3}(?!\d))/u';
        if (preg_match_all($pattern, $body, $matches) < 1) {
            return [];
        }
        $amounts = [];
        foreach ($matches[0] as $raw) {
            if (preg_match('/^(.*)[.,](\d{1,2})$/uD', $raw, $parts) === 1) {
                $whole = $parts[1];
                $fraction = str_pad($parts[2], 2, '0');
            } else {
                $whole = $raw;
                $fraction = '00';
            }
            $digits = ltrim((string) preg_replace('/\D+/u', '', $whole), '0');
            if (strlen($digits) > 9) {
                continue;
            }
            $amounts[] = ((int) ($digits === '' ? '0' : $digits)) * 100 + (int) $fraction;
        }

        return $amounts;
    }
}

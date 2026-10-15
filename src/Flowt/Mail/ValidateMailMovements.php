<?php

namespace Flowt\Mail;

use Carbon\CarbonImmutable;
use Flowt\Mail\Exceptions\MailReviewRequired;
use Flowt\Mail\Models\BankEmail;
use Illuminate\Support\Facades\Validator;
use Platform\Accounts\Models\UserPreference;

class ValidateMailMovements
{
    public function __construct(private SanitizeBankEmail $sanitize) {}

    /**
     * @param  array<array-key, array<string, mixed>>  $movements
     * @return list<array{kind: string, amount_minor: int, currency: string, concept: string, occurred_at: string, confidence: int, category_id: string|null}>
     */
    public function execute(BankEmail $email, array $movements): array
    {
        if ($movements === [] || count($movements) > 20 || ! array_is_list($movements)) {
            throw new MailReviewRequired('No se identificaron entre uno y veinte movimientos confirmados.');
        }
        $timezone = UserPreference::forUser($email->user_id)->timezone;
        $body = $this->sanitize->execute($email->body ?? '');
        $valid = [];
        foreach ($movements as $movement) {
            $validator = Validator::make($movement, [
                'kind' => ['required', 'string', 'in:income,expense'],
                'amount' => ['required', 'string', 'regex:/^(?:0|[1-9]\d{0,4})\.\d{2}$/D'],
                'currency' => ['required', 'string', 'in:EUR'],
                'description' => ['required', 'string', 'max:100', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
                'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
                'confidence' => ['required', 'integer', 'min:0', 'max:100'],
                'category_id' => ['sometimes', 'nullable', 'uuid'],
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
            $amount = (int) str_replace('.', '', $movement['amount']);
            if ($amount < 1 || $amount >= 10_000_000 || ! $this->amountIsPresent($amount, $body)) {
                throw new MailReviewRequired('El importe no es válido o no está respaldado por el cuerpo del correo.');
            }
            $date = CarbonImmutable::parse($movement['date'], $timezone)->startOfDay();
            if ($date->greaterThan(CarbonImmutable::now($timezone)->addDay())) {
                throw new MailReviewRequired('La fecha de la operación no es válida.');
            }
            $valid[] = [
                'kind' => $movement['kind'], 'amount_minor' => $amount, 'currency' => $movement['currency'],
                'concept' => trim($movement['description']), 'occurred_at' => $date->utc()->toISOString(),
                'confidence' => $movement['confidence'], 'category_id' => $movement['category_id'] ?? null,
            ];
        }

        return $valid;
    }

    private function amountIsPresent(int $minor, string $body): bool
    {
        // Comparar un importe completo: concatenar todos los dígitos juntaría fechas y referencias.
        $whole = (string) intdiv($minor, 100);
        $integer = preg_quote($whole, '/');
        if (strlen($whole) > 3) {
            $grouped = substr($whole, 0, -3).'[.\s]'.substr($whole, -3);
            $integer = '(?:'.$integer.'|'.$grouped.')';
        }
        $fraction = sprintf('%02d', $minor % 100);
        $decimal = $fraction === '00' ? '(?:[.,]0{1,2})?' : '[.,]'.($fraction[1] === '0' ? $fraction[0].'0?' : $fraction);

        return preg_match('/(?<![\d.,])'.$integer.$decimal.'(?!\d|[.,]\d)/u', $body) === 1;
    }
}

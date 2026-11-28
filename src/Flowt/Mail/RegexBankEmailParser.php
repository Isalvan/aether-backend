<?php

namespace Flowt\Mail;

use Illuminate\Support\Str;

class RegexBankEmailParser
{
    /** @return list<array<string, mixed>> */
    public function parse(string $text, string $receivedDate): array
    {
        if (preg_match('/recarga|pendiente|fallid[oa]|rechazad[oa]|anulad[oa]|traspaso interno|transferencia interna/iu', $text) === 1
            || preg_match('/(?<![\d.,])((?:\d{1,3}(?:\.\d{3})+|\d+)(?:,\d{2})?|\d+\.\d{2})\s*(?:EUR|€)/iu', $text, $amount) !== 1) {
            return [];
        }
        $value = str_contains($amount[1], ',') ? str_replace(['.', ','], ['', '.'], $amount[1]) : $amount[1];
        if (preg_match('/^\d{1,3}(?:\.\d{3})+$/D', $value) === 1) {
            $value = str_replace('.', '', $value);
        }
        if (! str_contains($value, '.')) {
            $value .= '.00';
        }
        $date = $receivedDate;
        // Los bancos españoles escriben el día antes que el mes: 23/11/2026, 23-11-26.
        if (preg_match('/\b(\d{1,2})([\/-])(\d{1,2})\2(\d{4}|\d{2})\b/', $text, $parts) === 1) {
            $date = (strlen($parts[4]) === 2 ? '20'.$parts[4] : $parts[4]).'-'.str_pad($parts[3], 2, '0', STR_PAD_LEFT).'-'.str_pad($parts[1], 2, '0', STR_PAD_LEFT);
        }
        $description = preg_match('/(?:concepto|comercio|en)\s*[:\-]?\s*([^\r\n.;]{2,100})/iu', $text, $concept) === 1
            ? trim($concept[1]) : 'Movimiento bancario por revisar';
        $cashWithdrawal = self::isCashWithdrawal($text);

        return [[
            'kind' => ! $cashWithdrawal && preg_match('/ingreso|abono|nómina|recibid[oa]/iu', $text) === 1 ? 'income' : 'expense',
            'amount' => $value, 'currency' => 'EUR', 'date' => $date,
            'description' => $cashWithdrawal ? 'Reintegro en cajero' : mb_substr($description, 0, 100),
            'confidence' => 25, 'category_id' => null, 'cash_withdrawal' => $cashWithdrawal,
        ]];
    }

    /** Un reintegro en cajero pasa dinero de la cuenta a Efectivo: no es un gasto ni un ingreso. */
    public static function isCashWithdrawal(string $text): bool
    {
        $normalized = mb_strtolower(Str::ascii($text));
        if (str_contains($normalized, 'ingreso en efectivo') || str_contains($normalized, 'deposito')) {
            return false;
        }
        if (str_contains($normalized, 'cajero automatico') || preg_match('/\ben (?:el )?cajero\b/', $normalized) === 1) {
            return true;
        }

        return preg_match('/retirada|reintegro|disposicion|sacar dinero/', $normalized) === 1
            && preg_match('/\b(?:cajero|efectivo|atm)\b/', $normalized) === 1;
    }
}

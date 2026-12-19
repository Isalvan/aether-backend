<?php

namespace Flowt\Mail;

use Carbon\CarbonImmutable;

/**
 * Respaldo sin IA para los avisos de Unicaja, que siguen plantillas fijas. Se usa cuando Gemini falla (la cuota
 * gratuita se agota pronto): si el aviso limpio encaja entero en una plantilla conocida, el movimiento sale con la
 * misma confianza que daría la IA y se contabiliza solo; si no encaja, devuelve null y sigue el respaldo genérico.
 * No propone categoría salvo en la nómina y la anulación, que no dejan duda.
 */
class UnicajaNoticeParser
{
    private const AMOUNT = '(\d{1,3}(?:\.\d{3})*,\d{2})\s*(?:EUR|€)';

    /**
     * @param  string  $text  el aviso ya limpio, el mismo texto que recibiría la IA
     * @param  array<string, string>  $categories  código del catálogo de Flowt => id de la categoría del sistema
     * @return list<array<string, mixed>>|null
     */
    public function parse(string $text, CarbonImmutable $emailDate, array $categories): ?array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '' || preg_match('/recarga|denegad|rechazad|pendiente|fallid/iu', $text) === 1) {
            return null;
        }
        $amount = self::AMOUNT;
        $date = $emailDate->toIso8601String();
        $movement = fn (string $kind, string $value, string $description, int $confidence = 100, ?string $category = null, bool $cash = false): array => [
            'kind' => $kind,
            'amount' => str_replace(['.', ','], ['', '.'], $value),
            'currency' => 'EUR',
            'date' => $date,
            'description' => mb_substr(trim($description), 0, 100),
            'confidence' => $confidence,
            'cash_withdrawal' => $cash,
            'category_id' => $category !== null ? ($categories[$category] ?? null) : null,
            'category_confidence' => $category !== null && isset($categories[$category]) ? 'alta' : 'baja',
        ];

        if (preg_match("/^Ha autorizado una operación de {$amount} con su tarjeta .{1,40}? en (.{2,80}?), para cualquier aclaración/iu", $text, $match) === 1) {
            $cash = preg_match('/\b(?:cajero|atm)\b/iu', $match[2]) === 1;

            return [$movement('expense', $match[1], $cash ? 'Reintegro en cajero' : $match[2], cash: $cash)];
        }
        if (preg_match("/^Se ha anulado la autorización de {$amount} en la cuenta \S+ en concepto de (.{2,80}?)\.?$/iu", $text, $match) === 1) {
            return [$movement('income', $match[1], 'Anulación '.$match[2], category: 'reembolsos')];
        }
        if (preg_match("/^Te informamos de que se ha ingresado la nómina de {$amount} en tu cuenta /iu", $text, $match) === 1) {
            return [$movement('income', $match[1], 'Nómina', category: 'nomina')];
        }
        if (preg_match("/^Se ha recibido un ingreso en la cuenta \S+ por importe de {$amount} en concepto de (.{2,80}?)\. Accede a tu Banca Digital/iu", $text, $match) === 1) {
            return [$movement('income', $match[1], $match[2])];
        }
        if (preg_match("/^(?:Te informamos de que )?se ha cargado la cantidad de {$amount} en (?:la|tu) cuenta \S+ en concepto de \"?(.{2,80}?)\"?\s*\.(?: En breve podrás ver la operación reflejada en tu Banca Digital\.)?$/iu", $text, $match) === 1) {
            $concept = trim($match[2]);
            $normalized = mb_strtolower($concept);
            if (str_contains($normalized, 'reintegro') || str_contains($normalized, 'cajero')) {
                return [$movement('expense', $match[1], 'Reintegro en cajero', cash: true)];
            }
            if ($normalized === 'traspaso de dinero') {
                // Sale a otra cuenta (a menudo el bróker del usuario): el usuario confirma adónde fue.
                return [$movement('expense', $match[1], 'Traspaso de dinero', 70)];
            }

            return [$movement('expense', $match[1], $normalized === 'bizum:sin concepto' ? 'Bizum' : $concept)];
        }

        return null;
    }
}

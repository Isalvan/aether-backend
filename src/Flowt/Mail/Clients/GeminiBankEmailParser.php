<?php

namespace Flowt\Mail\Clients;

use Flowt\Mail\Contracts\BankEmailParser;
use Flowt\Mail\FlowtMailPrompt;
use Flowt\Mail\SanitizeBankEmail;
use Flowt\Transactions\TaxKind;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * extract_with_gemini de Flowt: la misma instrucción, el mismo esquema en español y el mismo mensaje. Traduce la
 * respuesta al formato interno; la validación de cada movimiento la hace ValidateMailMovements como main.py.
 */
class GeminiBankEmailParser implements BankEmailParser
{
    /** Marcas de Renta de Flowt que en Trade Republic solo pueden ser dinero que entra. */
    private const TRADE_REPUBLIC_INCOME_TAX_KINDS = ['intereses', 'dividendos', 'venta_inversion'];

    public function __construct(private SanitizeBankEmail $sanitize) {}

    public function parse(string $text, string $receivedDate, string $apiKey, string $model, array $categories): array
    {
        $text = $this->sanitize->execute($text);
        $model = str_starts_with($model, 'models/') ? substr($model, 7) : $model;
        $response = Http::withHeaders(['x-goog-api-key' => $apiKey])->timeout(60)
            ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent', [
                'systemInstruction' => ['parts' => [['text' => FlowtMailPrompt::systemInstruction()]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => FlowtMailPrompt::userPrompt($receivedDate, $text)]]]],
                'generationConfig' => ['temperature' => 0, 'responseMimeType' => 'application/json', 'responseSchema' => FlowtMailPrompt::schema()],
            ]);
        if (! $response->successful()) {
            throw new RuntimeException('La IA no está disponible.');
        }
        $json = $response->json('candidates.0.content.parts.0.text');
        $items = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($items)) {
            throw new RuntimeException('La IA devolvió una extracción inválida.');
        }
        // Como main.py: un objeto suelto es un único movimiento.
        $items = array_is_list($items) ? $items : [$items];
        // Regla de producto de Flowt, fuera del prompt: los avisos de Trade Republic son gastos, salvo un ingreso claro.
        $tradeRepublic = str_contains(mb_strtolower($text), 'trade republic');

        return array_map(fn (mixed $item): array => is_array($item) ? self::movement($item, $categories, $tradeRepublic) : [], $items);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, string>  $categories  código del catálogo de Flowt => id de la categoría del sistema
     * @return array<string, mixed>
     */
    public static function movement(array $item, array $categories, bool $tradeRepublic = false): array
    {
        $tipo = $tradeRepublic && ! self::isTradeRepublicIncome($item) ? 'gasto' : ($item['tipo'] ?? null);
        $amount = $item['importe'] ?? null;
        $confidence = $item['confianza'] ?? 'baja';
        $movement = [
            'kind' => match ($tipo) {
                'gasto' => 'expense', 'ingreso' => 'income', default => is_string($tipo) ? $tipo : null,
            },
            // El número tal como lo escribiría Python (25.5, 1288.32): la comprobación de dígitos de Flowt lo usa así.
            'amount' => is_int($amount) || is_float($amount) ? json_encode((float) $amount, JSON_PRESERVE_ZERO_FRACTION) : $amount,
            'currency' => $item['moneda'] ?? 'EUR',
            'date' => $item['fecha'] ?? null,
            'description' => $item['descripcion'] ?? $item['concepto'] ?? null,
            'confidence' => is_string($confidence) ? (FlowtMailPrompt::CONFIDENCE[strtolower($confidence)] ?? null) : null,
            'cash_withdrawal' => ($item['es_retirada_efectivo'] ?? false) === true,
            'category_id' => null,
        ];
        // category_fields(): una categoría inválida, de la otra dirección o «sin_categorizar» no se propone.
        $code = $item['categoria_sugerida'] ?? null;
        foreach (FlowtMailPrompt::categories() as $category) {
            if ($category['id'] === $code && $code !== 'sin_categorizar' && in_array($category['tipo'], [$tipo, 'ambos'], true) && isset($categories[$code])) {
                $movement['category_id'] = $categories[$code];
                $movement['category_confidence'] = in_array($item['categoria_confianza'] ?? null, ['alta', 'media', 'baja'], true) ? $item['categoria_confianza'] : 'baja';
            }
        }
        // new_movement_fields(): si Gemini contestó la Renta, el movimiento queda revisado; un tipo inválido no propone nada.
        if (array_key_exists('renta_tipo', $item)) {
            $movement['tax_kind'] = is_string($item['renta_tipo']) ? (FlowtMailPrompt::TAX_KINDS[$item['renta_tipo']] ?? TaxKind::NONE) : TaxKind::NONE;
        }

        return $movement;
    }

    /**
     * Trade Republic se fuerza a gasto porque la IA confundía sus compras con tarjeta e inversiones con ingresos, pero
     * los intereses, dividendos, ventas y devoluciones sí entran en la cuenta: un ingreso con esa marca de Renta o ese
     * concepto se respeta.
     *
     * @param  array<string, mixed>  $item
     */
    private static function isTradeRepublicIncome(array $item): bool
    {
        if (($item['tipo'] ?? null) !== 'ingreso') {
            return false;
        }
        if (in_array($item['renta_tipo'] ?? null, self::TRADE_REPUBLIC_INCOME_TAX_KINDS, true)) {
            return true;
        }
        $description = $item['descripcion'] ?? $item['concepto'] ?? null;

        return is_string($description)
            && preg_match('/inter[eé]s|dividend|devoluci[oó]n|reembolso|abono|venta|ingreso|recibid[oa]/iu', $description) === 1;
    }
}

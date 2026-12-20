<?php

namespace Flowt\Mail;

use RuntimeException;

/**
 * La instrucción, el esquema y el mensaje que el lector de Flowt envía a Gemini, idénticos a
 * tracker-backend/ai_parser.py, category_suggestions.py y renta.py. Los textos viven en
 * resources/flowt/mail, copiados tal cual de tracker-backend/prompts.
 */
class FlowtMailPrompt
{
    /** Puntuación de cada confianza; Flowt contabiliza solo la alta (MIN_CONFIDENCE=alta). */
    public const CONFIDENCE = ['alta' => 100, 'media' => 70, 'baja' => 40];

    /** Tipos de Renta de Flowt => TaxKind del backend. */
    public const TAX_KINDS = ['intereses' => 'interest', 'dividendos' => 'dividends', 'venta_inversion' => 'investment_sale',
        'compra_inversion' => 'investment_purchase', 'pension' => 'pension', 'donativo' => 'donation', 'sindicato' => 'union_fee',
        'colegio' => 'professional_fee', 'alquiler' => 'rent', 'otro' => 'other'];

    public const NO_TAX_KIND = 'ninguno';

    /** @return list<array{id: string, label: string, tipo: string}> */
    public static function categories(): array
    {
        return self::json('categories.json');
    }

    /** @return list<array{id: string, label: string, tipo: string, ia: string}> */
    public static function taxKinds(): array
    {
        return self::json('renta.json');
    }

    /** load_prompt_configuration(): instrucción base, sugerencias de categoría y marca de Renta. */
    public static function systemInstruction(): string
    {
        $base = trim(self::file('system_instruction.txt'));

        return $base."\n\n".self::categoryInstruction()."\n\n".self::taxInstruction();
    }

    public static function categoryInstruction(): string
    {
        $list = fn (string $tipo): string => implode(', ', array_map(
            fn (array $category): string => $category['id'].' ('.$category['label'].')',
            array_values(array_filter(self::categories(), fn (array $category): bool => $category['tipo'] === $tipo)),
        ));

        return trim(<<<TEXT
CATEGORY SUGGESTIONS (independent from transaction confidence):
For each extracted transaction return categoria_sugerida and categoria_confianza.
Expense categories: {$list('gasto')}.
Income categories: {$list('ingreso')}.
Choose only a category matching the transaction direction. These are suggestions for user review, never confirmed decisions.
alta: explicit recognizable merchant or explicit purpose. media: plausible purpose with limited detail. baja: unclear purpose.
For an incoming transfer or Bizum with only a person's name or no clear purpose, use otros_ingresos and baja. For an outgoing transfer or Bizum without an explicit spending purpose, use sin_categorizar and baja: Flowt records it as an uncategorized expense for the user to classify. Never infer a gift, sale, salary or reimbursement from a person's name or amount alone.
Generic Google/PayPal descriptors do not identify the purchased service: use a broad plausible category and baja. A bank name is not a merchant.
For a Bizum with an explicit spending concept (cinema, food, Spotify, purchases), suggest the corresponding expense category. "Comida" alone is ambiguous between groceries and restaurants: use baja.
Do not change the extracted description to match a category. Never invent a purpose or a compensation link.
TEXT);
    }

    public static function taxInstruction(): string
    {
        $kinds = implode('; ', array_map(fn (array $kind): string => $kind['id'].' ('.$kind['ia'].')', self::taxKinds()));

        return trim(<<<TEXT
SPANISH INCOME TAX (RENTA) FLAG (independent from transaction confidence and category):
For each extracted transaction return renta_tipo: the kind of item the user will need for the Spanish IRPF return, or ninguno.
Kinds: {$kinds}.
Use a kind only when the merchant, payer or concept clearly shows it. Ordinary purchases, salary (nómina), Bizum between people, refunds, transfers and anything unclear are ninguno. When in doubt, use ninguno: the user reviews every flag and can add missing ones by hand.
TEXT);
    }

    /**
     * El esquema de respuesta de Flowt (prompts/response_schema.json más categoría y Renta), con los tipos
     * en mayúsculas que pide la API REST de Gemini.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        return [
            'type' => 'ARRAY',
            'items' => [
                'type' => 'OBJECT',
                'propertyOrdering' => ['tipo', 'importe', 'moneda', 'fecha', 'descripcion', 'confianza', 'es_retirada_efectivo',
                    'categoria_sugerida', 'categoria_confianza', 'renta_tipo'],
                'properties' => [
                    'tipo' => ['type' => 'STRING', 'enum' => ['gasto', 'ingreso']],
                    'importe' => ['type' => 'NUMBER', 'minimum' => 0.01],
                    'moneda' => ['type' => 'STRING', 'enum' => ['EUR']],
                    'fecha' => ['type' => 'STRING', 'description' => 'ISO 8601 date: YYYY-MM-DD, or YYYY-MM-DDTHH:MM:SS with its UTC offset when the time is stated.'],
                    'descripcion' => ['type' => 'STRING', 'maxLength' => 100],
                    'confianza' => ['type' => 'STRING', 'enum' => ['alta', 'media', 'baja']],
                    'es_retirada_efectivo' => ['type' => 'BOOLEAN'],
                    'categoria_sugerida' => ['type' => 'STRING', 'enum' => array_column(self::categories(), 'id')],
                    'categoria_confianza' => ['type' => 'STRING', 'enum' => ['alta', 'media', 'baja']],
                    'renta_tipo' => ['type' => 'STRING', 'enum' => [...array_column(self::taxKinds(), 'id'), self::NO_TAX_KIND]],
                ],
                'required' => ['tipo', 'importe', 'moneda', 'fecha', 'descripcion', 'confianza', 'es_retirada_efectivo'],
            ],
        ];
    }

    /** El mensaje de usuario de extract_with_gemini, con su sangría. */
    public static function userPrompt(string $emailDate, string $text): string
    {
        $text = (string) preg_replace('~<(/?email_(?:content|date))~i', '‹$1', $text);

        return "\n    Extract the supported transactions from this bank notification.\n"
            ."    <email_date>{$emailDate}</email_date>\n"
            ."    <email_content>\n"
            ."    {$text}\n"
            ."    </email_content>\n    ";
    }

    private static function file(string $name): string
    {
        $contents = file_get_contents(resource_path('flowt/mail/'.$name));
        if ($contents === false) {
            throw new RuntimeException('Falta la configuración del lector de correos.');
        }

        return $contents;
    }

    /** @return list<array<string, string>> */
    private static function json(string $name): array
    {
        static $cache = [];

        /** @var list<array<string, string>> */
        return $cache[$name] ??= json_decode(self::file($name), true, 8, JSON_THROW_ON_ERROR);
    }
}

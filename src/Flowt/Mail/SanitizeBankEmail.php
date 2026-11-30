<?php

namespace Flowt\Mail;

/**
 * Limpieza del aviso antes de enviarlo a la IA, igual que el lector de Flowt (tracker-backend/ai_parser.py):
 * texto del HTML, solo el bloque entre «Hola, ...:» y «Atentamente», y datos personales tapados.
 */
class SanitizeBankEmail
{
    /** clean_body de Flowt: texto visible, bloque central del aviso y datos tapados, como mucho 2000 caracteres. */
    public function clean(string $body): string
    {
        $text = self::htmlToText($body);
        if (preg_match('/Hola,.*?:(.*?)(?=Atentamente|$)/isu', $text, $match) === 1) {
            $text = self::strip($match[1]);
        }

        return $this->execute($text);
    }

    /** sanitize_body_for_ai de Flowt: tapa cuentas, tarjetas y documentos y limita a 2000 caracteres. */
    public function execute(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $text = preg_replace([
            '/\bES\d{2}[\s-]?\d{4}[\s-]?\d{4}[\s-]?\d{2}[\s-]?\d{10}\b/iu',
            '/\b[A-Z]{2}\d{2}[\s-]?(?:\d[\s-]?){10,26}\d\b/iu',
        ], '[CUENTA_REDACTADA]', $text) ?? '';
        $text = preg_replace([
            '/\b\d{4}[ -]\d{4}[ -]\d{4}[ -]\d{4}\b/u',
            '/(?:\*{2,16}[\s-]*\d{4}|\b\d{4}[\s-]*\*{2,16})/u',
        ], '[TARJETA_REDACTADA]', $text) ?? '';
        $text = preg_replace('/\b(?:[0-9]{8}[A-Z]|[XYZ][0-9]{7}[A-Z])\b/iu', '[ID_REDACTADO]', $text) ?? '';

        return self::strip(mb_substr($text, 0, 2000));
    }

    /**
     * Texto visible de un HTML como BeautifulSoup get_text(separator=" ", strip=True): sin script ni style,
     * cada trozo de texto recortado y unidos por un espacio. Un texto plano queda igual, recortado.
     */
    public static function htmlToText(string $html): string
    {
        $html = preg_replace(['/<!--.*?-->/su', '/<(script|style)\b[^>]*>.*?<\/\1\s*>/isu'], ' ', $html) ?? $html;
        $pieces = preg_split('/<\/?[a-zA-Z!][^>]*>/u', $html) ?: [$html];
        $texts = [];
        foreach ($pieces as $piece) {
            $piece = self::strip(html_entity_decode($piece, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($piece !== '') {
                $texts[] = $piece;
            }
        }

        return implode(' ', $texts);
    }

    /** str.strip() de Python: también quita espacios Unicode como el duro. */
    private static function strip(string $text): string
    {
        return (string) preg_replace('/^[\s\x{00A0}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+|[\s\x{00A0}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+$/u', '', $text);
    }
}

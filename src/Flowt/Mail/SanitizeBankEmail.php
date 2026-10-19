<?php

namespace Flowt\Mail;

class SanitizeBankEmail
{
    public function execute(string $text): string
    {
        $text = preg_replace([
            '/\b[A-Z]{2}\s*\d{2}(?:[\s-]*[A-Z0-9]){11,30}\b/i',
            '/(?<!\d)(?:\d[ -]?){13,19}(?!\d)/',
            '/\b(?:\d{8}[\s-]*[A-Z]|[XYZ][\s-]*\d{7}[\s-]*[A-Z])\b/i',
        ], ['[IBAN OCULTO]', '[TARJETA OCULTA]', '[DOCUMENTO OCULTO]'], $text) ?? '';

        return mb_substr($text, 0, 2000);
    }
}

<?php

namespace Platform\Events;

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

/**
 * Identificador que enlaza todos los eventos derivados de una misma petición o de un mismo mensaje.
 */
final class Correlation
{
    private const KEY = 'correlation_id';

    public static function current(): string
    {
        $current = Context::get(self::KEY);
        if (is_string($current) && Str::isUuid($current)) {
            return $current;
        }

        $generated = (string) Str::uuid7();
        Context::add(self::KEY, $generated);

        return $generated;
    }

    public static function set(string $correlationId): void
    {
        Context::add(self::KEY, $correlationId);
    }

    public static function forget(): void
    {
        Context::forget(self::KEY);
    }
}

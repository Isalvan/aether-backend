<?php

namespace Platform\Applications;

use Illuminate\Support\Facades\Cache;
use Platform\Applications\Enums\ApplicationStatus;
use Platform\Applications\Models\Application;
use Throwable;

/**
 * Direcciones de los frontends dados de alta en el catálogo de aplicaciones.
 *
 * Dar de alta una aplicación con su frontend_url basta para que pueda pedir la vuelta del flujo de
 * Google y llamar a la API con credenciales (CORS), sin tocar AETHER_GOOGLE_RETURN_URLS ni
 * CORS_ALLOWED_ORIGINS. Las aplicaciones desactivadas no cuentan.
 */
class CatalogFrontends
{
    private const CACHE_KEY = 'platform.applications.frontend_urls';

    private const CACHE_SECONDS = 300;

    /** @return list<string> frontend_url de cada aplicación no desactivada, sin barra final. */
    public static function urls(): array
    {
        try {
            /** @var list<string> $urls */
            $urls = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): array => Application::query()
                ->where('status', '!=', ApplicationStatus::DISABLED->value)
                ->whereNotNull('frontend_url')
                ->pluck('frontend_url')
                ->map(fn (string $url): ?string => self::normalize($url))
                ->filter()
                ->unique()
                ->values()
                ->all());

            return $urls;
        } catch (Throwable) {
            // Sin base de datos (p. ej. antes de migrar) quedan solo las listas de configuración.
            return [];
        }
    }

    /** @return list<string> Origen (esquema, host y puerto) de cada frontend del catálogo. */
    public static function origins(): array
    {
        return array_values(array_unique(array_filter(array_map(self::origin(...), self::urls()))));
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** URL http(s) absoluta sin barra final, o null si no lo es. */
    public static function normalize(string $url): ?string
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true) || blank($parts['host'] ?? null)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        return rtrim($url, '/');
    }

    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return strtolower($parts['scheme'].'://'.$parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}

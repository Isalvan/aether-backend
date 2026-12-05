<?php

namespace Platform\Applications;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Platform\Applications\Enums\ApplicationImageKind;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Iconos y fondos del catálogo de aplicaciones, en el disco de medios (filesystems.media_disk / MEDIA_DISK):
 * el volumen local hoy; un disco S3/R2 mañana sin tocar el código.
 */
class ApplicationImageStorage
{
    private const MIME_TO_EXTENSION = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ];

    private const EXTENSION_TO_MIME = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
    ];

    public function directory(string $applicationId): string
    {
        return "applications/{$applicationId}";
    }

    public function path(string $applicationId, ApplicationImageKind $kind, string $hash, string $extension): string
    {
        return "{$this->directory($applicationId)}/{$kind->value}-{$hash}.{$extension}";
    }

    public function extensionForMime(string $mimeType): string
    {
        if (! isset(self::MIME_TO_EXTENSION[$mimeType])) {
            throw new InvalidArgumentException("Tipo MIME de imagen no permitido [{$mimeType}].");
        }

        return self::MIME_TO_EXTENSION[$mimeType];
    }

    public function mimeForPath(string $path): ?string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return self::EXTENSION_TO_MIME[$extension] ?? null;
    }

    public function publicUrl(string $applicationKey, ApplicationImageKind $kind, string $hash): string
    {
        $baseUrl = rtrim((string) config('app.url'), '/');

        return "{$baseUrl}/api/v1/applications/{$applicationKey}/images/{$kind->value}?v={$hash}";
    }

    /** @return list<string> */
    public function pathsFor(string $applicationId, ApplicationImageKind $kind): array
    {
        $pattern = '/^'.preg_quote($kind->value, '/').'-[0-9a-f]+\.(?:png|jpe?g|webp)$/';
        $matches = [];

        foreach ($this->disk()->files($this->directory($applicationId)) as $file) {
            if (preg_match($pattern, basename($file)) === 1) {
                $matches[] = $file;
            }
        }

        sort($matches);

        return $matches;
    }

    /** El fichero vigente: el que cita la URL guardada (?v=), o el único que haya si no la cita. */
    public function findCurrent(string $applicationId, ApplicationImageKind $kind, ?string $storedUrl = null): ?string
    {
        $paths = $this->pathsFor($applicationId, $kind);
        parse_str((string) parse_url((string) $storedUrl, PHP_URL_QUERY), $query);
        $hash = is_string($query['v'] ?? null) ? $query['v'] : null;
        if ($hash !== null) {
            foreach ($paths as $path) {
                if (str_starts_with(basename($path), "{$kind->value}-{$hash}.")) {
                    return $path;
                }
            }
        }

        return $paths[0] ?? null;
    }

    /**
     * Respuesta en streaming desde el disco (vale igual para el disco local que para S3/R2).
     *
     * @param  array<string, string>  $headers
     */
    public function response(string $path, array $headers): StreamedResponse
    {
        return $this->disk()->response($path, null, $headers);
    }

    public function put(string $path, string $contents): void
    {
        if (! $this->disk()->put($path, $contents)) {
            throw new RuntimeException('No se pudo guardar la imagen de la aplicación.');
        }
    }

    /** @param list<string> $paths */
    public function delete(array $paths): void
    {
        if ($paths !== []) {
            $this->disk()->delete($paths);
        }
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk((string) config('filesystems.media_disk', 'local'));
    }
}

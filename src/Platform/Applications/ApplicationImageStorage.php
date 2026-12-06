<?php

namespace Platform\Applications;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Platform\Applications\Enums\ApplicationImageKind;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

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

    public function versionToken(string $contents): string
    {
        return substr(hash('sha256', $contents), 0, 8).'-'.bin2hex(random_bytes(4));
    }

    public function path(string $applicationId, ApplicationImageKind $kind, string $version, string $extension): string
    {
        return "{$this->directory($applicationId)}/{$kind->value}-{$version}.{$extension}";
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

    public function publicEndpointUrl(string $applicationKey, ApplicationImageKind $kind): string
    {
        $baseUrl = rtrim((string) config('app.url'), '/');

        return "{$baseUrl}/api/v1/applications/{$applicationKey}/images/{$kind->value}";
    }

    public function publicUrl(string $applicationKey, ApplicationImageKind $kind, string $version): string
    {
        return "{$this->publicEndpointUrl($applicationKey, $kind)}?v={$version}";
    }

    public function managedVersionFromUrl(string $applicationKey, ApplicationImageKind $kind, ?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        $expected = parse_url($this->publicEndpointUrl($applicationKey, $kind));
        $actual = parse_url($url);
        if (! is_array($expected) || ! is_array($actual)) {
            return null;
        }

        if (strtolower($actual['scheme'] ?? '') !== strtolower($expected['scheme'] ?? '')
            || strtolower($actual['host'] ?? '') !== strtolower($expected['host'] ?? '')
            || ($actual['port'] ?? null) !== ($expected['port'] ?? null)
            || ($actual['path'] ?? null) !== ($expected['path'] ?? null)) {
            return null;
        }

        parse_str($actual['query'] ?? '', $query);
        $version = $query['v'] ?? null;
        if (! is_string($version) || preg_match('/^[0-9a-f]+(?:-[0-9a-f]+)?$/D', $version) !== 1) {
            return null;
        }

        return $version;
    }

    /** @return list<string> */
    public function pathsFor(string $applicationId, ApplicationImageKind $kind): array
    {
        $pattern = '/^'.preg_quote($kind->value, '/').'-[0-9a-f]+(?:-[0-9a-f]+)?\.(?:png|jpe?g|webp)$/D';
        $matches = [];

        foreach ($this->disk()->files($this->directory($applicationId)) as $file) {
            if (preg_match($pattern, basename($file)) === 1) {
                $matches[] = $file;
            }
        }

        sort($matches);

        return $matches;
    }

    /** El fichero vigente que corresponde a la URL local guardada; null si no hay URL local o no casa. */
    public function findCurrent(string $applicationId, string $applicationKey, ApplicationImageKind $kind, ?string $storedUrl): ?string
    {
        $version = $this->managedVersionFromUrl($applicationKey, $kind, $storedUrl);
        if ($version === null) {
            return null;
        }

        foreach ($this->pathsFor($applicationId, $kind) as $path) {
            if (str_starts_with(basename($path), "{$kind->value}-{$version}.")) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Respuesta en streaming desde el disco (vale igual para el disco local que para S3/R2).
     * Abre el stream antes de responder para devolver null (404) si el fichero ya no existe.
     *
     * @param  array<string, string>  $headers
     */
    public function response(string $path, array $headers): ?StreamedResponse
    {
        try {
            $stream = $this->disk()->readStream($path);
        } catch (Throwable) {
            return null;
        }

        if (! is_resource($stream)) {
            return null;
        }

        return new StreamedResponse(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, $headers);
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
        if ($paths === []) {
            return;
        }

        if (! $this->disk()->delete($paths)) {
            Log::warning('No se pudieron eliminar ficheros de imagen de la aplicación.', [
                'paths' => $paths,
            ]);
        }
    }

    public function deleteDirectory(string $applicationId): void
    {
        $directory = $this->directory($applicationId);

        if (! $this->disk()->deleteDirectory($directory)) {
            Log::warning('No se pudo eliminar el directorio de imágenes de la aplicación.', [
                'directory' => $directory,
            ]);
        }
    }

    private function disk(): FilesystemAdapter
    {
        $disk = config('filesystems.media_disk');

        return Storage::disk(is_string($disk) && $disk !== '' ? $disk : 'local');
    }
}

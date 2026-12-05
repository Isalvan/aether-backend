<?php

namespace Platform\Applications;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Platform\Applications\Enums\ApplicationImageKind;
use RuntimeException;

/** Almacenamiento local de iconos y fondos del catálogo de aplicaciones. */
class ApplicationImageStorage
{
    public const DISK = 'local';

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

    public function findCurrent(string $applicationId, ApplicationImageKind $kind): ?string
    {
        $paths = $this->pathsFor($applicationId, $kind);

        return $paths[0] ?? null;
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

    public function absolutePath(string $path): string
    {
        return $this->disk()->path($path);
    }

    private function disk(): FilesystemAdapter
    {
        $disk = Storage::disk(self::DISK);
        assert($disk instanceof FilesystemAdapter);

        return $disk;
    }
}

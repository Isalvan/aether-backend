<?php

namespace Platform\Applications\Actions;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Platform\Applications\ApplicationImageStorage;
use Platform\Applications\Enums\ApplicationImageKind;
use Platform\Applications\Http\Rules\PublicConfiguration;
use Platform\Applications\Models\Application;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Throwable;

class UploadApplicationImage
{
    public function __construct(
        private ApplicationImageStorage $storage,
        private RecordAuditEntry $audit,
    ) {}

    public function execute(
        Application $application,
        ApplicationImageKind $kind,
        UploadedFile $file,
        User $actor,
        ?string $ipAddress = null,
    ): Application {
        $mimeType = (string) $file->getMimeType();
        $extension = $this->storage->extensionForMime($mimeType);
        $contents = $this->reencode((string) $file->get(), $mimeType);
        $version = $this->storage->versionToken($contents);
        $newPath = $this->storage->path($application->id, $kind, $version, $extension);
        $written = false;

        try {
            /** @var array{0: Application, 1: list<string>} $result */
            $result = DB::transaction(function () use (
                $application,
                $kind,
                $contents,
                $version,
                $newPath,
                $actor,
                $ipAddress,
                &$written,
            ): array {
                $application = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
                $previousPaths = $this->storage->pathsFor($application->id, $kind);
                $url = $this->storage->publicUrl($application->key, $kind, $version);

                if ($kind === ApplicationImageKind::ICON) {
                    $application->icon_url = $url;
                } else {
                    $config = clone $application->public_config;
                    $config->backgroundImage = $url;
                    Validator::make(['public_config' => $config], [
                        'public_config' => [new PublicConfiguration],
                    ])->validate();
                    $application->public_config = $config;
                }

                $this->storage->put($newPath, $contents);
                $written = true;

                $application->save();
                $this->audit->execute('applications.image.uploaded', $actor, $application, [
                    'kind' => $kind->value,
                ], ipAddress: $ipAddress);

                $stalePaths = array_values(array_filter(
                    $previousPaths,
                    static fn (string $path): bool => $path !== $newPath,
                ));

                return [$application, $stalePaths];
            });
        } catch (Throwable $exception) {
            if ($written) {
                $this->storage->delete([$newPath]);
            }

            throw $exception;
        }

        [$updated, $stalePaths] = $result;
        $this->storage->delete($stalePaths);

        return $updated;
    }

    /**
     * Valida la decodificación real con GD y recodifica al mismo formato para eliminar EXIF y colas añadidas.
     */
    private function reencode(string $rawContents, string $mimeType): string
    {
        $image = @imagecreatefromstring($rawContents);
        if (! $image instanceof GdImage) {
            throw ValidationException::withMessages([
                'image' => 'El archivo debe ser una imagen válida (PNG, JPEG o WebP).',
            ]);
        }

        $width = imagesx($image);
        $height = imagesy($image);
        if ($width > 2048 || $height > 2048) {
            throw ValidationException::withMessages([
                'image' => 'La imagen debe tener entre 1×1 y 2048×2048 píxeles.',
            ]);
        }

        if ($mimeType === 'image/png' || $mimeType === 'image/webp') {
            if (! imageistruecolor($image) && ! imagepalettetotruecolor($image)) {
                throw ValidationException::withMessages([
                    'image' => 'El archivo debe ser una imagen válida (PNG, JPEG o WebP).',
                ]);
            }
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }

        ob_start();
        try {
            $encoded = match ($mimeType) {
                'image/png' => imagepng($image),
                'image/jpeg' => imagejpeg($image, null, 90),
                'image/webp' => imagewebp($image, null, 90),
                default => false,
            };
        } finally {
            $bytes = ob_get_clean();
        }

        if (! $encoded || ! is_string($bytes) || $bytes === '') {
            throw ValidationException::withMessages([
                'image' => 'El archivo debe ser una imagen válida (PNG, JPEG o WebP).',
            ]);
        }

        return $bytes;
    }
}

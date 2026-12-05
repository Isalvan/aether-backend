<?php

namespace Platform\Applications\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Platform\Applications\ApplicationImageStorage;
use Platform\Applications\Enums\ApplicationImageKind;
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
        $contents = (string) $file->get();
        $hash = substr(hash('sha256', $contents), 0, 8);
        $extension = $this->storage->extensionForMime((string) $file->getMimeType());
        $newPath = $this->storage->path($application->id, $kind, $hash, $extension);

        /** @var array{0: Application, 1: list<string>} $result */
        $result = DB::transaction(function () use (
            $application,
            $kind,
            $contents,
            $hash,
            $newPath,
            $actor,
            $ipAddress,
        ): array {
            $application = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $previousPaths = $this->storage->pathsFor($application->id, $kind);
            $existedBefore = in_array($newPath, $previousPaths, true);

            $this->storage->put($newPath, $contents);

            try {
                $url = $this->storage->publicUrl($application->key, $kind, $hash);
                if ($kind === ApplicationImageKind::ICON) {
                    $application->icon_url = $url;
                } else {
                    $config = clone $application->public_config;
                    $config->backgroundImage = $url;
                    $application->public_config = $config;
                }

                $application->save();
                $this->audit->execute('applications.image.uploaded', $actor, $application, [
                    'kind' => $kind->value,
                ], ipAddress: $ipAddress);
            } catch (Throwable $exception) {
                if (! $existedBefore) {
                    $this->storage->delete([$newPath]);
                }

                throw $exception;
            }

            $stalePaths = array_values(array_filter(
                $previousPaths,
                fn (string $path): bool => $path !== $newPath,
            ));

            return [$application, $stalePaths];
        });

        [$updated, $stalePaths] = $result;
        $this->storage->delete($stalePaths);

        return $updated;
    }
}

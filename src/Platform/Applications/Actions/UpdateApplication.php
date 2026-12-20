<?php

namespace Platform\Applications\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Applications\ApplicationImageStorage;
use Platform\Applications\Enums\ApplicationImageKind;
use Platform\Applications\Models\Application;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use stdClass;

class UpdateApplication
{
    public function __construct(
        private RecordAuditEntry $audit,
        private ApplicationImageStorage $storage,
    ) {}

    /** @param array<string, mixed> $data */
    public function execute(Application $application, array $data, User $actor, ?string $ipAddress = null): Application
    {
        /** @var array{0: Application, 1: list<string>} $result */
        $result = DB::transaction(function () use ($application, $data, $actor, $ipAddress): array {
            $application = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            // PostgreSQL jsonb reordena las claves de objetos. Ese cambio de orden no es un cambio público.
            if (array_key_exists('public_config', $data)
                && json_encode($this->orderedConfiguration($data['public_config'])) === json_encode($this->orderedConfiguration($application->public_config))) {
                unset($data['public_config']);
            }
            $previousIconUrl = $application->icon_url;
            $previousBackgroundUrl = is_string($application->public_config->backgroundImage ?? null)
                ? $application->public_config->backgroundImage
                : null;

            $application->fill($data);
            $fields = array_keys($application->getDirty());
            $pathsToDelete = [];

            if ($fields !== []) {
                $application->save();
                $this->audit->execute('applications.application.updated', $actor, $application, [
                    'fields' => implode(',', $fields),
                ], ipAddress: $ipAddress);

                if (in_array('icon_url', $fields, true)) {
                    $pathsToDelete = [
                        ...$pathsToDelete,
                        ...$this->stalePathsAfterChange($application, ApplicationImageKind::ICON, $previousIconUrl, $application->icon_url),
                    ];
                }

                if (in_array('public_config', $fields, true)) {
                    $newBackgroundUrl = is_string($application->public_config->backgroundImage ?? null)
                        ? $application->public_config->backgroundImage
                        : null;
                    $pathsToDelete = [
                        ...$pathsToDelete,
                        ...$this->stalePathsAfterChange($application, ApplicationImageKind::BACKGROUND, $previousBackgroundUrl, $newBackgroundUrl),
                    ];
                }
            }

            return [$application, $pathsToDelete];
        });

        [$updated, $pathsToDelete] = $result;
        $this->storage->delete($pathsToDelete);

        return $updated;
    }

    /** @return list<string> */
    private function stalePathsAfterChange(
        Application $application,
        ApplicationImageKind $kind,
        ?string $previousUrl,
        ?string $newUrl,
    ): array {
        $previousVersion = $this->storage->managedVersionFromUrl($application->key, $kind, $previousUrl);
        $newVersion = $this->storage->managedVersionFromUrl($application->key, $kind, $newUrl);

        if ($previousVersion === null || $newVersion === $previousVersion) {
            return [];
        }

        $paths = $this->storage->pathsFor($application->id, $kind);
        if ($newVersion === null) {
            return $paths;
        }

        return array_values(array_filter(
            $paths,
            static fn (string $path): bool => ! str_starts_with(basename($path), "{$kind->value}-{$newVersion}."),
        ));
    }

    private function orderedConfiguration(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties);

            return (object) array_map(fn (mixed $item): mixed => $this->orderedConfiguration($item), $properties);
        }

        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->orderedConfiguration($item), $value);
        }

        return $value;
    }
}

<?php

namespace Platform\Applications\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Applications\ApplicationImageStorage;
use Platform\Applications\Enums\ApplicationImageKind;
use Platform\Applications\Models\Application;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class DeleteApplicationImage
{
    public function __construct(
        private ApplicationImageStorage $storage,
        private RecordAuditEntry $audit,
    ) {}

    public function execute(
        Application $application,
        ApplicationImageKind $kind,
        User $actor,
        ?string $ipAddress = null,
    ): Application {
        /** @var array{0: Application, 1: list<string>} $result */
        $result = DB::transaction(function () use ($application, $kind, $actor, $ipAddress): array {
            $application = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $pathsToDelete = $this->storage->pathsFor($application->id, $kind);
            $changed = false;

            if ($kind === ApplicationImageKind::ICON) {
                if ($application->icon_url !== null) {
                    $application->icon_url = null;
                    $changed = true;
                }
            } else {
                $config = clone $application->public_config;
                if (property_exists($config, 'backgroundImage')) {
                    unset($config->backgroundImage);
                    $application->public_config = $config;
                    $changed = true;
                }
            }

            if ($changed) {
                $application->save();
            }

            if ($changed || $pathsToDelete !== []) {
                $this->audit->execute('applications.image.deleted', $actor, $application, [
                    'kind' => $kind->value,
                ], ipAddress: $ipAddress);
            }

            return [$application, $pathsToDelete];
        });

        [$updated, $pathsToDelete] = $result;
        $this->storage->delete($pathsToDelete);

        return $updated;
    }
}

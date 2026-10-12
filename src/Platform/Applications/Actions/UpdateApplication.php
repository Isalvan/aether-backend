<?php

namespace Platform\Applications\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Applications\Models\Application;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use stdClass;

class UpdateApplication
{
    public function __construct(private RecordAuditEntry $audit) {}

    /** @param array<string, mixed> $data */
    public function execute(Application $application, array $data, User $actor, ?string $ipAddress = null): Application
    {
        return DB::transaction(function () use ($application, $data, $actor, $ipAddress): Application {
            $application = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            // PostgreSQL jsonb reordena las claves de objetos. Ese cambio de orden no es un cambio público.
            if (array_key_exists('public_config', $data)
                && json_encode($this->orderedConfiguration($data['public_config'])) === json_encode($this->orderedConfiguration($application->public_config))) {
                unset($data['public_config']);
            }
            $application->fill($data);
            $fields = array_keys($application->getDirty());

            if ($fields !== []) {
                $application->save();
                $this->audit->execute('applications.application.updated', $actor, $application, [
                    'fields' => implode(',', $fields),
                ], ipAddress: $ipAddress);
            }

            return $application;
        });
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

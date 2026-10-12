<?php

namespace Platform\Applications\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Applications\Models\Application;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class CreateApplication
{
    public function __construct(private RecordAuditEntry $audit) {}

    /** @param array<string, mixed> $data */
    public function execute(array $data, User $actor, ?string $ipAddress = null): Application
    {
        return DB::transaction(function () use ($data, $actor, $ipAddress): Application {
            $application = Application::create($data);
            $this->audit->execute('applications.application.created', $actor, $application, ipAddress: $ipAddress);

            return $application;
        });
    }
}

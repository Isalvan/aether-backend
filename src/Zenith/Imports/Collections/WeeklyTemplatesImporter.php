<?php

namespace Zenith\Imports\Collections;

use Zenith\Imports\ImportContext;

class WeeklyTemplatesImporter
{
    public function __construct(private WeeklyPlanImporter $plans) {}

    /** @param array<string, mixed> $document */
    public function import(ImportContext $context, array $document): void
    {
        $this->plans->save($context, $document, 'weekly_templates', 'template');
    }
}

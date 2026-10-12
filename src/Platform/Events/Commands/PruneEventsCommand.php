<?php

namespace Platform\Events\Commands;

use Illuminate\Console\Command;
use Platform\Events\Actions\PruneEventRecords;

class PruneEventsCommand extends Command
{
    /** @var string */
    protected $signature = 'aether:events:prune';

    /** @var string */
    protected $description = 'Elimina eventos publicados y registros consumidos cuya retención ha vencido.';

    public function handle(PruneEventRecords $prune): int
    {
        $deleted = $prune->execute();
        $this->info("Registros eliminados: {$deleted['outbox']} publicados y {$deleted['consumed']} consumidos.");

        return self::SUCCESS;
    }
}

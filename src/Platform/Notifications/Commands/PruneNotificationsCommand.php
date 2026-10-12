<?php

namespace Platform\Notifications\Commands;

use Illuminate\Console\Command;
use Platform\Notifications\Actions\PruneNotifications;

class PruneNotificationsCommand extends Command
{
    protected $signature = 'aether:notifications:prune';

    protected $description = 'Eliminar las notificaciones internas caducadas';

    public function handle(PruneNotifications $prune): int
    {
        $count = $prune->execute();
        $this->info('Notificaciones caducadas eliminadas: '.$count.'.');

        return self::SUCCESS;
    }
}

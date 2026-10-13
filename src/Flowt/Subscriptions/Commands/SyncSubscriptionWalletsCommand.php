<?php

namespace Flowt\Subscriptions\Commands;

use Flowt\Subscriptions\Actions\SyncSubscriptionsWallet;
use Flowt\Subscriptions\Models\Subscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Recalcula la cartera de suscripciones de cada cuenta. Hace falta a diario porque una baja programada
 * pasa a ser efectiva con el cambio de día, sin que nadie edite nada.
 */
class SyncSubscriptionWalletsCommand extends Command
{
    /** @var string */
    protected $signature = 'flowt:subscriptions:sync';

    /** @var string */
    protected $description = 'Ajusta la cartera de suscripciones de cada cuenta al total mensual vigente.';

    public function handle(SyncSubscriptionsWallet $sync): int
    {
        $accounts = 0;
        Subscription::query()->withTrashed()->select('user_id')->distinct()->orderBy('user_id')
            ->chunk(200, function ($rows) use ($sync, &$accounts): void {
                foreach ($rows as $row) {
                    DB::transaction(fn () => $sync->execute($row->user_id));
                    $accounts++;
                }
            });

        $this->info("Carteras de suscripciones revisadas: {$accounts}.");

        return self::SUCCESS;
    }
}

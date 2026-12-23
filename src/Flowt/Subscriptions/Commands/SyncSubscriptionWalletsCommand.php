<?php

namespace Flowt\Subscriptions\Commands;

use Flowt\Subscriptions\Actions\SyncSubscriptionsWallet;
use Flowt\Subscriptions\Exceptions\SubscriptionRejected;
use Flowt\Subscriptions\Models\Subscription;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Platform\Applications\ApplicationAccess;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

/**
 * Recalcula las carteras de suscripciones de cada cuenta. Hace falta periódicamente porque una baja
 * programada pasa a ser efectiva con el cambio de día local de cada usuario, sin que nadie edite nada.
 */
class SyncSubscriptionWalletsCommand extends Command
{
    /** @var string */
    protected $signature = 'flowt:subscriptions:sync';

    /** @var string */
    protected $description = 'Ajusta la cartera de suscripciones de cada cuenta al total mensual vigente.';

    public function handle(SyncSubscriptionsWallet $sync, ApplicationAccess $access): int
    {
        $accounts = 0;
        // Solo cuentas vigentes: una cuenta eliminada no debe interrumpir a las siguientes.
        User::query()->whereIn('id', Subscription::query()->select('user_id'))->orderBy('id')
            ->chunkById(200, function ($users) use ($sync, $access, &$accounts): void {
                foreach ($users as $user) {
                    // A quien le han quitado Flowt no se le mueve nada; se pone al día cuando vuelva.
                    if ($access->isBlocked($user->id, 'flowt')) {
                        continue;
                    }
                    try {
                        DB::transaction(fn () => $sync->execute($user->id));
                        $accounts++;
                    } catch (ModelNotFoundException|SubscriptionRejected $exception) {
                        $this->warn("Cuenta {$user->id} omitida: {$exception->getMessage()}");
                    }
                }
            });

        $this->info("Carteras de suscripciones revisadas: {$accounts}.");

        // También cuando se llama desde código, donde no se dispara CommandFinished.
        app(NotifyChange::class)->flush();

        return self::SUCCESS;
    }
}

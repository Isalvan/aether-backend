<?php

namespace Flowt\Mail\Commands;

use Flowt\Mail\PubSubMailWorker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class ListenBankEmailsCommand extends Command
{
    protected $signature = 'flowt:mail:listen {--once} {--max-messages=0} {--max-time=0}';

    protected $description = 'Lee por pull los avisos Gmail de Pub/Sub sin necesitar una dirección pública.';

    public function handle(PubSubMailWorker $worker): int
    {
        $limits = ['messages' => $this->option('max-messages'), 'seconds' => $this->option('max-time')];
        if (Validator::make($limits, ['messages' => ['required', 'integer', 'min:0'], 'seconds' => ['required', 'integer', 'min:0']])->fails()) {
            $this->error('Los límites deben ser números enteros mayores o iguales a cero.');

            return self::INVALID;
        }
        if (blank(config('flowt.mail.pubsub_subscription'))) {
            $this->info('Sin suscripción Pub/Sub configurada; el lector espera y se mantiene el sondeo.');
        }
        $stop = false;
        $this->trap([SIGTERM, SIGINT], function () use (&$stop): void {
            $stop = true;
        });
        $count = $worker->run(
            maxMessages: (int) $limits['messages'],
            maxSeconds: (int) $limits['seconds'],
            stopWhenEmpty: (bool) $this->option('once'),
            shouldStop: function () use (&$stop): bool {
                return $stop;
            },
        );
        $this->info("Avisos atendidos: {$count}.");

        return self::SUCCESS;
    }
}

<?php

namespace Zenith\Push\Commands;

use Illuminate\Console\Command;
use Throwable;
use Zenith\Push\Actions\RestAlarms;

class SendRestAlarmsCommand extends Command
{
    protected $signature = 'zenith:push:rest-alarms {--once : Revisa una sola vez y termina}';

    protected $description = 'Proceso continuo que envía cada segundo los avisos push de fin de descanso vencidos';

    private bool $running = true;

    public function handle(RestAlarms $alarms): int
    {
        if (extension_loaded('pcntl')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->running = false);
            pcntl_signal(SIGINT, fn () => $this->running = false);
        }
        do {
            try {
                $alarms->sendDue();
            } catch (Throwable $exception) {
                report($exception);
            }
            if ($this->option('once')) {
                break;
            }
            usleep(500_000);
        } while ($this->running);

        return self::SUCCESS;
    }
}

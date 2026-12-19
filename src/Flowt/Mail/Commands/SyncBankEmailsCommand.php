<?php

namespace Flowt\Mail\Commands;

use Flowt\Mail\Actions\SyncBankEmails;
use Flowt\Mail\Models\MailConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Platform\Realtime\Actions\NotifyChange;
use Throwable;

class SyncBankEmailsCommand extends Command
{
    protected $signature = 'flowt:mail:sync {--user= : UUID de la cuenta que se quiere sincronizar}';

    protected $description = 'Lee los avisos bancarios de Gmail y contabiliza solo los movimientos inequívocos.';

    public function handle(SyncBankEmails $sync, NotifyChange $notify): int
    {
        $userId = $this->option('user');
        if ($userId !== null && ! Str::isUuid($userId)) {
            $this->error('El usuario debe ser un UUID válido.');

            return self::INVALID;
        }
        $failed = 0;
        MailConnection::query()->where('status', 'active')->when($userId !== null, fn ($query) => $query->where('user_id', $userId))
            ->orderBy('id')->chunkById(100, function ($connections) use ($sync, $notify, &$failed): void {
                foreach ($connections as $connection) {
                    try {
                        if (! $sync->execute($connection)) {
                            $failed++;
                        }
                    } catch (Throwable $exception) {
                        Log::warning('Falló el sondeo de correos de una cuenta.', ['connection_id' => $connection->id, 'error' => class_basename($exception)]);
                        $failed++;
                    } finally {
                        $notify->flush();
                    }
                }
            });
        $this->info($failed === 0 ? 'Sondeo de correos terminado.' : 'Algunas cuentas no se pudieron consultar; se reintentará en el siguiente sondeo.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

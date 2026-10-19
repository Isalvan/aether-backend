<?php

namespace Flowt\Mail\Commands;

use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\Models\MailSettings;
use Illuminate\Console\Command;
use Platform\Realtime\Actions\NotifyChange;

class PruneBankEmailsCommand extends Command
{
    protected $signature = 'flowt:mail:prune';

    protected $description = 'Vacía cuerpos bancarios caducados y conserva los recibos de idempotencia.';

    public function handle(NotifyChange $notify): int
    {
        $count = 0;
        BankEmail::query()->select('user_id')
            ->where(fn ($query) => $query->whereNotNull('body')->orWhereNotNull('extracted_movements'))
            ->distinct()->orderBy('user_id')
            ->chunkById(100, function ($accounts) use ($notify, &$count): void {
                foreach ($accounts as $account) {
                    $days = MailSettings::forUser($account->user_id)->retention_days;
                    $changed = BankEmail::query()->where('user_id', $account->user_id)
                        ->where(fn ($query) => $query->whereNotNull('body')->orWhereNotNull('extracted_movements'))
                        ->whereRaw('COALESCE(received_at, created_at) < ?', [now()->utc()->subDays($days)])
                        ->update(['body' => null, 'extracted_movements' => null]);
                    $count += $changed;
                    if ($changed > 0) {
                        $notify->execute($account->user_id, 'flowt', 'bank_emails', 'pruned');
                    }
                }
            }, 'user_id', 'user_id');
        $notify->flush();
        $this->info("Cuerpos caducados eliminados: {$count}.");

        return self::SUCCESS;
    }
}

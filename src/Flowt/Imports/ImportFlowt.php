<?php

namespace Flowt\Imports;

use Closure;
use Flowt\Categories\Models\Category;
use Flowt\Imports\Collections\BankImporter;
use Flowt\Imports\Collections\CategoryImporter;
use Flowt\Imports\Collections\CompensationImporter;
use Flowt\Imports\Collections\DebtImporter;
use Flowt\Imports\Collections\ReviewDataImporter;
use Flowt\Imports\Collections\SettingsImporter;
use Flowt\Imports\Collections\SubscriptionImporter;
use Flowt\Imports\Collections\TransactionImporter;
use Flowt\Imports\Collections\WalletImporter;
use Flowt\Imports\Models\MigrationIdMapping;
use Flowt\Imports\Models\MigrationRun;
use Flowt\Subscriptions\Actions\SyncSubscriptionsWallet;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Actions\VoidTransaction;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionCompensation;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Platform\Applications\ApplicationAccess;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class ImportFlowt
{
    public function __construct(
        private WalletImporter $wallets,
        private CategoryImporter $categories,
        private BankImporter $banks,
        private SettingsImporter $settings,
        private SubscriptionImporter $subscriptions,
        private TransactionImporter $transactions,
        private DebtImporter $debts,
        private CompensationImporter $compensations,
        private ReviewDataImporter $reviewData,
        private Reconciler $reconciler,
        private SyncSubscriptionsWallet $sync,
        private VoidTransaction $void,
        private RecordAuditEntry $audit,
        private ApplicationAccess $access,
    ) {}

    /** @param (Closure(ImportReport): void)|null $writeReport Se ejecuta antes de confirmar. */
    public function execute(User $user, array $export, bool $dryRun = false, bool $prune = false, bool $adjust = false, ?Closure $writeReport = null): ImportReport
    {
        $report = new ImportReport;
        try {
            app(NotifyChange::class)->withoutChanges(fn () => DB::transaction(function () use ($user, $export, $dryRun, $prune, $adjust, $report, $writeReport): void {
                $user = User::query()->whereKey($user->id)->lock('FOR NO KEY UPDATE')->firstOrFail();
                $application = $this->access->catalogFor($user)->where('key', config('flowt.application_key'))->first();
                if (! $user->isActive() || $application === null || ! $this->access->state($user, $application)['available']) {
                    throw new InvalidArgumentException('La cuenta debe estar activa y tener Flowt disponible.');
                }
                Wallet::withTrashed()->where('user_id', $user->id)->orderBy('id')->lockForUpdate()->get();
                $run = new MigrationRun;
                if (Schema::hasColumn('migration_runs', 'user_id')) {
                    $run->forceFill(['user_id' => $user->id]);
                }
                // También existe dentro de la simulación para ejercitar exactamente las FK.
                $run->forceFill(['source' => ImportContext::SOURCE, 'status' => 'running', 'started_at' => now()->utc()])->save();
                $context = new ImportContext($user, $report, $run, $export);
                $this->missing($context, $prune, ['huchas', 'categorias', 'suscripciones']);
                $this->settings->execute($context);
                $this->wallets->execute($context);
                $this->categories->execute($context);
                $this->banks->execute($context);
                $this->subscriptions->execute($context);
                $this->transactions->execute($context);
                $this->missing($context, $prune, ['movimientos']);
                $this->debts->execute($context);
                $this->compensations->execute($context, $prune);
                $this->missingCompensations($context, $prune);
                $this->reviewData->execute($context);
                $this->sync->execute($user->id);
                $this->reconciler->execute($context, $adjust);
                foreach (Transaction::query()->where('user_id', $user->id)->where('status', 'posted')->get() as $transaction) {
                    $report->total('destination', $transaction->kind, $transaction->amount_minor, $transaction->currency);
                }
                $run->forceFill(['status' => 'completed', 'completed_at' => now()->utc(), 'summary' => $report->summary()])->save();
                $this->audit->execute('flowt.import.completed', target: $run, metadata: ['has_differences' => $report->hasDifferences(), 'prune' => $prune, 'adjust' => $adjust]);
                if ($writeReport !== null) {
                    $writeReport($report);
                }
                if ($dryRun) {
                    throw new DryRunCompleted;
                }
            }));
            if (! $dryRun) {
                app(NotifyChange::class)->execute($user->id, 'flowt', '*', 'imported');
            }
        } catch (DryRunCompleted) {
            // DB::transaction ya ha revertido toda la ejecución.
        }

        return $report;
    }

    private function missing(ImportContext $context, bool $prune, array $collections): void
    {
        $tables = ['huchas' => 'flowt_wallets', 'categorias' => 'flowt_categories', 'suscripciones' => 'flowt_subscriptions', 'movimientos' => 'flowt_transactions'];
        foreach ($tables as $collection => $table) {
            if (! in_array($collection, $collections, true)) {
                continue;
            }
            // Un documento de otro propietario se ignora, incluso para determinar desapariciones.
            $present = array_column($context->export['collections'][$collection], 'id');
            $mappings = MigrationIdMapping::query()->where('source', ImportContext::SOURCE)->where('user_id', $context->user->id)
                ->where('source_entity', $collection)->whereNotIn('source_id', $present)->get();
            foreach ($mappings as $mapping) {
                $id = $mapping->getAttribute('source_id');
                $targetId = $mapping->getAttribute('target_id');
                $context->report->incident('documento_desaparecido_'.$collection, $id);
                if (! $prune || $mapping->getAttribute('target_table') !== $table) {
                    continue;
                }
                $changed = false;
                if ($collection === 'movimientos') {
                    // Si sobrevive la otra mitad de una transferencia, su mapeo ya apunta
                    // al movimiento independiente nuevo; la transferencia antigua se anula.
                    $transaction = Transaction::query()->where('user_id', $context->user->id)->whereKey($targetId)->first();
                    if ($transaction !== null && ! $transaction->isVoided()) {
                        $this->void->execute($context->user, $targetId, deferDebtValidation: true);
                        $changed = true;
                    }
                } elseif ($collection === 'huchas') {
                    $wallet = Wallet::query()->where('user_id', $context->user->id)->whereKey($targetId)->first();
                    if ($wallet !== null && $wallet->is_active) {
                        $wallet->update(['is_active' => false]);
                        $changed = true;
                    }
                } elseif ($collection === 'suscripciones') {
                    $subscription = Subscription::query()->where('user_id', $context->user->id)->whereKey($targetId)->first();
                    if ($subscription !== null) {
                        $subscription->delete();
                        $changed = true;
                    }
                } else {
                    $category = Category::query()->where('user_id', $context->user->id)->whereKey($targetId)->first();
                    if ($category !== null) {
                        $category->delete();
                        $changed = true;
                    }
                }
                if ($changed) {
                    $context->report->count($collection, 'pruned');
                }
            }
        }
    }

    private function missingCompensations(ImportContext $context, bool $prune): void
    {
        $mappings = MigrationIdMapping::query()->where('source', ImportContext::SOURCE)->where('user_id', $context->user->id)
            ->where('source_entity', 'compensaciones')->whereNotIn('source_id', array_keys($context->documents['compensaciones']))->get();
        foreach ($mappings as $mapping) {
            $link = TransactionCompensation::query()->where('user_id', $context->user->id)->whereKey($mapping->getAttribute('target_id'))->first();
            $incomeId = $link === null ? null : MigrationIdMapping::query()->where('source', ImportContext::SOURCE)
                ->where('user_id', $context->user->id)->where('source_entity', 'movimientos')->where('target_id', $link->income_transaction_id)->value('source_id');
            $context->report->incident('compensacion_desaparecida', is_string($incomeId) ? $incomeId : '');
            if ($prune) {
                $link?->delete();
            }
        }
    }
}

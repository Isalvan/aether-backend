<?php

namespace Flowt\Imports\Collections;

use Flowt\Imports\ImportContext;
use Flowt\Imports\ImportSkipped;
use Flowt\Imports\SourceValue;
use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Transactions\Actions\UpdateTransaction;
use Flowt\Transactions\Actions\VoidTransaction;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\Models\WalletExtraApplication;
use Flowt\Wallets\WalletBalances;

class TransactionImporter
{
    public function __construct(private PostTransaction $post, private UpdateTransaction $update, private VoidTransaction $void, private BankImporter $banks) {}

    public function execute(ImportContext $context): void
    {
        $documents = $context->documents('movimientos');
        ksort($documents, SORT_STRING);
        $groups = [];
        foreach ($documents as $id => $document) {
            if (! empty($document['transfer_id']) && is_string($document['transfer_id'])) {
                $groups[$document['transfer_id']][$id] = $document;
            }
        }
        $pairs = [];
        foreach ($groups as $group) {
            $pair = array_values($group);
            try {
                $types = array_column($pair, 'tipo');
                sort($types, SORT_STRING);
                if (count($pair) !== 2 || $types !== ['gasto', 'ingreso']) {
                    throw new ImportSkipped('transferencia_incompleta_o_inconsistente');
                }
                if (SourceValue::minor($pair[0]['importe'] ?? null) !== SourceValue::minor($pair[1]['importe'] ?? null)
                    || SourceValue::minor($pair[0]['importe'] ?? null) <= 0
                    || ($pair[0]['moneda'] ?? 'EUR') !== ($pair[1]['moneda'] ?? 'EUR')
                    || $context->wallet($pair[0]['hucha_id'] ?? null)->id === $context->wallet($pair[1]['hucha_id'] ?? null)->id) {
                    throw new ImportSkipped('transferencia_incompleta_o_inconsistente');
                }
                foreach ($pair as $document) {
                    SourceValue::date($document['fecha_operacion'] ?? $document['created_at'] ?? null);
                }
                $pairs[array_key_first($group)] = $group;
            } catch (ImportSkipped) {
                foreach (array_keys($group) as $id) {
                    $context->report->incident('transferencia_incompleta_o_inconsistente', $id);
                }
            }
        }
        $consumed = [];
        foreach ($documents as $id => $document) {
            if (isset($consumed[$id])) {
                continue;
            }
            $unit = $pairs[$id] ?? [$id => $document];
            foreach ($unit as $sourceId => $item) {
                $consumed[$sourceId] = true;
                try {
                    $amount = SourceValue::minor($item['importe'] ?? null, $context->report, $sourceId);
                    if (in_array($item['tipo'] ?? null, ['ingreso', 'gasto'], true)) {
                        $currency = array_key_exists('moneda', $item) ? $item['moneda'] : 'EUR';
                        $context->report->total('source', $item['tipo'] === 'ingreso' ? 'income' : 'expense', $amount, is_string($currency) ? $currency : 'desconocida');
                    }
                } catch (ImportSkipped) {
                    // El rechazo preciso se cuenta una vez al transformar la unidad.
                }
            }
            try {
                $data = $this->transform($context, $unit, $this->cachedAccounting($context, $unit));
                $this->persist($context, $unit, $data);
            } catch (ImportSkipped $exception) {
                foreach (array_keys($unit) as $sourceId) {
                    $context->report->skip('movimientos', $sourceId, $exception->getMessage());
                }
            }
        }
    }

    private function transform(ImportContext $context, array $unit, ?Transaction $cached = null): array
    {
        $document = reset($unit);
        $distribution = $document['reparto_aplicado'] ?? [];
        if (! is_array($distribution)) {
            throw new ImportSkipped('reparto_invalido');
        }
        foreach (['saldos', 'deudas', 'extras'] as $key) {
            if (isset($distribution[$key]) && ! is_array($distribution[$key])) {
                throw new ImportSkipped('reparto_invalido');
            }
        }
        $id = $document['id'];
        $kind = match ($document['tipo'] ?? null) {
            'ingreso' => 'income', 'gasto' => 'expense', default => throw new ImportSkipped('tipo_movimiento_desconocido'),
        };
        $amount = SourceValue::minor($document['importe'] ?? null);
        if ($amount <= 0) {
            throw new ImportSkipped('importe_no_positivo');
        }
        $currency = array_key_exists('moneda', $document) ? $document['moneda'] : 'EUR';
        if (! is_string($currency) || ! in_array($currency, config('flowt.currencies'), true)) {
            throw new ImportSkipped('divisa_movimiento_incompatible');
        }
        $date = SourceValue::date($document['fecha_operacion'] ?? $document['created_at'] ?? null);
        $entries = [];
        $repayments = [];
        $extras = [];
        if ($cached !== null) {
            // Una exportación nueva puede cambiar el orden o archivar la cartera de
            // resto. Eso no reasigna un ingreso antiguo cuyo documento no cambió.
            $this->assertSourceReferences($context, $unit);
            $kind = $cached->kind;
            foreach ($cached->entries()->get() as $entry) {
                $entries[$entry->wallet_id] = (int) $entry->amount_minor;
            }
            $repayments = WalletDebtEntry::query()->where('user_id', $context->user->id)->where('transaction_id', $cached->id)->get()
                ->map(fn (WalletDebtEntry $entry): array => ['borrower_wallet_id' => $entry->borrower_wallet_id, 'lender_wallet_id' => $entry->lender_wallet_id, 'amount_minor' => $entry->amount_minor])->all();
            $extras = WalletExtraApplication::query()->where('user_id', $context->user->id)->where('transaction_id', $cached->id)->get()
                ->map(fn (WalletExtraApplication $extra): array => ['wallet_id' => $extra->wallet_id, 'month' => $extra->month])->all();
            if (count($unit) === 2) {
                foreach ($unit as $item) {
                    if ($item['tipo'] === 'gasto') {
                        $document = $item;
                        $id = $item['id'];
                        $date = SourceValue::date($item['fecha_operacion'] ?? $item['created_at'] ?? null);
                    }
                }
            } elseif (empty($document['hucha_id']) && empty($document['reparto_aplicado']['saldos'])) {
                $context->report->incident($kind === 'expense' ? 'gasto_sin_hucha' : 'ingreso_sin_reparto_registrado', $id);
            }
        } elseif (count($unit) === 2) {
            $kind = 'transfer';
            foreach ($unit as $item) {
                $wallet = $context->wallet($item['hucha_id'] ?? null);
                $entries[$wallet->id] = $item['tipo'] === 'gasto' ? -$amount : $amount;
                if ($item['tipo'] === 'gasto') {
                    $document = $item;
                    $id = $item['id'];
                    $date = SourceValue::date($item['fecha_operacion'] ?? $item['created_at'] ?? null);
                }
            }
            $context->report->incident('transferencia_descripcion_del_gasto', $id);
        } elseif ($kind === 'income' && ! empty($document['reparto_aplicado']['saldos'])) {
            $distribution = $document['reparto_aplicado']['saldos'];
            if (! is_array($distribution)) {
                throw new ImportSkipped('reparto_invalido');
            }
            foreach ($distribution as $sourceId => $share) {
                $wallet = $context->wallet($sourceId);
                $entries[$wallet->id] = SourceValue::minor($share, $context->report, $id);
            }
            $difference = WalletBalances::sum([$amount, -WalletBalances::sum($entries)]);
            if ($difference !== 0) {
                $wallet = $context->fallback();
                $entries[$wallet->id] = WalletBalances::sum([$entries[$wallet->id] ?? 0, $difference]);
                $context->report->incident('reparto_no_cuadra', $id);
            }
            foreach ($document['reparto_aplicado']['deudas'] ?? [] as $borrowerId => $debt) {
                try {
                    if (! is_array($debt)) {
                        throw new ImportSkipped('devolucion_deuda_invalida');
                    }
                    $borrower = $context->wallet($borrowerId);
                    $lender = $context->wallet($debt['con'] ?? null);
                    $borrowerDocument = $context->documents['huchas'][$borrowerId];
                    $currentDebt = SourceValue::minor($borrowerDocument['deuda_pendiente'] ?? 0);
                    if ($currentDebt < 0) {
                        throw new ImportSkipped('devolucion_sin_deuda_conciliable');
                    }
                    if ($currentDebt > 0) {
                        $currentLender = $context->wallet($borrowerDocument['deuda_con'] ?? null);
                        if ($currentLender->id === $borrower->id) {
                            throw new ImportSkipped('devolucion_sin_deuda_conciliable');
                        }
                    }
                    $returned = SourceValue::minor($debt['importe'] ?? null, $context->report, $id);
                    if ($borrower->id === $lender->id || $returned <= 0) {
                        throw new ImportSkipped('devolucion_deuda_invalida');
                    }
                    $repayments[] = ['borrower_wallet_id' => $borrower->id, 'lender_wallet_id' => $lender->id, 'amount_minor' => -$returned];
                } catch (ImportSkipped $exception) {
                    // No consumir el hash de un ingreso con deuda incompleta: una
                    // exportación posterior puede aportar la información que falta.
                    throw $exception;
                }
            }
            foreach ($document['reparto_aplicado']['extras'] ?? [] as $walletId => $month) {
                try {
                    $wallet = $context->wallet($walletId);
                    if (! is_string($month) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month) !== 1) {
                        throw new ImportSkipped('extra_mes_invalido');
                    }
                    $extras[] = ['wallet_id' => $wallet->id, 'month' => $month];
                } catch (ImportSkipped $exception) {
                    if ($exception->getMessage() === 'hucha_referenciada_inexistente') {
                        throw $exception;
                    }
                    $context->report->incident($exception->getMessage(), $id);
                }
            }
        } else {
            if (! empty($document['hucha_id'])) {
                $wallet = $context->wallet($document['hucha_id']);
            } else {
                $wallet = $context->fallback($kind === 'expense');
                $context->report->incident($kind === 'expense' ? 'gasto_sin_hucha' : 'ingreso_sin_reparto_registrado', $id);
            }
            $entries[$wallet->id] = $kind === 'expense' ? -$amount : $amount;
        }
        $entries = array_filter($entries, fn (int $share): bool => $share !== 0);
        if ($entries === []) {
            throw new ImportSkipped('reparto_sin_asientos');
        }
        foreach ($context->wallets as $wallet) {
            if (isset($entries[$wallet->id]) && $wallet->currency !== $currency) {
                throw new ImportSkipped('divisa_movimiento_incompatible');
            }
        }
        foreach ($entries as $share) {
            if (abs($share) > config('flowt.max_amount_minor')) {
                throw new ImportSkipped('reparto_fuera_de_rango');
            }
        }
        $subscriptionId = null;
        if (! empty($document['suscripcion_id'])) {
            $subscription = is_string($document['suscripcion_id']) ? ($context->subscriptions[$document['suscripcion_id']] ?? null) : null;
            if ($subscription === null || $kind !== 'expense') {
                $context->report->incident('suscripcion_movimiento_invalida', $id);
            } else {
                $subscriptionId = $subscription->id;
            }
        }
        $bank = isset($document['banco']) && $document['banco'] !== '' ? SourceValue::text($document['banco'], 100) : null;
        $rows = [];
        foreach ($entries as $walletId => $share) {
            $rows[] = ['wallet_id' => $walletId, 'amount_minor' => $share];
        }

        return ['kind' => $kind, 'amount_minor' => $amount, 'concept' => SourceValue::text($document['concepto'] ?? null, 500),
            'occurred_at' => $date, 'category_id' => $context->category($document['categoria'] ?? null, $kind, $id),
            'subscription_id' => $subscriptionId, 'notes' => SourceValue::description($document['notes'] ?? null, PHP_INT_MAX),
            'entries' => $rows, 'repayments' => $repayments, 'extras' => $extras, 'bank' => $bank,
            'original_concept' => SourceValue::description($document['original_concept'] ?? null, PHP_INT_MAX)];
    }

    private function cachedAccounting(ImportContext $context, array $unit): ?Transaction
    {
        $targetId = null;
        foreach ($unit as $id => $document) {
            $mapping = $context->mapping('movimientos', $id);
            $financial = $context->mapping('movimientos_financial', $id);
            if ($mapping === null || ! $context->unchanged($financial, $this->financialDocument($document))
                || ($targetId !== null && $mapping->getAttribute('target_id') !== $targetId)) {
                return null;
            }
            $targetId = $mapping->getAttribute('target_id');
        }
        $transaction = Transaction::query()->where('user_id', $context->user->id)->whereKey($targetId)->first();
        $document = reset($unit);
        $kind = count($unit) === 2 ? 'transfer' : match ($document['tipo'] ?? null) {
            'ingreso' => 'income', 'gasto' => 'expense', default => null,
        };

        return $transaction !== null && ! $transaction->isVoided() && $transaction->kind === $kind ? $transaction : null;
    }

    private function assertSourceReferences(ImportContext $context, array $unit): void
    {
        foreach ($unit as $document) {
            if (! empty($document['hucha_id'])) {
                $context->wallet($document['hucha_id']);
            }
            $distribution = $document['reparto_aplicado'] ?? [];
            foreach (array_keys($distribution['saldos'] ?? []) as $walletId) {
                $context->wallet($walletId);
            }
            foreach ($distribution['deudas'] ?? [] as $walletId => $debt) {
                if (is_array($debt)) {
                    $context->wallet($walletId);
                    $context->wallet($debt['con'] ?? null);
                }
            }
            foreach (array_keys($distribution['extras'] ?? []) as $walletId) {
                $context->wallet($walletId);
            }
        }
    }

    private function persist(ImportContext $context, array $unit, array $data): void
    {
        $existing = [];
        $mappings = [];
        foreach ($unit as $id => $document) {
            $mapping = $context->mapping('movimientos', $id);
            $mappings[$id] = $mapping;
            if ($mapping !== null) {
                $transaction = Transaction::query()->where('user_id', $context->user->id)->whereKey($mapping->getAttribute('target_id'))->firstOrFail();
                $existing[$transaction->id] = $transaction;
            }
        }
        $transaction = count($existing) === 1 ? array_values($existing)[0] : null;
        $sameAccounting = $transaction !== null && ! $transaction->isVoided() && $this->sameAccounting($transaction, $data);
        foreach ($unit as $id => $document) {
            $financialMapping = $context->mapping('movimientos_financial', $id);
            if ($financialMapping !== null && ! $context->unchanged($financialMapping, $this->financialDocument($document))) {
                $sameAccounting = false;
            }
        }
        if (! $sameAccounting) {
            foreach ($existing as $old) {
                $this->void->execute($context->user, $old->id, deferDebtValidation: true);
            }
            $transaction = $this->post->execute($context->user->id, $data, 'migration', historicalImport: true);
            foreach ($data['repayments'] as $repayment) {
                WalletDebtEntry::query()->create(['user_id' => $context->user->id, 'transaction_id' => $transaction->id, ...$repayment]);
            }
            foreach ($data['extras'] as $extra) {
                WalletExtraApplication::query()->create(['user_id' => $context->user->id, 'transaction_id' => $transaction->id, ...$extra]);
            }
        }
        $changed = ! $sameAccounting;
        foreach ($unit as $id => $document) {
            $changed = $changed || ! $context->unchanged($mappings[$id], $document);
        }
        if ($changed) {
            if ($sameAccounting) {
                $transaction = $this->update->execute($context->user->id, $transaction->id, array_intersect_key($data,
                    array_flip(['concept', 'category_id', 'notes', 'occurred_at', 'subscription_id']))) ?? throw new ImportSkipped('movimiento_destino_inexistente');
            }
            $accountId = $data['bank'] === null ? null : $this->banks->named($context, $data['bank'])->getKey();
            // Estas columnas descriptivas pertenecen a la base de importación, no al fillable histórico.
            $transaction->forceFill(['financial_account_id' => $accountId, 'original_concept' => $data['original_concept']]);
            if ($transaction->isDirty()) {
                $transaction->save();
            }
        }
        foreach ($unit as $id => $document) {
            $context->transactions[$id] = $transaction;
            $mapping = $mappings[$id];
            $result = $mapping === null ? 'created' : (! $sameAccounting ? 'reposted' : ($context->unchanged($mapping, $document) ? 'unchanged' : 'updated'));
            $context->report->count('movimientos', $result);
            if ($result !== 'unchanged') {
                $context->remember('movimientos', $id, $document, $transaction);
            }
            if ($result !== 'unchanged' || $context->mapping('movimientos_financial', $id) === null) {
                $context->remember('movimientos_financial', $id, $this->financialDocument($document), $transaction);
            }
        }
    }

    /** Un segundo hash evita guardar el documento privado para detectar cambios
     * contables de origen que, por redondeo, producen los mismos céntimos. */
    private function financialDocument(array $document): array
    {
        return array_intersect_key($document, array_flip(['tipo', 'importe', 'hucha_id', 'reparto_aplicado', 'transfer_id', 'moneda']));
    }

    private function sameAccounting(Transaction $transaction, array $data): bool
    {
        $entries = $transaction->entries()->get()->map(fn ($entry): array => ['wallet_id' => $entry->wallet_id, 'amount_minor' => (int) $entry->amount_minor])->all();
        $debts = WalletDebtEntry::query()->where('user_id', $transaction->user_id)->where('transaction_id', $transaction->id)->get()
            ->map(fn (WalletDebtEntry $entry): array => ['borrower_wallet_id' => $entry->borrower_wallet_id, 'lender_wallet_id' => $entry->lender_wallet_id, 'amount_minor' => $entry->amount_minor])->all();
        $extras = WalletExtraApplication::query()->where('user_id', $transaction->user_id)->where('transaction_id', $transaction->id)->get()
            ->map(fn (WalletExtraApplication $extra): array => ['wallet_id' => $extra->wallet_id, 'month' => $extra->month])->all();

        return $transaction->kind === $data['kind'] && $transaction->amount_minor === $data['amount_minor']
            && $this->sorted($entries) === $this->sorted($data['entries'])
            && $this->sorted($debts) === $this->sorted($data['repayments']) && $this->sorted($extras) === $this->sorted($data['extras']);
    }

    private function sorted(array $rows): array
    {
        $hashes = array_map(fn (array $row): string => SourceValue::hash($row), $rows);
        sort($hashes, SORT_STRING);

        return $hashes;
    }
}

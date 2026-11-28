<?php

namespace Flowt\Imports\Collections;

use Flowt\Imports\ImportContext;
use Flowt\Imports\ImportSkipped;
use Flowt\Imports\SourceValue;
use Flowt\Wallets\Actions\CreateWallet;
use Flowt\Wallets\Actions\UpdateWallet;
use Flowt\Wallets\Models\Wallet;

class WalletImporter
{
    public function __construct(private CreateWallet $create, private UpdateWallet $update) {}

    public function execute(ImportContext $context): void
    {
        $documents = $context->documents('huchas');
        uasort($documents, fn (array $a, array $b): int => [($a['orden'] ?? 0), $a['id']] <=> [($b['orden'] ?? 0), $b['id']]);
        $planned = [];
        $claimed = [];
        foreach ($documents as $id => $document) {
            try {
                $data = $this->transform($context, $document);
                if ($data['is_active'] && in_array($data['wallet_type'], Wallet::UNIQUE_TYPES, true)) {
                    if (isset($claimed[$data['wallet_type']])) {
                        $context->report->incident('cartera_unica_duplicada', $id);
                        $data['wallet_type'] = 'standard';
                    } else {
                        $claimed[$data['wallet_type']] = $id;
                    }
                }
                $mapping = $context->mapping('huchas', $id);
                $wallet = $mapping === null ? new Wallet : Wallet::withTrashed()->where('user_id', $context->user->id)
                    ->whereKey($mapping->getAttribute('target_id'))->firstOrFail();
                if ($wallet->exists && $wallet->currency !== $data['currency']) {
                    throw new ImportSkipped('divisa_cartera_cambiada');
                }
                // No se reasigna una cartera local de otro origen para resolver una colisión.
                if ($data['is_active'] && in_array($data['wallet_type'], Wallet::UNIQUE_TYPES, true)
                    && Wallet::query()->where('user_id', $context->user->id)->where('wallet_type', $data['wallet_type'])
                        ->where('currency', $data['currency'])->where('is_active', true)
                        ->when($wallet->exists, fn ($query) => $query->where('id', '!=', $wallet->id))
                        ->whereNotIn('id', $this->mappedIds($context))->exists()) {
                    $context->report->incident('cartera_unica_local_existente', $id);
                    $data['wallet_type'] = 'standard';
                }
                $planned[$id] = [$wallet, $data, $mapping];
            } catch (ImportSkipped $exception) {
                $context->report->skip('huchas', $id, $exception->getMessage());
            }
        }
        // Liberar solo los tipos que van a cambiar antes de aplicar el nuevo orden de prioridad.
        foreach ($planned as [$wallet, $data]) {
            if ($wallet->exists && in_array($wallet->wallet_type, Wallet::UNIQUE_TYPES, true)
                && ($wallet->wallet_type !== $data['wallet_type'] || ! $data['is_active'])) {
                $wallet->update(['wallet_type' => 'standard']);
            }
        }
        foreach ($planned as $id => [$wallet, $data, $mapping]) {
            $same = $context->unchanged($mapping, $documents[$id]);
            $new = ! $wallet->exists;
            // La sincronización deriva la aportación/objetivo de suscripciones. Un hash
            // idéntico no restaura esos valores de origen ni cambia updated_at.
            if ($same && ! $wallet->trashed() && $wallet->wallet_type === $data['wallet_type'] && $wallet->is_active === $data['is_active']) {
                $context->wallets[$id] = $wallet;
                $context->report->count('huchas', 'unchanged');

                continue;
            }
            $restoring = $wallet->trashed();
            $wallet->fill([...$data, 'user_id' => $context->user->id]);
            if ($restoring) {
                $wallet->deleted_at = null;
            }
            $dirty = $wallet->isDirty();
            if ($new) {
                $wallet = $this->create->execute($context->user, $data, historicalImport: true);
            } elseif ($restoring) {
                $wallet->save();
            } elseif ($dirty) {
                $wallet = $this->update->execute($context->user, $wallet->id, $data, historicalImport: true);
            }
            $context->wallets[$id] = $wallet;
            $context->report->count('huchas', $new ? 'created' : ($same && ! $dirty ? 'unchanged' : 'updated'));
            if (! $same || $new) {
                $context->remember('huchas', $id, $documents[$id], $wallet);
            }
        }
        foreach ($planned as $id => [$wallet]) {
            $wallet = $context->wallets[$id];
            $document = $documents[$id];
            $source = $document['subsanar_con'] ?? null;
            $sourceId = null;
            if ($source !== null && $source !== '') {
                if (! is_string($source) || ! isset($context->wallets[$source]) || $source === $id) {
                    $context->report->incident('subsanar_hucha_invalida', $id);
                } else {
                    $sourceId = $context->wallets[$source]->id;
                }
            }
            $wallet->top_up_source_wallet_id = $sourceId;
            if ($wallet->isDirty()) {
                $context->wallets[$id] = $this->update->execute($context->user, $wallet->id, ['top_up_source_wallet_id' => $sourceId], historicalImport: true);
            }
            if (isset($document['extra_ultimo'])) {
                $context->report->incident('extra_ultimo_solo_referencia', $id);
            }
        }
    }

    private function mappedIds(ImportContext $context): array
    {
        $ids = [];
        foreach (array_keys($context->documents['huchas']) as $id) {
            $mapping = $context->mapping('huchas', $id);
            if ($mapping !== null) {
                $ids[] = $mapping->getAttribute('target_id');
            }
        }

        return $ids;
    }

    private function transform(ImportContext $context, array $document): array
    {
        $id = $document['id'];
        $money = fn (mixed $value): int => SourceValue::minor($value, $context->report, $id);
        $marks = array_filter(['primary' => SourceValue::boolean($document['es_principal'] ?? false),
            'subscriptions' => SourceValue::boolean($document['es_suscripciones'] ?? false), 'cash' => SourceValue::boolean($document['es_metalico'] ?? false),
            'internal' => SourceValue::boolean($document['es_interno'] ?? false)]);
        if (count($marks) > 1) {
            $context->report->incident('cartera_varias_marcas', $id);
        }
        $allocation = match ($document['tipo_aportacion'] ?? null) {
            'flat' => 'fixed', 'porcentaje' => 'percentage', 'resto' => 'remainder', default => 'none',
        };
        if ($allocation === 'none') {
            $context->report->incident('aportacion_desconocida', $id);
        }
        $fixed = $allocation === 'fixed' ? $money($document['valor_aportacion'] ?? null) : null;
        $points = $allocation === 'percentage' ? SourceValue::minor($document['valor_aportacion'] ?? null, $context->report, $id, 'porcentaje_redondeado') : null;
        $goal = isset($document['objetivo']) ? $money($document['objetivo']) : null;
        $extra = isset($document['extra_importe']) ? $money($document['extra_importe']) : null;
        $target = isset($document['subsanar_hasta']) ? $money($document['subsanar_hasta']) : null;
        // La cuota solo tiene sentido como tope positivo; cero o ausente es «sin plazos», igual que en origen.
        $installment = isset($document['deuda_cuota']) ? $money($document['deuda_cuota']) : null;
        $order = $document['orden'] ?? 0;
        $months = $document['extra_meses'] ?? [];
        if (($fixed !== null && $fixed < 0) || ($points !== null && ($points < 0 || $points > 10000))
            || ($goal !== null && $goal < 0) || ($extra !== null && $extra < 0) || ($target !== null && $target < 0) || ($installment !== null && $installment < 0)
            || ! is_int($order) || $order < 0 || $order > 2_147_483_647 || ! is_array($months)
            || array_filter($months, fn (mixed $month): bool => ! is_int($month) || $month < 1 || $month > 12) !== []) {
            throw new ImportSkipped('configuracion_cartera_invalida');
        }

        return ['name' => SourceValue::text($document['nombre'] ?? null, 100), 'currency' => $context->baseCurrency(),
            'wallet_type' => array_key_first($marks) ?? 'standard', 'allocation_type' => $allocation,
            'fixed_allocation_minor' => $fixed, 'allocation_basis_points' => $points,
            'goal_amount_minor' => $goal, 'cap_at_goal' => SourceValue::boolean($document['tope_objetivo'] ?? false),
            'sort_order' => $order, 'is_active' => SourceValue::boolean(array_key_exists('activa', $document) ? $document['activa'] : true),
            'extra_allocation_minor' => $extra, 'extra_allocation_months' => array_values(array_unique($months)),
            'top_up_target_minor' => $target, 'debt_installment_minor' => $installment === 0 ? null : $installment];
    }
}

<?php

namespace Flowt\Imports\Collections;

use Flowt\Banks\Actions\BankMutation;
use Flowt\Imports\ImportContext;
use Flowt\Imports\ImportSkipped;
use Flowt\Imports\SourceValue;
use Flowt\Transactions\Models\FinancialAccount;
use Illuminate\Support\Carbon;

class BankImporter
{
    public function execute(ImportContext $context): void
    {
        foreach ($context->documents('bancos') as $id => $document) {
            try {
                $name = SourceValue::text($document['nombre'] ?? null, 100);
                $mapping = $context->mapping('bancos', $id);
                if ($context->unchanged($mapping, $document)) {
                    $context->report->count('bancos', 'unchanged');

                    continue;
                }
                $account = $mapping === null ? $this->named($context, $name) : FinancialAccount::query()
                    ->where('user_id', $context->user->id)->whereKey($mapping->getAttribute('target_id'))->firstOrFail();
                $balance = null;
                $date = null;
                if (! isset($document['ancla_saldo'], $document['ancla_fecha'])) {
                    $context->report->incident('ancla_banco_incompleta', $id);
                } else {
                    try {
                        $balance = SourceValue::minor($document['ancla_saldo'], $context->report, $id);
                        $date = Carbon::parse(SourceValue::date($document['ancla_fecha']))->utc()->startOfSecond();
                    } catch (ImportSkipped $exception) {
                        $balance = null;
                        $date = null;
                        $context->report->incident($exception->getMessage(), $id);
                    }
                }
                $offset = null;
                if (isset($document['ultimo_desfase'])) {
                    try {
                        $offset = SourceValue::minor($document['ultimo_desfase'], $context->report, $id);
                    } catch (ImportSkipped $exception) {
                        $context->report->incident($exception->getMessage(), $id);
                    }
                }
                $catalogKey = str_starts_with($id, 'custom_') ? null : $id;
                if ($catalogKey !== null && mb_strlen($catalogKey) > 80) {
                    // El id del mapeo admite más caracteres que la clave de catálogo.
                    // Conservar banco y enlaces sin inventar una clave truncada.
                    $context->report->incident('catalogo_banco_fuera_de_rango', $id);
                    $catalogKey = null;
                }
                $account->fill([
                    'name' => $name, 'catalog_key' => $catalogKey,
                    'anchor_balance_minor' => $balance, 'anchored_at' => $date, 'last_offset_minor' => $offset,
                ]);
                if ($account->isDirty()) {
                    $account->save();
                }
                $context->remember('bancos', $id, $document, $account);
                $context->report->count('bancos', $mapping === null ? 'created' : 'updated');
            } catch (ImportSkipped $exception) {
                $context->report->skip('bancos', $id, $exception->getMessage());
            }
        }
    }

    public function named(ImportContext $context, string $name): FinancialAccount
    {
        $key = BankMutation::nameKey($name);
        $account = FinancialAccount::query()->where('user_id', $context->user->id)->where('is_active', true)->orderBy('id')->get()
            ->first(fn (FinancialAccount $bank): bool => BankMutation::nameKey($bank->name) === $key);
        if ($account === null) {
            $account = new FinancialAccount;
            $account->forceFill(['user_id' => $context->user->id, 'name' => $name, 'currency' => $context->baseCurrency()])->save();
            // También deja trazabilidad cuando solo existe el texto banco de un movimiento.
            $context->remember('bancos_inferidos', hash('sha256', $name), ['nombre' => $name, 'currency' => $context->baseCurrency()], $account);
        }

        return $account;
    }
}

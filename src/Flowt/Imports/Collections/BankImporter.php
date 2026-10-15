<?php

namespace Flowt\Imports\Collections;

use Flowt\Imports\ImportContext;
use Flowt\Imports\ImportSkipped;
use Flowt\Imports\SourceValue;
use Flowt\Transactions\Models\FinancialAccount;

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
                if ($account->getAttribute('name') !== $name) {
                    $account->forceFill(['name' => $name])->save();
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
        $account = FinancialAccount::query()->where('user_id', $context->user->id)->where('name', $name)->first();
        if ($account === null) {
            $account = new FinancialAccount;
            $account->forceFill(['user_id' => $context->user->id, 'name' => $name, 'currency' => $context->baseCurrency()])->save();
            // También deja trazabilidad cuando solo existe el texto banco de un movimiento.
            $context->remember('bancos_inferidos', hash('sha256', $name), ['nombre' => $name, 'currency' => $context->baseCurrency()], $account);
        }

        return $account;
    }
}

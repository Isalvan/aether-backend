<?php

namespace Flowt\Imports;

use Flowt\Categories\Models\Category;
use Flowt\Imports\Models\MigrationIdMapping;
use Flowt\Imports\Models\MigrationRun;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Database\Eloquent\Model;
use Platform\Identity\Models\User;

class ImportContext
{
    public const SOURCE = 'flowt_firestore';

    /** @var array<string, Wallet> */
    public array $wallets = [];

    /** @var array<string, Subscription> */
    public array $subscriptions = [];

    /** @var array<string, Transaction> */
    public array $transactions = [];

    public array $documents = [];

    public function __construct(public User $user, public ImportReport $report, public MigrationRun $run, public array $export) {}

    public function documents(string $collection): array
    {
        $result = [];
        foreach ($this->export['collections'][$collection] as $document) {
            $this->report->count($collection, 'read');
            if (array_key_exists('id_propietario', $document) && $document['id_propietario'] !== $this->export['owner_uid']) {
                $this->report->skip($collection, $document['id'], 'otro_propietario');

                continue;
            }
            $result[$document['id']] = $document;
        }
        $this->documents[$collection] = $result;

        return $result;
    }

    public function mapping(string $collection, string $id): ?MigrationIdMapping
    {
        return MigrationIdMapping::query()->where('source', self::SOURCE)->where('user_id', $this->user->id)
            ->where('source_entity', $collection)->where('source_id', $id)->first();
    }

    public function remember(string $collection, string $id, array $document, Model $target): void
    {
        $mapping = $this->mapping($collection, $id) ?? new MigrationIdMapping;
        $mapping->forceFill(['source' => self::SOURCE, 'user_id' => $this->user->id,
            'migration_run_id' => $this->run->getKey(), 'source_entity' => $collection, 'source_id' => $id,
            'target_table' => $target->getTable(), 'target_id' => $target->getKey(), 'source_hash' => SourceValue::hash($document)]);
        if ($mapping->isDirty()) {
            $mapping->save();
        }
    }

    public function unchanged(?MigrationIdMapping $mapping, array $document): bool
    {
        return $mapping !== null && $mapping->getAttribute('source_hash') === SourceValue::hash($document);
    }

    public function fallback(bool $expense = false): Wallet
    {
        $active = collect($this->wallets)->filter(fn (Wallet $wallet): bool => $wallet->is_active)
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']]);
        $primary = $active->firstWhere('wallet_type', 'primary');
        $remainder = $active->firstWhere('allocation_type', 'remainder');

        return ($expense ? $primary ?? $remainder : $remainder ?? $primary) ?? $active->first()
            ?? throw new ImportSkipped('sin_cartera_disponible');
    }

    /** Divisa declarada para las colecciones sin campo moneda; nunca se convierte dinero. */
    public function baseCurrency(): string
    {
        $settings = $this->export['collections']['settings'];
        $currency = $settings['divisa'] ?? 'EUR';

        return (! array_key_exists('id_propietario', $settings) || $settings['id_propietario'] === $this->export['owner_uid'])
            && is_string($currency) && in_array($currency, config('flowt.currencies'), true) ? $currency : 'EUR';
    }

    public function wallet(mixed $id): Wallet
    {
        return (is_string($id) || is_int($id)) && isset($this->wallets[$id]) ? $this->wallets[$id] : throw new ImportSkipped('hucha_referenciada_inexistente');
    }

    public function category(mixed $code, string $kind, string $sourceId): ?string
    {
        if ($code === null || $code === '' || $code === 'sin_categorizar' || $kind === 'transfer') {
            return null;
        }
        if (! is_string($code)) {
            $this->report->incident('categoria_desconocida_o_incompatible', $sourceId);

            return null;
        }
        $mapping = $this->mapping('categorias', $code);
        $category = $mapping === null
            ? Category::query()->whereNull('user_id')->where('code', $code)->first()
            : Category::query()->where('user_id', $this->user->id)->whereKey($mapping->getAttribute('target_id'))->first();
        if ($category === null || ! $category->appliesTo($kind)) {
            $this->report->incident('categoria_desconocida_o_incompatible', $sourceId);

            return null;
        }

        return $category->id;
    }
}

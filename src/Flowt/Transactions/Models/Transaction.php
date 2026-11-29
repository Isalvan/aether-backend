<?php

namespace Flowt\Transactions\Models;

use Flowt\Categories\Models\Category;
use Flowt\Receipts\Models\Receipt;
use Flowt\Subscriptions\Models\Subscription;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;
use Platform\System\Traits\HasUuidV7;

/**
 * Movimiento financiero: describe la operación real. Su efecto sobre las carteras está en sus asientos.
 * Un movimiento contabilizado no se borra ni cambia de importe: se anula.
 *
 * @property string $id
 * @property string $user_id
 * @property string $kind
 * @property string $status
 * @property string $concept
 * @property int $amount_minor
 * @property string $currency
 * @property Carbon $occurred_at
 * @property string|null $category_id
 * @property string|null $subscription_id
 * @property string|null $financial_account_id
 * @property string|null $original_concept
 * @property string $source
 * @property string|null $notes
 * @property string|null $tax_kind
 * @property string|null $suggested_tax_kind
 * @property Carbon|null $tax_reviewed_at
 * @property int $review_version
 * @property list<string> $review_protected_fields
 * @property array<string, array<string, string>> $field_provenance
 * @property bool $is_internal
 * @property string|null $suggested_category_id
 * @property string|null $suggested_category_confidence
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $posted_at
 * @property Carbon|null $voided_at
 */
class Transaction extends Model
{
    use HasUuidV7;

    public const KIND_INCOME = 'income';

    public const KIND_EXPENSE = 'expense';

    public const KIND_TRANSFER = 'transfer';

    public const KIND_ADJUSTMENT = 'adjustment';

    public const STATUS_POSTED = 'posted';

    public const STATUS_VOIDED = 'voided';

    public const SOURCE_MANUAL = 'manual';

    protected $table = 'flowt_transactions';

    protected $fillable = [
        'user_id', 'kind', 'status', 'concept', 'amount_minor', 'currency', 'occurred_at',
        'category_id', 'subscription_id', 'financial_account_id', 'original_concept', 'source', 'notes', 'posted_at',
        'tax_kind', 'suggested_tax_kind', 'tax_reviewed_at',
        'review_version', 'review_protected_fields', 'field_provenance',
        'is_internal', 'suggested_category_id', 'suggested_category_confidence',
    ];

    /** Valores por defecto de la base, para que un movimiento recién creado los tenga sin recargarlo. */
    protected $attributes = ['is_internal' => false, 'review_version' => 0, 'review_protected_fields' => '[]', 'field_provenance' => '{}'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Un movimiento no se elimina: se anula.'));
        // Defensa del libro frente a cualquier código que no pase por las acciones: una vez contabilizado,
        // un movimiento solo admite editar sus campos descriptivos o pasar a anulado, y anulado ya no cambia.
        static::updating(function (Transaction $transaction): void {
            if ($transaction->getOriginal('status') === self::STATUS_VOIDED) {
                throw new LogicException('Un movimiento anulado no se modifica.');
            }
            if ($transaction->isDirty(['user_id', 'kind', 'amount_minor', 'currency', 'source', 'posted_at'])) {
                throw new LogicException('Los datos contables de un movimiento no se modifican: se anula y se crea otro.');
            }
            if ($transaction->isDirty('status') && $transaction->status !== self::STATUS_VOIDED) {
                throw new LogicException('Un movimiento contabilizado solo puede pasar a anulado.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'occurred_at' => 'datetime',
            'posted_at' => 'datetime',
            'voided_at' => 'datetime',
            'tax_reviewed_at' => 'datetime',
            'review_version' => 'integer',
            'review_protected_fields' => 'array',
            'field_provenance' => 'array',
            'is_internal' => 'boolean',
        ];
    }

    public function isVoided(): bool
    {
        return $this->status === self::STATUS_VOIDED;
    }

    /**
     * Efecto neto por cartera, en el orden del primer asiento. Un gasto que la revisión cambia de cartera conserva sus
     * asientos originales y suma otros que lo compensan: aquí solo queda dónde está el dinero ahora.
     *
     * @return list<TransactionEntry> Asientos sintéticos (sin guardar) con el neto de cada cartera distinto de cero.
     */
    public function netEntries(): array
    {
        $net = [];
        foreach ($this->entries->sortBy([['created_at', 'asc'], ['id', 'asc']]) as $entry) {
            if (! isset($net[$entry->wallet_id])) {
                $net[$entry->wallet_id] = (new TransactionEntry)->forceFill([
                    'transaction_id' => $this->id, 'user_id' => $entry->user_id, 'wallet_id' => $entry->wallet_id, 'amount_minor' => 0,
                ]);
                if ($entry->relationLoaded('wallet')) {
                    $net[$entry->wallet_id]->setRelation('wallet', $entry->wallet);
                }
            }
            $net[$entry->wallet_id]->amount_minor += $entry->amount_minor;
        }

        return array_values(array_filter($net, fn (TransactionEntry $entry): bool => $entry->amount_minor !== 0));
    }

    /** @return HasMany<TransactionEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(TransactionEntry::class);
    }

    /** @return BelongsTo<FinancialAccount, $this> */
    public function financialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class)->withTrashed();
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class)->withTrashed();
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class)->withTrashed();
    }

    /** @return BelongsTo<Category, $this> */
    public function suggestedCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'suggested_category_id')->withTrashed();
    }

    /** @return HasOne<Receipt, $this> */
    public function receipt(): HasOne
    {
        return $this->hasOne(Receipt::class);
    }

    /** @return HasMany<TransactionDismissal, $this> */
    public function dismissals(): HasMany
    {
        return $this->hasMany(TransactionDismissal::class);
    }
}

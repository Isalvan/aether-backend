<?php

namespace Flowt\Reviews;

use Flowt\Transactions\Models\Transaction;

/**
 * Qué campos de un movimiento puede tocar la revisión automática. Igual que Flowt: un campo protegido o elegido a mano
 * no se toca, y una categoría histórica sin procedencia tampoco (no debe convertirse en decisión de la IA en silencio).
 */
final class ReviewFields
{
    public const FIELDS = ['concept', 'category_id', 'subscription_id', 'wallet_id'];

    public static function locked(Transaction $transaction, string $field): bool
    {
        $provenance = $transaction->field_provenance ?? [];
        if (in_array($field, $transaction->review_protected_fields ?? [], true) || ($provenance[$field]['source'] ?? null) === 'manual') {
            return true;
        }

        return $field === 'category_id' && $transaction->category_id !== null && ! array_key_exists($field, $provenance);
    }

    /**
     * Decisión del usuario: los campos quedan protegidos frente a la revisión y la versión sube. No guarda.
     *
     * @param  list<string>  $fields
     */
    public static function markManual(Transaction $transaction, array $fields, string $detail = 'user'): void
    {
        $fields = array_values(array_intersect($fields, self::FIELDS));
        $protected = array_values(array_unique([...($transaction->review_protected_fields ?? []), ...$fields]));
        sort($protected);
        $provenance = $transaction->field_provenance ?? [];
        foreach ($fields as $field) {
            $provenance[$field] = ['source' => 'manual', 'source_detail' => $detail];
        }
        $transaction->review_protected_fields = $protected;
        $transaction->field_provenance = $provenance;
        $transaction->review_version = $transaction->review_version + 1;
    }

    /**
     * Cartera de la que sale un gasto: la única con efecto neto igual a todo el importe. Tras un cambio de cartera con
     * excedente, la antigua puede quedar con parte negativa y la de resto con la misma parte positiva; la que paga sigue
     * siendo la que lleva el importe entero. Null si no hay exactamente una.
     */
    public static function expenseWallet(Transaction $transaction): ?string
    {
        $full = array_values(array_filter($transaction->netEntries(), fn ($entry): bool => $entry->amount_minor === -$transaction->amount_minor));

        return count($full) === 1 ? $full[0]->wallet_id : null;
    }
}

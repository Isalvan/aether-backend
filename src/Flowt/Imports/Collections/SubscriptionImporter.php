<?php

namespace Flowt\Imports\Collections;

use Flowt\Imports\ImportContext;
use Flowt\Imports\ImportSkipped;
use Flowt\Imports\SourceValue;
use Flowt\Subscriptions\Actions\CreateSubscription;
use Flowt\Subscriptions\Actions\SubscriptionValidation;
use Flowt\Subscriptions\Actions\UpdateSubscription;
use Flowt\Subscriptions\Models\Subscription;

class SubscriptionImporter
{
    public function __construct(private CreateSubscription $create, private UpdateSubscription $update) {}

    public function execute(ImportContext $context): void
    {
        foreach ($context->documents('suscripciones') as $id => $document) {
            try {
                $mapping = $context->mapping('suscripciones', $id);
                $subscription = $mapping === null ? new Subscription : Subscription::withTrashed()->where('user_id', $context->user->id)
                    ->whereKey($mapping->getAttribute('target_id'))->firstOrFail();
                if ($subscription->exists && $subscription->currency !== $context->baseCurrency()) {
                    throw new ImportSkipped('divisa_suscripcion_cambiada');
                }
                if ($context->unchanged($mapping, $document) && ! $subscription->trashed()) {
                    $context->subscriptions[$id] = $subscription;
                    $context->report->count('suscripciones', 'unchanged');

                    continue;
                }
                $start = substr(SourceValue::date($document['fecha_inicio'] ?? $document['created_at'] ?? null), 0, 10);
                $frequency = match ($document['frecuencia'] ?? null) {
                    'mensual' => 'monthly', 'trimestral' => 'quarterly', 'semestral' => 'semiannual', 'anual' => 'annual',
                    default => throw new ImportSkipped('frecuencia_desconocida'),
                };
                $color = $document['color'] ?? Subscription::DEFAULT_COLOR;
                $color = is_string($color) ? strtolower(trim($color)) : $color;
                if (! is_string($color) || preg_match('/^#[0-9a-f]{6}$/D', $color) !== 1) {
                    $color = Subscription::DEFAULT_COLOR;
                    $context->report->incident('color_suscripcion_invalido', $id);
                }
                $category = $document['categoria'] ?? 'otros';
                if (! in_array($category, Subscription::CATEGORIES, true)) {
                    $category = 'otros';
                    $context->report->incident('categoria_suscripcion_desconocida', $id);
                }
                $amount = SourceValue::minor($document['importe'] ?? null, $context->report, $id);
                $part = isset($document['mi_parte']) ? SourceValue::minor($document['mi_parte'], $context->report, $id) : null;
                $day = $document['dia_pago'] ?? (int) substr($start, 8, 2);
                if ($amount < 0 || ($part !== null && ($part < 0 || $part > $amount)) || ! is_int($day) || $day < 1 || $day > 31) {
                    throw new ImportSkipped('suscripcion_valores_invalidos');
                }
                $walletId = ! empty($document['hucha_id']) ? $context->wallet($document['hucha_id'])->id : null;
                $new = ! $subscription->exists;
                $restoring = $subscription->trashed();
                $data = ['user_id' => $context->user->id, 'name' => SourceValue::text($document['nombre'] ?? null, 100),
                    'currency' => $context->baseCurrency(), 'total_amount_minor' => $amount, 'user_amount_minor' => $part, 'frequency' => $frequency,
                    'start_date' => $start, 'payment_day' => $day, 'category' => $category, 'color' => $color,
                    'is_active' => SourceValue::boolean(array_key_exists('activa', $document) ? $document['activa'] : true), 'wallet_id' => $walletId,
                    'cancel_effective_date' => isset($document['cancel_at']) ? substr(SourceValue::date($document['cancel_at']), 0, 10) : null];
                $subscription->fill($data);
                $subscription->deleted_at = null;
                SubscriptionValidation::execute($subscription, historicalImport: true);
                if ($new) {
                    $subscription = $this->create->execute($context->user, $data, historicalImport: true);
                } elseif ($restoring) {
                    $subscription->save();
                } else {
                    $subscription = $this->update->execute($context->user, $subscription->id, $data, historicalImport: true) ?? throw new ImportSkipped('suscripcion_destino_inexistente');
                }
                $context->subscriptions[$id] = $subscription;
                $context->remember('suscripciones', $id, $document, $subscription);
                $context->report->count('suscripciones', $new ? 'created' : 'updated');
            } catch (ImportSkipped $exception) {
                $context->report->skip('suscripciones', $id, $exception->getMessage());
            }
        }
    }
}

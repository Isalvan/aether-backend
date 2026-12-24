<?php

namespace Flowt\Imports\Collections;

use Flowt\Imports\ImportContext;
use Flowt\Imports\ImportSkipped;
use Flowt\Reviews\Models\CategoryWallet;
use Flowt\Reviews\WalletReassignment;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionDismissal;
use Flowt\Transactions\TaxKind;

/**
 * Datos de la revisión asistida y de los avisos que la app Flowt guarda dentro de cada movimiento: movimiento interno,
 * categoría propuesta, marca de la Renta, campos protegidos y procedencia, versión de revisión y avisos descartados.
 * También las reglas categoría → cartera de review_configuration. Se ejecuta tras importar los movimientos.
 */
class ReviewDataImporter
{
    /** Nombre del campo en Firestore → campo del backend que protege la revisión. */
    private const FIELDS = ['concepto' => 'concept', 'categoria' => 'category_id', 'suscripcion_id' => 'subscription_id', 'hucha_id' => 'wallet_id'];

    /** Marca «Renta» de Flowt → TaxKind. «no» es la marca del usuario que descarta la propuesta. */
    private const TAX_KINDS = ['intereses' => 'interest', 'dividendos' => 'dividends', 'venta_inversion' => 'investment_sale',
        'compra_inversion' => 'investment_purchase', 'pension' => 'pension', 'donativo' => 'donation', 'sindicato' => 'union_fee',
        'colegio' => 'professional_fee', 'alquiler' => 'rent', 'otro' => 'other'];

    private const SOURCE_KEYS = ['es_interno', 'categoria_sugerida', 'categoria_confianza', 'renta', 'renta_sugerida', 'renta_revisada',
        'review_version', 'review_protected_fields', 'field_provenance'];

    public function execute(ImportContext $context): void
    {
        $documents = $context->documents['movimientos'] ?? [];
        foreach ($documents as $id => $document) {
            $transaction = $context->transactions[$id] ?? null;
            // Un traspaso son dos documentos y un movimiento: manda el del gasto, como en la descripción.
            if ($transaction === null || $transaction->isVoided() || ($transaction->kind === Transaction::KIND_TRANSFER && ($document['tipo'] ?? null) !== 'gasto')) {
                continue;
            }
            $this->annotate($context, (string) $id, $document, $transaction);
        }
        $this->dismissals($context, $documents);
        $this->categoryWallets($context);
    }

    private function annotate(ImportContext $context, string $id, array $document, Transaction $transaction): void
    {
        $source = array_intersect_key($document, array_flip(self::SOURCE_KEYS));
        $mapping = $context->mapping('movimientos_revision', $id);
        // Solo se aplica si cambió en origen: una edición hecha ya en el backend no se pisa con el mismo dato de siempre.
        if ($mapping !== null && $context->unchanged($mapping, $source) && $mapping->getAttribute('target_id') === $transaction->id) {
            return;
        }
        $kind = $transaction->kind;
        // Un traspaso ya es interno por definición: la marca solo existe en ingresos y gastos (restricción de la tabla).
        $values = ['is_internal' => $kind !== Transaction::KIND_TRANSFER && ($document['es_interno'] ?? false) === true];
        $suggested = $kind === Transaction::KIND_TRANSFER || ! is_string($document['categoria_sugerida'] ?? null) ? null
            : $context->category($document['categoria_sugerida'], $kind, $id);
        $confidence = $document['categoria_confianza'] ?? 'baja';
        $values['suggested_category_id'] = $suggested;
        $values['suggested_category_confidence'] = $suggested === null ? null : (in_array($confidence, ['alta', 'media', 'baja'], true) ? $confidence : 'baja');
        if ($kind !== Transaction::KIND_TRANSFER) {
            $values['tax_kind'] = $this->taxKind($context, $id, $document['renta'] ?? null, true);
            $values['suggested_tax_kind'] = $this->taxKind($context, $id, $document['renta_sugerida'] ?? null, false);
            $values['tax_reviewed_at'] = ($document['renta_revisada'] ?? false) === true
                ? ($transaction->tax_reviewed_at ?? $context->export['exported_at']) : null;
        }
        $version = $document['review_version'] ?? 0;
        $values['review_version'] = is_int($version) && $version >= 0 ? $version : 0;
        $protected = [];
        foreach (is_array($document['review_protected_fields'] ?? null) ? $document['review_protected_fields'] : [] as $field) {
            if (is_string($field) && isset(self::FIELDS[$field])) {
                $protected[] = self::FIELDS[$field];
            }
        }
        $protected = array_values(array_unique($protected));
        sort($protected);
        $values['review_protected_fields'] = $protected;
        $provenance = [];
        foreach (is_array($document['field_provenance'] ?? null) ? $document['field_provenance'] : [] as $field => $origin) {
            $origin = is_array($origin) ? ($origin['source'] ?? null) : null;
            if (is_string($field) && isset(self::FIELDS[$field]) && in_array($origin, ['manual', 'automatic'], true)) {
                // El historial de la revisión no viaja: la procedencia conserva quién decidió, no qué revisión fue.
                $provenance[self::FIELDS[$field]] = ['source' => $origin, 'source_detail' => 'flowt_import'];
            }
        }
        $values['field_provenance'] = $provenance;
        $transaction->forceFill($values);
        if ($transaction->isDirty()) {
            $transaction->save();
        }
        $context->remember('movimientos_revision', $id, $source, $transaction);
    }

    private function taxKind(ImportContext $context, string $id, mixed $value, bool $user): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($user && $value === 'no') {
            return TaxKind::NONE;
        }
        if (is_string($value) && isset(self::TAX_KINDS[$value])) {
            return self::TAX_KINDS[$value];
        }
        $context->report->incident('renta_desconocida', $id);

        return null;
    }

    /** Los descartes solo se añaden: la app Flowt tampoco los retira. */
    private function dismissals(ImportContext $context, array $documents): void
    {
        foreach ($documents as $id => $document) {
            $transaction = $context->transactions[$id] ?? null;
            if ($transaction === null || $transaction->isVoided()) {
                continue;
            }
            foreach (['duplicados_descartados' => TransactionDismissal::KIND_DUPLICATE, 'compensaciones_descartadas' => TransactionDismissal::KIND_COMPENSATION] as $key => $kind) {
                foreach (is_array($document[$key] ?? null) ? $document[$key] : [] as $otherId) {
                    $other = is_string($otherId) ? ($context->transactions[$otherId] ?? null) : null;
                    if ($other === null || $other->isVoided() || $other->id === $transaction->id) {
                        $context->report->incident('descarte_referencia_inexistente', (string) $id);

                        continue;
                    }
                    $pairs = $kind === TransactionDismissal::KIND_DUPLICATE
                        ? [[$transaction->id, $other->id], [$other->id, $transaction->id]]
                        : [[$transaction->id, $other->id]];
                    foreach ($pairs as [$from, $to]) {
                        TransactionDismissal::query()->firstOrCreate(['user_id' => $context->user->id, 'kind' => $kind,
                            'transaction_id' => $from, 'other_transaction_id' => $to]);
                    }
                }
            }
        }
    }

    /** Reglas categoría → cartera de la revisión. Una categoría o cartera que no existe se informa y se omite. */
    private function categoryWallets(ImportContext $context): void
    {
        $configuration = $context->export['collections']['review_configuration'] ?? null;
        $rules = is_array($configuration) && is_array($configuration['category_huchas'] ?? null) ? $configuration['category_huchas'] : [];
        foreach ($rules as $code => $walletId) {
            try {
                $wallet = $context->wallet($walletId);
            } catch (ImportSkipped) {
                $context->report->incident('regla_categoria_cartera_invalida', (string) $code);

                continue;
            }
            $categoryId = $context->category((string) $code, Transaction::KIND_EXPENSE, (string) $code);
            if ($categoryId === null || ! WalletReassignment::takesExpenses($wallet)) {
                $context->report->incident('regla_categoria_cartera_invalida', (string) $code);

                continue;
            }
            CategoryWallet::query()->updateOrCreate(['user_id' => $context->user->id, 'category_id' => $categoryId], ['wallet_id' => $wallet->id]);
        }
    }
}

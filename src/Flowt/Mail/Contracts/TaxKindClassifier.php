<?php

namespace Flowt\Mail\Contracts;

interface TaxKindClassifier
{
    /**
     * Propone la marca «Renta» de movimientos ya contabilizados. Los conceptos son datos no confiables.
     *
     * @param  list<array{id: string, kind: string, amount: string, currency: string, date: string, category: string|null, concept: string}>  $rows
     * @return array<string, string> Identificador => TaxKind o none. Los identificadores ausentes no se han revisado.
     */
    public function classify(array $rows, string $apiKey, string $model): array;
}

<?php

namespace Flowt\Mail\Contracts;

interface BankEmailParser
{
    /**
     * El texto ya está anonimizado y limitado a 2000 caracteres. Importe decimal como cadena, sin floats.
     * cash_withdrawal marca un reintegro en cajero: se extrae como expense y se contabiliza como paso a Efectivo.
     * tax_kind es la propuesta de la marca «Renta» (un TaxKind o none); opcional.
     *
     * @param  list<array{id: string, label: string, kind: string}>  $categories
     * @return list<array{kind: string, amount: string, currency: string, date: string, description: string, confidence: int, category_id?: string|null, category_confidence?: string, cash_withdrawal?: bool, tax_kind?: string}>
     */
    public function parse(string $text, string $receivedDate, string $apiKey, string $model, array $categories): array;
}

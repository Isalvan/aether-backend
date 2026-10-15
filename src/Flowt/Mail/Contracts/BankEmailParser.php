<?php

namespace Flowt\Mail\Contracts;

interface BankEmailParser
{
    /**
     * El texto ya está anonimizado y limitado a 2000 caracteres. Importe decimal como cadena, sin floats.
     *
     * @param  list<array{id: string, label: string, kind: string}>  $categories
     * @return list<array{kind: string, amount: string, currency: string, date: string, description: string, confidence: int, category_id?: string|null}>
     */
    public function parse(string $text, string $receivedDate, string $apiKey, string $model, array $categories): array;
}

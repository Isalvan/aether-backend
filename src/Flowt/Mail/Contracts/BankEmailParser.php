<?php

namespace Flowt\Mail\Contracts;

interface BankEmailParser
{
    /**
     * El texto es el aviso limpio y anonimizado (como clean_body de Flowt) y la fecha la del correo en RFC 2822.
     * Devuelve los movimientos en el formato interno sin validar: cada uno se valida por separado y uno inválido
     * se descarta sin perder los demás. cash_withdrawal marca un reintegro en cajero; tax_kind es la propuesta
     * de la marca «Renta» (un TaxKind o none), solo si la IA la contestó. Lanza una excepción si la IA falla.
     *
     * @param  array<string, string>  $categories  código del catálogo de Flowt => id de la categoría del sistema
     * @return list<array<string, mixed>>
     */
    public function parse(string $text, string $receivedDate, string $apiKey, string $model, array $categories): array;
}

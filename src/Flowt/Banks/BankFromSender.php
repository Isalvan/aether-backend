<?php

namespace Flowt\Banks;

use Flowt\Banks\Actions\BankMutation;
use Flowt\Transactions\Models\FinancialAccount;

/** El banco de un aviso según el dominio que lo manda (FLOWT-BANCOS-1 y 2). Nunca crea bancos. */
class BankFromSender
{
    /** Los mismos que `tracker-backend/prompts/banks.json` de Flowt: nombre => trozos del dominio. */
    private const BANKS = [
        'Revolut' => ['revolut'], 'Unicaja' => ['unicaja'], 'BBVA' => ['bbva'], 'Santander' => ['santander'],
        'CaixaBank' => ['caixa'], 'ING' => ['ing', 'ingdirect'], 'Sabadell' => ['sabadell'], 'N26' => ['n26'],
        'Trade Republic' => ['traderepublic'],
    ];

    /** El id del banco activo del usuario que ha mandado el aviso, o null si no lo tiene añadido. */
    public function find(string $userId, ?string $sender): ?string
    {
        $name = $this->bankName($sender ?? '');
        if ($name === null) {
            return null;
        }

        return FinancialAccount::query()->where('user_id', $userId)->where('is_active', true)->orderBy('id')->get()
            ->first(fn (FinancialAccount $bank): bool => BankMutation::nameKey($bank->name) === BankMutation::nameKey($name))?->id;
    }

    private function bankName(string $sender): ?string
    {
        // Solo la dirección: el nombre visible lo escribe quien manda el correo.
        $address = preg_match('/<([^<>]*)>\s*$/', $sender, $match) === 1 ? $match[1] : $sender;
        if (! str_contains($address, '@')) {
            return null;
        }
        $labels = explode('.', strtolower(trim(substr($address, strrpos($address, '@') + 1))));
        foreach (self::BANKS as $name => $fragments) {
            foreach ($fragments as $fragment) {
                foreach ($labels as $label) {
                    // «ing» está dentro de medio diccionario: los nombres cortos tienen que ser la etiqueta entera.
                    if ($label === $fragment || (strlen($fragment) > 3 && str_contains($label, $fragment))) {
                        return $name;
                    }
                }
            }
        }

        return null;
    }
}

<?php

namespace Flowt\Mail\Actions;

use Platform\Notifications\Actions\SendPush;

/**
 * Aviso push de los movimientos que Flowt acaba de leer del banco, con el mismo texto que la
 * app Android recibía hasta ahora: «Gasto de 12,34 €» y el concepto, o «3 movimientos nuevos»
 * y la lista. Los reintegros en cajero son traspasos internos y no se cuentan.
 */
class NotifyNewMailMovements
{
    /** Debe coincidir con el canal de AndroidManifest.xml y src/native/push.ts de Flowt. */
    public const CHANNEL_ID = 'movimientos';

    private const MAX_BODY = 240;

    public function __construct(private SendPush $push) {}

    /** @param list<array{kind: string, amount_minor: int, concept: ?string, currency?: string}> $movements */
    public function execute(string $userId, array $movements): int
    {
        $text = self::text($movements);
        if ($text === null) {
            return 0;
        }

        return $this->push->execute($userId, 'flowt', $text[0], $text[1], self::CHANNEL_ID, ['tipo' => 'movimientos']);
    }

    /**
     * @param  list<array{kind: string, amount_minor: int, concept: ?string, currency?: string}>  $movements
     * @return array{0: string, 1: string}|null
     */
    public static function text(array $movements): ?array
    {
        if ($movements === []) {
            return null;
        }
        if (count($movements) === 1) {
            $movement = $movements[0];
            $concept = trim((string) ($movement['concept'] ?? ''));

            return [
                ($movement['kind'] === 'income' ? 'Ingreso' : 'Gasto').' de '.self::amount($movement),
                mb_substr($concept === '' ? 'Sin concepto' : $concept, 0, self::MAX_BODY),
            ];
        }
        $parts = array_map(
            fn (array $movement): string => trim(($movement['kind'] === 'income' ? '+' : '−').self::amount($movement).' '.trim((string) ($movement['concept'] ?? ''))),
            $movements,
        );
        $body = implode(' · ', $parts);
        if (mb_strlen($body) > self::MAX_BODY) {
            $body = rtrim(mb_substr($body, 0, self::MAX_BODY - 1)).'…';
        }

        return [count($movements).' movimientos nuevos', $body];
    }

    /**
     * 123450 → «1.234,50 €», como en la web.
     *
     * @param  array{amount_minor: int, currency?: string}  $movement
     */
    private static function amount(array $movement): string
    {
        $currency = $movement['currency'] ?? 'EUR';

        return number_format(abs($movement['amount_minor']) / 100, 2, ',', '.').' '.($currency === 'EUR' ? '€' : $currency);
    }
}

<?php

namespace Flowt\Imports;

use Flowt\Wallets\WalletBalances;

class ImportReport
{
    public array $collections = [];

    public array $incidents = [];

    public array $reconciliation = [];

    public array $omissions = [];

    public array $totals = ['source' => [], 'destination' => []];

    public array $notes = [
        'El PIN no se importa: su formato no es compatible.',
        'Los totales de origen cuentan los documentos ingreso/gasto; una pareja de transferencia se cuenta una vez en destino.',
        'Los totales de destino incluyen todos los movimientos contabilizados de la cuenta, también los previos a la importación.',
        'Las colecciones sin moneda usan settings.divisa, o EUR si falta; no se convierte entre divisas.',
        'Un saldo ausente se muestra como no determinable y no se supone cero; una deuda ausente se lee como cero, igual que en la aplicación de origen.',
        'Una deuda saldada declarada como cero también puede necesitar apertura para respaldar sus devoluciones históricas.',
        'Los datos descriptivos de una transferencia proceden del documento de gasto.',
    ];

    public function count(string $collection, string $result, int $count = 1): void
    {
        $this->collections[$collection] ??= array_fill_keys(['read', 'created', 'updated', 'unchanged', 'skipped', 'reposted', 'pruned'], 0);
        $this->collections[$collection][$result] += $count;
    }

    public function incident(string $reason, string $id = ''): void
    {
        $this->incidents[$reason] ??= ['count' => 0, 'examples' => []];
        $this->incidents[$reason]['count']++;
        if ($id !== '' && count($this->incidents[$reason]['examples']) < 5 && ! in_array($id, $this->incidents[$reason]['examples'], true)) {
            // Solo identificadores de origen: nunca documentos, conceptos, correos ni PIN.
            $this->incidents[$reason]['examples'][] = $id;
        }
    }

    public function skip(string $collection, string $id, string $reason): void
    {
        $this->count($collection, 'skipped');
        $this->omissions[$collection][$reason] = ($this->omissions[$collection][$reason] ?? 0) + 1;
        $this->incident($reason, $id);
    }

    public function total(string $side, string $kind, int $amount, string $currency = 'EUR'): void
    {
        $this->totals[$side][$kind][$currency] ??= ['count' => 0, 'amount_minor' => 0];
        $this->totals[$side][$kind][$currency]['count']++;
        $this->totals[$side][$kind][$currency]['amount_minor'] = WalletBalances::sum([$this->totals[$side][$kind][$currency]['amount_minor'], $amount]);
    }

    public function hasDifferences(): bool
    {
        foreach ($this->reconciliation as $row) {
            if ($row['difference_minor'] !== 0 || $row['debt_difference_minor'] !== 0) {
                return true;
            }
        }

        return false;
    }

    /** Movimientos del propietario que no se han podido importar: sin ellos el historial está incompleto. */
    public function skippedMovements(): int
    {
        return array_sum(array_diff_key($this->omissions['movimientos'] ?? [], ['otro_propietario' => 0]));
    }

    public function toArray(): array
    {
        return ['collections' => $this->collections, 'omissions' => $this->omissions, 'incidents' => $this->incidents,
            'reconciliation' => $this->reconciliation, 'totals' => $this->totals, 'notes' => $this->notes];
    }

    /** Persistible sin nombres, identificadores de origen ni cantidades financieras. */
    public function summary(): array
    {
        return ['collections' => $this->collections, 'omissions' => $this->omissions,
            'incidents' => array_map(fn (array $incident): int => $incident['count'], $this->incidents),
            'has_differences' => $this->hasDifferences()];
    }
}

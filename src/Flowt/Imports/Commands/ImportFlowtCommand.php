<?php

namespace Flowt\Imports\Commands;

use Flowt\Imports\ExportReader;
use Flowt\Imports\ImportFlowt;
use Flowt\Imports\ImportReport;
use Flowt\Imports\Models\MigrationIdMapping;
use Flowt\Imports\Models\MigrationRun;
use Flowt\Transactions\Models\FinancialAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;
use RuntimeException;
use Throwable;

class ImportFlowtCommand extends Command
{
    protected $signature = 'flowt:import {file} {--user=} {--dry-run} {--prune} {--adjust} {--report=}';

    protected $description = 'Importa una exportación JSON de Flowt y concilia saldos y deudas.';

    public function handle(ExportReader $reader, ImportFlowt $importer): int
    {
        $email = $this->option('user');
        if (! is_string($email) || trim($email) === '') {
            $this->error('Debes indicar --user con el correo de una cuenta Aether existente.');

            return 1;
        }
        try {
            $export = $reader->read((string) $this->argument('file'));
            $user = User::query()->where('email', strtolower(trim($email)))->first();
            if ($user === null || ! $user->isActive()) {
                $this->error('La cuenta de destino no existe o no está activa.');

                return 1;
            }
            if (! class_exists(MigrationRun::class) || ! class_exists(MigrationIdMapping::class) || ! class_exists(FinancialAccount::class)
                || ! Schema::hasTable('migration_runs') || ! Schema::hasTable('migration_id_mappings') || ! Schema::hasTable('flowt_financial_accounts')
                || ! Schema::hasColumn('flowt_transactions', 'financial_account_id') || ! Schema::hasColumn('flowt_transactions', 'original_concept')) {
                $this->error('Falta integrar la base de importación: migración de las 14:00 y sus tres modelos.');

                return 1;
            }
            $reportPath = $this->option('report');
            if (is_string($reportPath) && $reportPath !== '') {
                $inputPath = realpath((string) $this->argument('file'));
                if ((is_file($reportPath) && realpath($reportPath) === $inputPath) || ! is_dir(dirname($reportPath))
                    || ! is_writable(dirname($reportPath)) || (is_file($reportPath) && ! is_writable($reportPath))) {
                    $this->error('La ruta del informe no es escribible o coincide con la exportación.');

                    return 1;
                }
            }
            $writer = is_string($reportPath) && $reportPath !== '' ? function (ImportReport $report) use ($reportPath): void {
                if (file_put_contents($reportPath, json_encode($report->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
                    throw new RuntimeException('No se pudo escribir el informe.');
                }
            } : null;
            $report = $importer->execute($user, $export, (bool) $this->option('dry-run'), (bool) $this->option('prune'), (bool) $this->option('adjust'), $writer);
        } catch (Throwable $exception) {
            // No mostrar mensajes SQL: pueden incluir conceptos, importes o datos personales.
            $this->error('No se pudo importar. No se han confirmado cambios.');
            if ($exception instanceof InvalidArgumentException) {
                $this->error($exception->getMessage());
            }

            return 1;
        }
        $this->display($report);

        if ($report->skippedMovements() > 0) {
            $this->warn("Movimientos sin importar: {$report->skippedMovements()}. El historial está incompleto aunque los saldos cuadren; revisa las incidencias.");
        }

        // Un ajuste de conciliación puede cuadrar los saldos y ocultar un movimiento omitido: también es código 2.
        // También cuando se llama desde código, donde no se dispara CommandFinished.
        app(NotifyChange::class)->flush();

        return $report->hasDifferences() || $report->skippedMovements() > 0 ? 2 : 0;
    }

    private function display(ImportReport $report): void
    {
        $this->info($this->option('dry-run') ? 'Simulación terminada; todos los cambios se han revertido.' : 'Importación terminada.');
        $rows = [];
        foreach ($report->collections as $collection => $counts) {
            $rows[] = [$collection, ...array_values($counts)];
        }
        $this->table(['Colección', 'Leídos', 'Creados', 'Actualizados', 'Sin cambios', 'Omitidos', 'Anulados y recreados', 'Depurados'], $rows);
        foreach ($report->omissions as $collection => $reasons) {
            foreach ($reasons as $reason => $count) {
                $this->line($collection.' / omitidos por '.str_replace('_', ' ', $reason).': '.$count);
            }
        }
        foreach ($report->incidents as $reason => $incident) {
            $this->line(str_replace('_', ' ', $reason).': '.$incident['count'].'; ejemplos: '.implode(', ', $incident['examples']));
        }
        $rows = [];
        foreach ($report->reconciliation as $row) {
            $rows[] = [$row['name'], $row['currency'], $this->money($row['source_balance_minor']),
                $this->money($row['reconstructed_balance_minor']), $this->money($row['difference_minor']),
                $this->money($row['source_debt_minor']), $this->money($row['reconstructed_debt_minor'])];
        }
        $this->table(['Cartera', 'Divisa', 'Saldo origen', 'Saldo reconstruido', 'Diferencia', 'Deuda origen', 'Deuda reconstruida'], $rows);
        foreach (['source' => 'Origen', 'destination' => 'Destino'] as $side => $label) {
            foreach ($report->totals[$side] as $kind => $currencies) {
                foreach ($currencies as $currency => $total) {
                    $this->line($label.' / '.match ($kind) {
                        'income' => 'ingresos', 'expense' => 'gastos', 'transfer' => 'transferencias', default => 'ajustes'
                    }
                        .': '.$total['count'].' movimientos; total '.$this->money($total['amount_minor']).' '.$currency);
                }
            }
        }
        foreach ($report->notes as $note) {
            $this->line($note);
        }
    }

    private function money(?int $minor): string
    {
        if ($minor === null) {
            return 'No determinable';
        }

        return ($minor < 0 ? '-' : '').intdiv(abs($minor), 100).','.str_pad((string) (abs($minor) % 100), 2, '0', STR_PAD_LEFT);
    }
}

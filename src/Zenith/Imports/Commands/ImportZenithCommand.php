<?php

namespace Zenith\Imports\Commands;

use Illuminate\Console\Command;
use InvalidArgumentException;
use Platform\Realtime\Actions\NotifyChange;
use RuntimeException;
use Throwable;
use Zenith\Imports\ExportReader;
use Zenith\Imports\ImportReport;
use Zenith\Imports\ImportZenith;

class ImportZenithCommand extends Command
{
    protected $signature = 'zenith:import {file} {--user=} {--dry-run} {--prune} {--weight-unit=kg} {--report=}';

    protected $description = 'Importa una exportación JSON de ZenithFit de forma repetible y atómica.';

    public function handle(ExportReader $reader, ImportZenith $import): int
    {
        $temporary = null;
        try {
            $file = (string) $this->argument('file');
            $export = $reader->read($file);
            $email = $this->option('user');
            $unit = $this->option('weight-unit');
            if (! is_string($email) || trim($email) === '' || ! is_string($unit) || ! in_array($unit, ['kg', 'lb'], true)) {
                throw new InvalidArgumentException('Es obligatorio indicar --user y una unidad kg o lb.');
            }
            $path = $this->option('report');
            if ($path !== null) {
                if ($path === '' || is_link($path) || is_dir($path)) {
                    throw new InvalidArgumentException('Ruta de informe no válida.');
                }
                $directory = realpath(dirname($path));
                if ($directory === false || ! is_writable($directory)) {
                    throw new InvalidArgumentException('El directorio del informe no se puede escribir.');
                }
                $path = $directory.DIRECTORY_SEPARATOR.basename($path);
                $input = realpath($file);
                if (strtolower($path) === strtolower((string) $input) || (is_file($path) && realpath($path) === $input)) {
                    throw new InvalidArgumentException('El informe no puede sobrescribir el fichero de entrada.');
                }
                $temporary = tempnam($directory, '.zenith-report-');
                if ($temporary === false) {
                    throw new InvalidArgumentException('No se puede preparar el informe.');
                }
            }
            $report = $import->execute($export, $email, (bool) $this->option('dry-run'), (bool) $this->option('prune'), $unit,
                function (ImportReport $report) use ($temporary, $path): void {
                    if (is_string($temporary)) {
                        $json = json_encode($report->payload(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
                        if (file_put_contents($temporary, $json."\n", LOCK_EX) === false || ! rename($temporary, $path)) {
                            throw new RuntimeException('No se puede guardar el informe.');
                        }
                    }
                });
            // Como flowt:import: cuando se llama desde código no se dispara CommandFinished.
            app(NotifyChange::class)->flush();
            $this->render($report);

            return $report->omissions > 0 ? 2 : 0;
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return 1;
        } catch (Throwable) {
            // Database exceptions may contain names, weights or notes. Never print them.
            $this->error('La importación ha fallado y se han revertido todos los cambios.');

            return 1;
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function render(ImportReport $report): void
    {
        $this->line('Unidad de origen: '.$report->weightUnit.'. '.($report->dryRun ? 'Simulación: cambios revertidos.' : 'Importación completada.'));
        $rows = [];
        foreach ($report->collections as $name => $counts) {
            $rows[] = [$name, ...array_values($counts)];
        }
        $this->table(['Colección', 'Leídos', 'Creados', 'Actualizados', 'Sin cambios', 'Omitidos (documentos)', 'Otro propietario', 'Desaparecidos', 'Eliminados/archivados'], $rows);
        foreach ($report->issues as $type => $issue) {
            $this->line($type.': '.$issue['count'].'; ejemplos de id de origen: '.implode(', ', $issue['examples']));
        }
        $rows = [];
        $labels = ['strength_sessions' => 'Sesiones de fuerza', 'cardio_sessions' => 'Sesiones de cardio', 'completed_sets' => 'Series principales completadas', 'weight_entries' => 'Entradas de peso'];
        foreach ($labels as $key => $label) {
            $rows[] = [$label, $report->sourceTotals[$key], $report->destinationTotals[$key]];
        }
        $this->table(['Total', 'Origen del propietario', 'Destino (cuenta completa)'], $rows);
        $this->line('Incidencias con omisión de datos del propietario: '.$report->omissions.'. Motivos y series/descensos omitidos: incidencias anteriores.');
    }
}

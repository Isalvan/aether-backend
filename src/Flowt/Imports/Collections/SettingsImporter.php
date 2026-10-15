<?php

namespace Flowt\Imports\Collections;

use Flowt\Imports\ImportContext;
use Flowt\Imports\ImportSkipped;
use Flowt\Imports\SourceValue;
use Flowt\Settings\Actions\UpdateSettings;

class SettingsImporter
{
    public function __construct(private UpdateSettings $update) {}

    public function execute(ImportContext $context): void
    {
        $document = $context->export['collections']['settings'];
        $context->documents['settings'] = ['settings' => $document];
        $context->report->count('settings', 'read');
        if (array_key_exists('id_propietario', $document) && $document['id_propietario'] !== $context->export['owner_uid']) {
            $context->report->skip('settings', 'settings', 'otro_propietario');

            return;
        }
        // Los campos de PIN no participan ni en el hash persistido.
        $document = array_intersect_key($document, array_flip(['divisa', 'inicio_periodo', 'horas_semanales', 'umbral_compra_pequena', 'cifra_destacada']));
        $mapping = $context->mapping('settings', 'settings');
        if ($context->unchanged($mapping, $document)) {
            $context->report->count('settings', 'unchanged');

            return;
        }
        $data = ['base_currency' => 'EUR', 'period_start' => '1', 'weekly_hours' => null,
            'small_purchase_threshold_minor' => 1000, 'highlighted_figure' => null];
        if (isset($document['divisa'])) {
            if (in_array($document['divisa'], config('flowt.currencies'), true)) {
                $data['base_currency'] = $document['divisa'];
            } else {
                $context->report->incident('divisa_ajustes_invalida', 'settings');
            }
        }
        $period = $document['inicio_periodo'] ?? 1;
        if ($period === 'nomina') {
            $data['period_start'] = 'payroll';
        } elseif (is_int($period) && $period >= 1 && $period <= 28) {
            $data['period_start'] = (string) $period;
        } else {
            $context->report->incident('inicio_periodo_invalido', 'settings');
        }
        if (isset($document['horas_semanales'])) {
            $hours = $document['horas_semanales'];
            if (is_int($hours) && $hours >= 1 && $hours <= 80) {
                $data['weekly_hours'] = $hours;
            } else {
                $context->report->incident('horas_semanales_invalidas', 'settings');
            }
        }
        if (isset($document['umbral_compra_pequena'])) {
            try {
                $threshold = SourceValue::minor($document['umbral_compra_pequena'], $context->report, 'settings');
                if ($threshold < 100 || $threshold > 10000) {
                    throw new ImportSkipped('umbral_invalido');
                }
                $data['small_purchase_threshold_minor'] = $threshold;
            } catch (ImportSkipped) {
                $context->report->incident('umbral_invalido', 'settings');
            }
        }
        if (isset($document['cifra_destacada'])) {
            if (is_string($document['cifra_destacada']) && mb_strlen($document['cifra_destacada']) <= 128) {
                $data['highlighted_figure'] = $document['cifra_destacada'];
            } else {
                $context->report->incident('cifra_destacada_invalida', 'settings');
            }
        }
        $settings = $this->update->execute($context->user, $data);
        $context->remember('settings', 'settings', $document, $settings);
        $context->report->count('settings', $mapping === null ? 'created' : 'updated');
    }
}

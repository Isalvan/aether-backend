<?php

namespace Zenith\Imports\Collections;

use Illuminate\Support\Facades\Validator;
use Zenith\Imports\ImportContext;
use Zenith\Imports\Models\ImportMapping;
use Zenith\Settings\Actions\UpdateSettings;
use Zenith\Settings\Models\UserSettings;

class SettingsImporter
{
    public function __construct(private UpdateSettings $settings) {}

    /** @param array<string, mixed> $document */
    public function import(ImportContext $context, array $document): void
    {
        // El objetivo antiguo no participa en los ajustes ni en su huella de importación.
        unset($document['weeklyTarget']);
        $id = $document['id'];
        $changes = [];
        $fields = [
            'unit' => ['weight_unit', ['string', 'in:kg,lb']],
            'effortScale' => ['effort_scale', ['string', 'in:rpe,rir']],
            'availableDays' => ['available_days', ['array', 'list', 'max:7']],
            'notificationDays' => ['reminder_days', ['array', 'list', 'max:7']],
            'notificationEnabled' => ['internal_reminders_enabled', ['boolean']],
            'restPushEnabled' => ['rest_push_enabled', ['boolean']],
            'theme' => ['theme', ['nullable', 'string']],
            'title' => ['title', ['nullable', 'string', 'max:60']],
            'notificationTime' => ['reminder_time', ['nullable', 'date_format:H:i']],
            'birthDate' => ['birth_date', ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:'.now($context->timezone)->toDateString()]],
            'goal' => ['goal', ['nullable', 'string', 'max:200']],
            'injuries' => ['injuries', ['nullable', 'string', 'max:2000']],
            'description' => ['description', ['nullable', 'string', 'max:2000']],
        ];
        foreach ($fields as $source => [$target, $rules]) {
            if (! array_key_exists($source, $document)) {
                continue;
            }
            $value = $document[$source];
            if (is_string($value) && str_contains($value, "\0")) {
                $context->report->issue('ajuste inválido: '.$source, $id, true);

                continue;
            }
            if (in_array($source, ['unit', 'effortScale'], true) && is_string($value)) {
                $value = strtolower($value);
            }
            $validationRules = ['value' => $rules];
            if (in_array($source, ['availableDays', 'notificationDays'], true)) {
                $validationRules['value.*'] = ['integer', 'between:0,6', 'distinct:strict'];
                if (is_array($value) && count(array_filter($value, 'is_int')) !== count($value)) {
                    $context->report->issue('ajuste inválido: '.$source, $id, true);

                    continue;
                }
            }
            if (in_array($source, ['notificationEnabled', 'restPushEnabled'], true) && ! is_bool($value)) {
                $context->report->issue('ajuste inválido: '.$source, $id, true);

                continue;
            }
            if (Validator::make(['value' => $value], $validationRules)->fails()) {
                $context->report->issue('ajuste inválido: '.$source, $id, true);
            } else {
                $changes[$target] = $value;
            }
        }
        if (isset($changes['weight_unit']) && $changes['weight_unit'] !== $context->report->weightUnit) {
            $context->report->issue('unidad de ajustes distinta de la unidad de importación', $id);
        }
        if (array_key_exists('height', $document)) {
            $height = $document['height'];
            if (is_string($height) && preg_match('/^\s*(\d+(?:\.\d+)?)\s*(?:cm)?\s*$/iD', $height, $match) === 1) {
                $height = $match[1];
            }
            $height = $context->number($height, 0.1, 300, 1, $id, 'height');
            if ($height !== null) {
                $changes['height_cm'] = $height;
            } elseif ($document['height'] === null || $document['height'] === '') {
                $context->report->issue('ajuste inválido: height', $id, true);
            }
        }
        if (array_key_exists('targetWeight', $document)) {
            $weight = $context->weight($document['targetWeight'], 0.01, 1000, $id);
            if ($weight !== null) {
                $changes['target_weight_kg'] = $weight;
            } elseif ($document['targetWeight'] === null || $document['targetWeight'] === '') {
                $context->report->issue('ajuste inválido: targetWeight', $id, true);
            }
        }
        $context->sync('user_settings', $id, $document, fn (?ImportMapping $mapping): UserSettings => $this->settings->execute($context->user, $changes),
            UserSettings::query()->whereKey($context->user->id)->exists());
        $context->effortScale = (string) (UserSettings::query()->whereKey($context->user->id)->value('effort_scale') ?? 'rpe');
    }
}

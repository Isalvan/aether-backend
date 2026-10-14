<?php

namespace Zenith\Planning\Http;

use Closure;
use Illuminate\Http\Request;
use stdClass;
use Zenith\Shared\Http\Validation;

class ValidateScheduleDocument
{
    /** @return array<string, mixed> */
    public function execute(Request $request, bool $template = false): array
    {
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }
        $json = json_decode($request->getContent());
        $sentWeeks = $json instanceof stdClass && is_array($json->weeks ?? null) ? $json->weeks : null;
        $rules = [
            'weeks_count' => ['required', Validation::integer(), 'integer', 'min:1', 'max:'.min(12, (int) config('zenith.max_schedule_weeks'))],
            'weeks' => ['required', 'array', 'list', 'size:'.$request->integer('weeks_count'), static function (string $attribute, mixed $value, Closure $fail) use ($sentWeeks): void {
                if ($sentWeeks === null) {
                    $fail('El campo weeks debe ser una lista de semanas.');
                }
            }],
            'weeks.*' => ['present', 'array:0,1,2,3,4,5,6', static function (string $attribute, mixed $value, Closure $fail) use ($sentWeeks): void {
                $index = (int) substr($attribute, strlen('weeks.'));
                if (! (($sentWeeks[$index] ?? null) instanceof stdClass)) {
                    $fail('Cada semana debe ser un objeto con claves de 0 a 6.');
                }
            }],
            'weeks.*.*' => ['nullable', 'uuid'],
        ];
        if ($template) {
            $rules['name'] = ['required', 'string', 'min:1', 'max:160'];
        } else {
            $rules['start_date'] = ['sometimes', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'];
            $rules['manual_active_week'] = ['sometimes', 'nullable', Validation::integer(), 'integer', 'min:0', 'max:'.max(0, $request->integer('weeks_count') - 1)];
        }
        $data = $request->validate($rules, [...Validation::messages(), 'size' => 'El campo :attribute debe contener exactamente :size semanas.']);
        // Laravel puede omitir objetos vacíos y claves nulas en listas validadas.
        $weeks = [];
        for ($index = 0; $index < $data['weeks_count']; $index++) {
            $week = [];
            for ($day = 0; $day < 7; $day++) {
                $id = $request->input("weeks.{$index}.{$day}");
                $week[$day] = $id === null ? null : strtolower($id);
            }
            $weeks[] = $week;
        }
        $data['weeks'] = $weeks;

        return $data;
    }
}

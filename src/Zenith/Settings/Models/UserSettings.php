<?php

namespace Zenith\Settings\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $user_id
 * @property float|null $target_weight_kg
 * @property array<string, int>|null $achievements_seen
 * @property list<string>|null $favorite_exercises
 * @property list<array<string, mixed>>|null $report_configs
 */
class UserSettings extends Model
{
    protected $table = 'zenith_user_settings';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['weight_unit', 'distance_unit', 'available_days', 'height_cm', 'birth_date', 'target_weight_kg', 'goal', 'injuries', 'description', 'effort_scale', 'internal_reminders_enabled', 'reminder_time', 'reminder_days', 'rest_push_enabled', 'theme', 'title', 'favorite_exercises', 'report_configs', 'creatine_enabled', 'creatine_time', 'creatine_last_time', 'creatine_periods'];

    protected $attributes = ['weight_unit' => 'kg', 'distance_unit' => 'km', 'effort_scale' => 'rpe', 'internal_reminders_enabled' => false, 'rest_push_enabled' => false, 'creatine_enabled' => false];

    protected function casts(): array
    {
        return ['height_cm' => 'float', 'target_weight_kg' => 'float', 'internal_reminders_enabled' => 'boolean', 'rest_push_enabled' => 'boolean', 'favorite_exercises' => 'array', 'report_configs' => 'array', 'creatine_enabled' => 'boolean', 'creatine_periods' => 'array'];
    }

    /**
     * Objeto JSON (también vacío, {}), nunca lista.
     *
     * @return Attribute<array<string, int>|null, array<string, int>|null>
     */
    protected function achievementsSeen(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?array => $value === null ? null : (array) json_decode($value, true, 4, JSON_THROW_ON_ERROR),
            set: static fn (?array $value): ?string => $value === null ? null : json_encode((object) $value, JSON_THROW_ON_ERROR),
        );
    }

    /** @return Attribute<list<int>|null, string|null> */
    protected function availableDays(): Attribute
    {
        return $this->daysAttribute();
    }

    /** @return Attribute<list<int>|null, string|null> */
    protected function reminderDays(): Attribute
    {
        return $this->daysAttribute();
    }

    /** @return Attribute<list<int>|null, string|null> */
    private function daysAttribute(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?array => $value === null ? null : ($value === '{}' ? [] : array_map('intval', explode(',', trim($value, '{}')))),
            set: static function (?array $value): ?string {
                if ($value === null) {
                    return null;
                }
                sort($value, SORT_NUMERIC);

                return '{'.implode(',', $value).'}';
            },
        );
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $values = [];
        foreach ($this->fillable as $field) {
            $values[$field] = $this->getAttribute($field);
        }
        foreach (['reminder_time', 'creatine_time', 'creatine_last_time'] as $time) {
            $values[$time] = $values[$time] === null ? null : substr($values[$time], 0, 5);
        }

        return $values;
    }
}

<?php

namespace Flowt\Subscriptions\Http;

use Closure;
use Flowt\Subscriptions\Models\Subscription;
use Illuminate\Validation\Rule;

class SubscriptionInput
{
    /** @return array<string, mixed> */
    public static function rules(bool $update = false): array
    {
        $required = $update ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'required', 'string', 'min:1', 'max:100'],
            'total_amount_minor' => [$required, 'required', self::amount()],
            'user_amount_minor' => ['sometimes', 'nullable', self::amount()],
            'currency' => ['sometimes', 'required', 'string', Rule::in(config('flowt.currencies'))],
            'frequency' => [$required, 'required', Rule::in(array_keys(Subscription::FREQUENCY_MONTHS))],
            'start_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
            'payment_day' => ['sometimes', 'required', 'integer', 'between:1,31'],
            'category' => [$required, 'required', Rule::in(Subscription::CATEGORIES)],
            'color' => ['sometimes', 'required', 'string', 'regex:/^#[0-9a-f]{6}$/D'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'wallet_id' => ['sometimes', 'nullable', 'uuid'],
            'cancel_effective_date' => $update ? ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'] : ['missing'],
            'user_id' => ['missing'],
        ];
    }

    private static function amount(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value) || $value < 0 || $value > (int) config('flowt.max_amount_minor')) {
                $fail('El importe debe ser un número JSON entero entre 0 y '.config('flowt.max_amount_minor').'.');
            }
        };
    }
}

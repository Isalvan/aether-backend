<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Platform\Applications\Enums\ApplicationAvailability;
use Platform\Applications\Enums\ApplicationStatus;
use Platform\Applications\Models\Application;

/** @extends Factory<Application> */
class ApplicationFactory extends Factory
{
    protected $model = Application::class;

    public function definition(): array
    {
        return [
            'key' => 'app-'.strtolower(Str::random(20)),
            'name' => fake()->words(3, true),
            'status' => ApplicationStatus::DEVELOPMENT,
            'availability' => ApplicationAvailability::RESTRICTED,
            'is_mandatory' => false,
            'public_config' => (object) [],
        ];
    }

    public function everyone(): static
    {
        return $this->state(fn (): array => [
            'status' => ApplicationStatus::ACTIVE,
            'availability' => ApplicationAvailability::EVERYONE,
        ]);
    }
}

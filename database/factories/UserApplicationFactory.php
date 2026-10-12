<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Platform\Applications\Models\UserApplication;

/** @extends Factory<UserApplication> */
class UserApplicationFactory extends Factory
{
    protected $model = UserApplication::class;

    public function definition(): array
    {
        return [
            'user_id' => UserFactory::new(),
            'application_id' => ApplicationFactory::new(),
            'granted_at' => null,
            'granted_by_user_id' => null,
            'activated_at' => null,
        ];
    }

    public function granted(): static
    {
        return $this->state(fn (): array => ['granted_at' => now(), 'granted_by_user_id' => UserFactory::new()->admin()]);
    }

    public function activated(): static
    {
        return $this->state(fn (): array => ['activated_at' => now()]);
    }
}

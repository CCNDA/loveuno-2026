<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'phone_verified_at' => now(), // 測試預設手機也驗證過；要測手機認證用 phoneUnverified()
            'profile_completed_at' => now(), // 測試預設已開通；要測開通流程用 notOnboarded()
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    // 手機還沒認證
    public function phoneUnverified(): static
    {
        return $this->state(fn (array $attributes) => ['phone_verified_at' => null]);
    }

    // 還沒開通（個人資料沒填完；2026-12-21 新會員開通流程）
    public function notOnboarded(): static
    {
        return $this->state(fn (array $attributes) => ['profile_completed_at' => null]);
    }
}

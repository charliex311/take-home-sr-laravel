<?php

namespace Database\Factories;

use App\Enums\CreditType;
use App\Models\CreditTransaction;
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
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Give the user a fake purchase of this many dollars of credits.
     */
    public function withCredits(int $dollars = 20): static
    {
        return $this->afterCreating(fn (User $user) => CreditTransaction::query()->create([
            'user_id' => $user->id,
            'type' => CreditType::Purchase,
            'amount_nano' => $dollars * 1_000_000_000,
            'idempotency_key' => (string) Str::uuid(),
        ]));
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
}

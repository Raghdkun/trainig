<?php

namespace Database\Factories;

use App\Enums\DevelopmentStatus;
use App\Enums\Position;
use App\Models\Store;
use App\Models\Trainee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Trainee>
 */
class TraineeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'store_id' => Store::factory(),
            'name' => fake()->name(),
            // Training content follows the position, so a default that varied
            // would hand each trainee a different curriculum run to run.
            'position' => Position::CrewMember->value,
            'hired_at' => fake()->dateTimeBetween('-1 year', 'now'),
            'created_by' => null,
        ];
    }

    /**
     * Follow a specific position's training content.
     */
    public function forPosition(Position $position): static
    {
        return $this->state(fn (array $attributes) => [
            'position' => $position->value,
        ]);
    }

    /**
     * Place the trainee in a specific store.
     */
    public function forStore(Store $store): static
    {
        return $this->state(fn (array $attributes) => [
            'store_id' => $store->id,
        ]);
    }

    /**
     * Retired from the active roster.
     */
    public function archived(): static
    {
        return $this->state(fn (array $attributes) => [
            'archived_at' => now(),
        ]);
    }

    /**
     * An employee added straight into the Development Zone — not on the
     * Trainees roster.
     */
    public function developmentOnly(): static
    {
        return $this->state(fn (array $attributes) => [
            'development_only' => true,
        ]);
    }

    /**
     * In the Development Zone at the given lifecycle status.
     */
    public function developmentStatus(DevelopmentStatus $status): static
    {
        return $this->state(fn (array $attributes) => [
            'development_status' => $status,
        ]);
    }
}

<?php

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<\App\Models\ProductBatch>
 */
class ProductBatchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $quantity = fake()->numberBetween(5, 50);

        return [
            'product_id' => Product::factory(),
            'batch_number' => strtoupper(fake()->bothify('L##??')),
            'expires_at' => now()->addMonths(fake()->numberBetween(3, 24))->toDateString(),
            'quantity_received' => $quantity,
            'quantity_remaining' => $quantity,
            'received_at' => now(),
        ];
    }

    public function expiringIn(int $days): static
    {
        return $this->state(fn () => ['expires_at' => now()->addDays($days)->toDateString()]);
    }
}

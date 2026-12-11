<?php

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<\App\Models\ProductControl>
 */
class ProductControlFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'requires_prescription' => true,
            'is_controlled' => false,
        ];
    }

    public function controlled(): static
    {
        return $this->state(fn () => ['requires_prescription' => true, 'is_controlled' => true]);
    }
}

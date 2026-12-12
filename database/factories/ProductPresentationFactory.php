<?php

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<\App\Models\ProductPresentation>
 */
class ProductPresentationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $units = fake()->randomElement([10, 20, 30, 100]);

        return [
            'product_id' => Product::factory(),
            'name' => "Caja x{$units}",
            'units' => $units,
            'barcode' => fake()->unique()->ean13(),
            'sort_order' => 0,
        ];
    }
}

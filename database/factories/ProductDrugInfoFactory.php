<?php

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<\App\Models\ProductDrugInfo>
 */
class ProductDrugInfoFactory extends Factory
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
            'active_ingredients' => fake()->randomElement(['Acetaminofén', 'Ibuprofeno', 'Loratadina', 'Amoxicilina']),
            'concentration' => fake()->randomElement(['500 mg', '400 mg', '10 mg', '250 mg/5 mL']),
            'dosage_form' => fake()->randomElement(['Tableta', 'Cápsula', 'Jarabe', 'Suspensión']),
            'laboratory' => fake()->company(),
            'sanitary_registration' => fake()->numerify('20##M-00#####-R1'),
        ];
    }
}

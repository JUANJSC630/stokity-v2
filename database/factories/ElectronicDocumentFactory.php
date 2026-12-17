<?php

namespace Database\Factories;

use App\Models\ElectronicDocument;
use App\Models\Sale;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<\App\Models\ElectronicDocument>
 */
class ElectronicDocumentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sale_id' => Sale::factory(),
            'kind' => ElectronicDocument::KIND_BILL,
            'reference_code' => 'STK-'.fake()->unique()->numerify('########'),
            'status' => ElectronicDocument::STATUS_QUEUED,
            'environment' => 'sandbox',
            'numbering_range_id' => 1,
            'total' => 10000,
        ];
    }
}

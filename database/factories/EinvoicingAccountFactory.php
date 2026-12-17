<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<\App\Models\EinvoicingAccount>
 */
class EinvoicingAccountFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'mode' => 'on_request',
            'is_vat_responsible' => true,
        ];
    }

    /** Credentials and an environment, as the super admin leaves them. */
    public function connected(string $environment = 'sandbox'): static
    {
        return $this->afterMaking(function ($account) use ($environment) {
            $account->forceFill([
                'environment' => $environment,
                'client_id' => 'client-'.fake()->uuid(),
                'client_secret' => fake()->sha256(),
                'username' => fake()->safeEmail(),
                'password' => fake()->password(12),
                'credit_note_range_id' => 2,
            ]);
        });
    }
}

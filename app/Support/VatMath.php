<?php

namespace App\Support;

/**
 * How a price that already carries its IVA splits into the base and the IVA, the one rule the sale, its return, the
 * tickets, the reports and the electronic invoice share. Everything is in whole cents and the base is rounded half up,
 * so base + IVA is always the price, to the cent.
 */
final class VatMath
{
    /**
     * @return array{base_cents: int, tax_cents: int}
     */
    public static function split(int $grossCents, float|int|null $rate): array
    {
        $multiplier = 10000 + (int) round(((float) $rate) * 100);
        $baseCents = intdiv($grossCents * 10000 + intdiv($multiplier, 2), $multiplier);

        return ['base_cents' => $baseCents, 'tax_cents' => $grossCents - $baseCents];
    }

    /**
     * What a sale line stores and charges for the total of its item: with the IVA on top the subtotal is the price and
     * the IVA is added; with it included the subtotal is the base and the IVA is what is left of the price.
     *
     * @return array{subtotal: float, tax: float, subtotal_cents: int, tax_cents: int}
     */
    public static function saleLine(bool $includesVat, float $itemTotal, float $rate): array
    {
        if (! $includesVat) {
            return ['subtotal' => $itemTotal, 'tax' => $itemTotal * ($rate / 100), 'subtotal_cents' => self::cents($itemTotal), 'tax_cents' => (int) round($itemTotal * $rate)];
        }

        $split = self::split(self::cents($itemTotal), $rate);

        return ['subtotal' => $split['base_cents'] / 100, 'tax' => $split['tax_cents'] / 100, 'subtotal_cents' => $split['base_cents'], 'tax_cents' => $split['tax_cents']];
    }

    public static function cents(string|int|float|null $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}

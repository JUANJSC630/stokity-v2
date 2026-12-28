<?php

namespace App\Support;

/**
 * How a discount on the whole of a sale falls on each of its lines, before their IVA, as the DIAN asks for. The one
 * rule both the sale and its electronic invoice follow, so they always say the same IVA. Everything is in whole cents.
 */
class DiscountSpread
{
    /**
     * Each line takes a share of the discount in proportion to its value with IVA; the last one takes what is left.
     *
     * A line marked `included` is one whose price already carried its IVA: what is left of it after its share of the
     * discount is split again, so base + IVA is still exactly what the customer pays for it.
     *
     * @param  list<array{base_cents: int, rate: float|int|null, gross_cents: int, included?: bool}>  $lines  their value before and with IVA
     * @return list<array{discount_cents: int, tax_cents: int}> discount before IVA and IVA of each line
     */
    public static function over(array $lines, int $totalCents): array
    {
        $grossCents = array_sum(array_column($lines, 'gross_cents'));
        $discountCents = max(0, $grossCents - $totalCents);
        $remaining = $discountCents;
        $last = array_key_last($lines);
        $spread = [];

        foreach ($lines as $index => $line) {
            $share = min($line['gross_cents'], $index === $last ? $remaining : self::proportion($discountCents, $line['gross_cents'], $grossCents));
            $remaining -= $share;

            if ($line['included'] ?? false) {
                $left = VatMath::split($line['gross_cents'] - $share, $line['rate']);
                $spread[$index] = ['discount_cents' => $line['base_cents'] - $left['base_cents'], 'tax_cents' => $left['tax_cents']];

                continue;
            }

            // The rate in hundredths of a percent keeps the arithmetic in whole numbers.
            $rate = (int) round(($line['rate'] ?? 0) * 100);
            $multiplier = 10000 + $rate;
            $beforeTax = min($line['base_cents'], intdiv($share * 10000 + intdiv($multiplier, 2), $multiplier));

            $spread[$index] = ['discount_cents' => $beforeTax, 'tax_cents' => self::taxCents($line['base_cents'] - $beforeTax, $line['rate'])];
        }

        return $spread;
    }

    /** The IVA of an amount, rounded to the cent, half up. */
    public static function taxCents(int $baseCents, float|int|null $rate): int
    {
        return $rate ? intdiv($baseCents * (int) round($rate * 100) + 5000, 10000) : 0;
    }

    /** $amount × $part / $whole rounded down; by way of floats only when the product does not fit in an integer. */
    private static function proportion(int $amount, int $part, int $whole): int
    {
        if ($whole === 0) {
            return 0;
        }

        return $amount === 0 || $part <= intdiv(PHP_INT_MAX, $amount)
            ? intdiv($amount * $part, $whole)
            : (int) floor($amount * ($part / $whole));
    }
}

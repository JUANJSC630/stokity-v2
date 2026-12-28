<?php

use App\Support\DiscountSpread;
use App\Support\VatMath;

describe('VatMath::split', function () {
    it('splits a price into base and IVA that add up to it, to the cent', function (int $grossCents, float $rate, int $baseCents) {
        $split = VatMath::split($grossCents, $rate);

        expect($split['base_cents'])->toBe($baseCents)
            ->and($split['base_cents'] + $split['tax_cents'])->toBe($grossCents);
    })->with([
        '54.000 at 19 %' => [5_400_000, 19.0, 4_537_815],
        '10.000 at 19 %' => [1_000_000, 19.0, 840_336],
        '10.500 at 5 %' => [1_050_000, 5.0, 1_000_000],
        'without IVA' => [123_456, 0.0, 123_456],
        'a cent at 19 %' => [1, 19.0, 1],
        'half a cent of base rounds up' => [119, 19.0, 100],
        'zero' => [0, 19.0, 0],
        'a rate with decimals' => [10_750, 7.5, 10_000],
    ]);

    it('never loses a cent for any price and rate', function () {
        foreach ([0, 5, 19] as $rate) {
            foreach (array_merge(range(0, 400), [999_999, 1_234_567, 99_999_999_99]) as $grossCents) {
                $split = VatMath::split($grossCents, $rate);

                expect($split['base_cents'] + $split['tax_cents'])->toBe($grossCents)
                    ->and($split['tax_cents'])->toBeGreaterThanOrEqual(0)
                    ->and($split['base_cents'])->toBeLessThanOrEqual($grossCents);
            }
        }
    });
});

describe('VatMath::saleLine', function () {
    it('keeps the price as the subtotal and adds the IVA when it is not included', function () {
        expect(VatMath::saleLine(false, 54000.0, 19.0))->toEqual(['subtotal' => 54000.0, 'tax' => 10260.0, 'subtotal_cents' => 5_400_000, 'tax_cents' => 1_026_000]);
    });

    it('stores the base as the subtotal when the IVA is included', function () {
        expect(VatMath::saleLine(true, 54000.0, 19.0))->toEqual(['subtotal' => 45378.15, 'tax' => 8621.85, 'subtotal_cents' => 4_537_815, 'tax_cents' => 862_185]);
    });
});

describe('DiscountSpread with prices that carry their IVA', function () {
    it('leaves every line splitting exactly what is left of it', function () {
        $lines = array_map(function (array $line): array {
            $base = VatMath::split($line[0], $line[1])['base_cents'];

            return ['base_cents' => $base, 'rate' => $line[1], 'gross_cents' => $line[0], 'included' => true];
        }, [[5_400_000, 19.0], [1_050_000, 5.0], [333_300, 0.0]]);

        $spread = DiscountSpread::over($lines, 6_000_000);

        $left = 0;
        foreach ($lines as $index => $line) {
            $left += $line['base_cents'] - $spread[$index]['discount_cents'] + $spread[$index]['tax_cents'];
        }

        expect($left)->toBe(6_000_000);
    });
});

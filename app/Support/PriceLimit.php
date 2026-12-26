<?php

namespace App\Support;

/**
 * Largest amount the decimal(10,2) price and total columns can hold.
 */
final class PriceLimit
{
    public const MAX = 99999999.99;

    /**
     * The `max` validation rule for a price field.
     */
    public static function rule(): string
    {
        return 'max:'.self::MAX;
    }

    /**
     * The limit as shown to people, in whole pesos.
     */
    public static function display(): string
    {
        return '$'.number_format((int) floor(self::MAX), 0, ',', '.');
    }

    /**
     * Spanish message for a field that went over the limit.
     */
    public static function message(string $subject): string
    {
        return "{$subject} no puede superar ".self::display().'.';
    }
}

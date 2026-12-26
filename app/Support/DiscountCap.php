<?php

namespace App\Support;

use App\Models\User;

/**
 * How large a discount a user may give in the point of sale, in percent. The only place that turns the discount
 * permissions into a number; the caps themselves live in `config/pos.php`.
 */
final class DiscountCap
{
    public const BASE_PERMISSION = 'pos.apply_discount';

    public const EXTENDED_PERMISSION = 'pos.discount_extended';

    public const UNLIMITED_PERMISSION = 'pos.discount_unlimited';

    /**
     * The cap of this user: 0 when he may not discount at all.
     */
    public static function percentFor(User $user): float
    {
        return match (true) {
            $user->can(self::UNLIMITED_PERMISSION) => self::configured('unlimited'),
            $user->can(self::EXTENDED_PERMISSION) => self::configured('extended'),
            $user->can(self::BASE_PERMISSION) => self::configured('base'),
            default => 0.0,
        };
    }

    /**
     * A cap as people read it, without a trailing ".0".
     */
    public static function display(float $percent): string
    {
        return rtrim(rtrim(number_format($percent, 2, ',', ''), '0'), ',').'%';
    }

    /**
     * @param  'base'|'extended'|'unlimited'  $step
     */
    public static function configured(string $step): float
    {
        return (float) config("pos.discount_caps.{$step}");
    }
}

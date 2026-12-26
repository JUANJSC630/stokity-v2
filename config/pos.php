<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Discount caps of the point of sale
    |--------------------------------------------------------------------------
    |
    | The largest discount, in percent of what the sale is worth before it, that a
    | user may give on his own. `pos.apply_discount` allows up to `base`,
    | `pos.discount_extended` up to `extended` and `pos.discount_unlimited` up to
    | `unlimited`. Not even the last one makes a sale free: a sale with a
    | discount never ends at $0.
    |
    */

    'discount_caps' => [
        'base' => 10,
        'extended' => 30,
        'unlimited' => 100,
    ],

];

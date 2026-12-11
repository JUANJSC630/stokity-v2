<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Released optional modules
    |--------------------------------------------------------------------------
    |
    | App\Enums\FeatureModule values the super admin may switch on per tenant.
    | A module is added here in the same PR that finishes it, so an unbuilt
    | module never shows up in the panel. Not environment-driven on purpose.
    |
    */

    'released' => ['drug_info', 'controlled_drugs'],

];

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

    'released' => ['drug_info', 'controlled_drugs', 'batches', 'presentations', 'commissions'],

    /*
    |--------------------------------------------------------------------------
    | Released module options
    |--------------------------------------------------------------------------
    |
    | "<module>.<option>" keys that can be switched on. An option of a
    | released module that is not listed here shows as "Próximamente" in the
    | panel and is rejected, until the PR that builds it adds it.
    |
    */

    'released_options' => ['batches.fefo', 'batches.expiry_alerts', 'batches.block_expired', 'batches.traceability', 'batches.write_off'],

];

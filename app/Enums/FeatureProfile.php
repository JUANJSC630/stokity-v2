<?php

namespace App\Enums;

/**
 * A shortcut that switches on a set of optional modules at once. It only
 * ever turns things on — it never turns anything off and never restricts
 * which modules a tenant may use.
 */
enum FeatureProfile: string
{
    case Drogueria = 'drogueria';

    public function label(): string
    {
        return match ($this) {
            self::Drogueria => 'Droguería',
        };
    }

    /**
     * Keys this profile switches on. Unreleased ones are skipped when applied.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return match ($this) {
            self::Drogueria => [
                'batches',
                'batches.expiry_alerts',
                'batches.fefo',
                'batches.block_expired',
                'batches.traceability',
                'batches.write_off',
                'drug_info',
                'presentations',
                'controlled_drugs',
            ],
        };
    }

    /** @return list<string> */
    public function releasedKeys(): array
    {
        return array_values(array_intersect($this->keys(), FeatureModule::releasedKeys()));
    }
}

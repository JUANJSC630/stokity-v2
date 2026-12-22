import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';

/**
 * Optional catalog modules (App\Enums\FeatureModule) — switched on per
 * tenant by the super admin only, and shared as `features` (the active
 * keys, e.g. "batches", "batches.fefo") only when at least one is on.
 */
const FEATURE_MODULES = ['batches', 'drug_info', 'presentations', 'controlled_drugs', 'cold_chain', 'commissions', 'einvoicing'];

const isFeatureKey = (key: string): boolean => FEATURE_MODULES.includes(key.split('.')[0]);

/**
 * Reads the current tenant's module toggles (business.module_config,
 * shared via BusinessSetting::getSettings()). Independent of permissions —
 * see BusinessSetting::MODULE_DEFAULTS for the toggle-able set. A module
 * absent from the config (or the whole config being unset) is enabled —
 * fail open, so an existing tenant never loses a section it never touched.
 * Optional catalog keys are the exception: they fail closed.
 */
export function useModules() {
    const { business, features } = usePage<SharedData>().props;
    const config = business?.module_config ?? {};
    const enabledFeatures = features ?? [];

    return {
        moduleEnabled: (module: string): boolean => (isFeatureKey(module) ? enabledFeatures.includes(module) : (config[module] ?? true)),
    };
}

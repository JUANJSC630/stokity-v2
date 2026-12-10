<?php

namespace App\Http\Controllers\Admin;

use App\Enums\FeatureModule;
use App\Enums\FeatureProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApplyFeatureProfileRequest;
use App\Http\Requests\Admin\UpdateTenantFeatureRequest;
use App\Models\Tenant;
use App\Models\TenantFeatureChange;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Super-admin-only switches for the optional module catalog
 * (App\Enums\FeatureModule) of one tenant. The tenant's own admin never
 * sees these — /settings/modules keeps managing only MODULE_DEFAULTS.
 */
class TenantFeatureController extends Controller
{
    public function update(UpdateTenantFeatureRequest $request, Tenant $tenant): RedirectResponse
    {
        $key = $request->string('key')->toString();
        $enabled = $request->boolean('enabled');

        $this->apply($tenant, [$key], $enabled, $request->user()->id);

        $label = $this->labelFor($key);

        return back()->with('success', $enabled
            ? "«{$label}» activado para «{$tenant->name}»."
            : "«{$label}» desactivado para «{$tenant->name}». Sus datos se conservan.");
    }

    /**
     * Switches on every released key of the profile. Never switches anything
     * off: a profile is a shortcut, not a restriction.
     */
    public function applyProfile(ApplyFeatureProfileRequest $request, Tenant $tenant): RedirectResponse
    {
        $profile = FeatureProfile::from($request->string('profile')->toString());
        $keys = $profile->releasedKeys();

        if ($keys === []) {
            return back()->with('error', "El perfil «{$profile->label()}» todavía no tiene módulos disponibles.");
        }

        $this->apply($tenant, $keys, true, $request->user()->id, $profile);

        return back()->with('success', "Perfil «{$profile->label()}» aplicado a «{$tenant->name}».");
    }

    /**
     * Locked read-modify-write, so two concurrent switches on the same tenant
     * never overwrite each other's change. Logs only real changes.
     *
     * @param  list<string>  $keys
     */
    private function apply(Tenant $tenant, array $keys, bool $enabled, int $superAdminId, ?FeatureProfile $profile = null): void
    {
        DB::transaction(function () use ($tenant, $keys, $enabled, $superAdminId, $profile) {
            /** @var Tenant $locked */
            $locked = Tenant::query()->lockForUpdate()->findOrFail($tenant->id);

            foreach ($keys as $key) {
                if (($locked->features[$key] ?? false) === $enabled) {
                    continue;
                }

                $locked->setFeature($key, $enabled);

                TenantFeatureChange::create([
                    'tenant_id' => $locked->id,
                    'super_admin_id' => $superAdminId,
                    'feature' => $key,
                    'enabled' => $enabled,
                    'profile' => $profile?->value,
                ]);
            }

            $locked->save();
        });
    }

    private function labelFor(string $key): string
    {
        [$module, $option] = array_pad(explode('.', $key, 2), 2, null);
        $feature = FeatureModule::from($module);

        return $option === null ? $feature->label() : $feature->options()[$option];
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Enums\FeatureModule;
use App\Enums\FeatureProfile;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Tenant;
use App\Models\TenantApiKey;
use App\Models\TenantFeatureChange;
use App\Models\TenantImpersonation;
use App\Models\User;
use App\Tenancy\TenantProvisioner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TenantController extends Controller
{
    public function index(Request $request): Response
    {
        // Latest sign-in among each tenant's users, to spot inactive customers.
        // Super admins have no tenant_id, so they never count toward a tenant.
        $lastActivity = User::allTenants()
            ->whereNotNull('tenant_id')
            ->selectRaw('tenant_id, MAX(last_login_at) as aggregate')
            ->groupBy('tenant_id')
            ->pluck('aggregate', 'tenant_id');

        $search = trim((string) $request->string('search'));

        $tenantsQuery = Tenant::orderByDesc('id');
        if ($search !== '') {
            $tenantsQuery->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('slug', 'like', "%{$search}%"));
        }

        $tenants = $tenantsQuery->get()->map(fn (Tenant $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'slug' => $t->slug,
            'status' => $t->status,
            'created_at' => $t->created_at?->toIso8601String(),
            'trial_ends_at' => $t->trial_ends_at?->toIso8601String(),
            'last_activity_at' => ($lastActivity[$t->id] ?? null) ? Carbon::parse($lastActivity[$t->id])->toIso8601String() : null,
        ]);

        // Cross-tenant user search: answers "which business does this email
        // belong to" without checking tenant by tenant. Capped at 10 — this
        // is a quick pointer to the right tenant, not a full directory.
        $userMatches = [];
        if ($search !== '') {
            $userMatches = User::allTenants()
                ->whereNotNull('tenant_id')
                ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                // withTrashed(): a match whose tenant was later archived
                // should still name it — otherwise the whole point of this
                // search ("which business does this email belong to")
                // silently fails for exactly the tenants most likely to
                // need a support lookup.
                ->with(['tenant' => fn ($q) => $q->withTrashed()->select('id', 'name')])
                ->orderBy('name')
                ->limit(10)
                ->get(['id', 'name', 'email', 'status', 'tenant_id'])
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'status' => $u->status,
                    'tenant' => $u->tenant ? ['id' => $u->tenant->id, 'name' => $u->tenant->name] : null,
                ]);
        }

        return Inertia::render('admin/tenants/index', [
            'tenants' => $tenants,
            'search' => $search,
            'userMatches' => $userMatches,
        ]);
    }

    /**
     * Tenant detail: metrics, users, branches, and the admin-only actions
     * (edit, reset a user's password) that don't fit the summary table.
     */
    public function show(Tenant $tenant): Response
    {
        $users = User::allTenants()->where('tenant_id', $tenant->id)->orderBy('name')->get(['id', 'name', 'email', 'role', 'status', 'last_login_at']);
        $branches = Branch::allTenants()->where('tenant_id', $tenant->id)->orderBy('name')->get(['id', 'name', 'status']);
        $apiKeys = TenantApiKey::allTenants()->where('tenant_id', $tenant->id)->orderByDesc('id')->get();

        return Inertia::render('admin/tenants/show', [
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'status' => $tenant->status,
                'plan' => $tenant->plan,
                'created_at' => $tenant->created_at?->toIso8601String(),
                'trial_ends_at' => $tenant->trial_ends_at?->toIso8601String(),
                // Mirrors the impersonate() guard below: isActive() also
                // catches an expired trial, which "status === 'active'" alone
                // would miss — the frontend must not show "Entrar" as
                // available for a tenant it would actually be rejected for.
                'can_impersonate' => $tenant->isActive(),
                'web_store_enabled' => $tenant->web_store_enabled,
            ],
            'metrics' => [
                'users_count' => $users->count(),
                'products_count' => Product::allTenants()->where('tenant_id', $tenant->id)->count(),
                'sales_count' => Sale::allTenants()->where('tenant_id', $tenant->id)->count(),
            ],
            'users' => $users,
            'branches' => $branches,
            'apiKeys' => $apiKeys->map(fn (TenantApiKey $k) => [
                'id' => $k->id,
                'name' => $k->name,
                'key_prefix' => $k->key_prefix,
                'can_manage_media' => $k->can_manage_media,
                'can_generate_order_references' => $k->can_generate_order_references,
                'last_used_at' => $k->last_used_at?->toIso8601String(),
                'revoked_at' => $k->revoked_at?->toIso8601String(),
                'created_at' => $k->created_at?->toIso8601String(),
            ]),
            'featureModules' => array_map(fn (FeatureModule $module) => [
                'key' => $module->value,
                'label' => $module->label(),
                'description' => $module->description(),
                'enabled' => $tenant->hasFeature($module->value),
                'options' => array_map(fn (string $option, string $label) => [
                    'key' => "{$module->value}.{$option}",
                    'label' => $label,
                    // Stored value, not hasFeature(): while the module is off
                    // the panel still shows which options will come back on.
                    'enabled' => ($tenant->features["{$module->value}.{$option}"] ?? false) === true,
                    'available' => $module->isOptionReleased($option),
                ], array_keys($module->options()), $module->options()),
            ], FeatureModule::released()),
            'featureProfiles' => array_values(array_map(fn (FeatureProfile $profile) => [
                'key' => $profile->value,
                'label' => $profile->label(),
            ], array_filter(FeatureProfile::cases(), fn (FeatureProfile $profile) => $profile->releasedKeys() !== []))),
            ...$this->expiryThresholds($tenant),
            ...$this->unitPriceRounding($tenant),
            'featureChanges' => TenantFeatureChange::query()
                ->where('tenant_id', $tenant->id)
                ->with('superAdmin:id,name')
                ->latest('id')
                ->limit(20)
                ->get()
                ->map(fn (TenantFeatureChange $change) => [
                    'id' => $change->id,
                    'feature' => $change->feature,
                    'enabled' => $change->enabled,
                    'profile' => $change->profile,
                    'super_admin' => $change->superAdmin?->name,
                    'created_at' => $change->created_at->toIso8601String(),
                ]),
        ]);
    }

    /**
     * The tenant's expiry traffic-light rules, only while it has the
     * "batches" module on (the card would be noise otherwise).
     *
     * @return array{expiryThresholds?: array<string, mixed>}
     */
    private function expiryThresholds(Tenant $tenant): array
    {
        if (! $tenant->hasFeature('batches') || ! FeatureModule::Batches->isOptionReleased('expiry_alerts')) {
            return [];
        }

        return ['expiryThresholds' => app(\App\Tenancy\TenantManager::class)->runAs($tenant, function () {
            $rules = \App\Models\ExpiryThreshold::query()->get()->keyBy(fn ($rule) => (string) $rule->supplier_id);
            $business = $rules->get('');

            return [
                'defaults' => ['red_days' => \App\Services\Batches\ExpiryTrafficLight::DEFAULT_RED_DAYS, 'yellow_days' => \App\Services\Batches\ExpiryTrafficLight::DEFAULT_YELLOW_DAYS],
                'business' => $business ? ['red_days' => $business->red_days, 'yellow_days' => $business->yellow_days] : null,
                'suppliers' => \App\Models\Supplier::query()->orderBy('name')->get(['id', 'name'])->map(fn ($supplier) => [
                    'id' => $supplier->id,
                    'name' => $supplier->name,
                    'rule' => ($rule = $rules->get((string) $supplier->id))
                        ? ['red_days' => $rule->red_days, 'yellow_days' => $rule->yellow_days, 'return_days' => $rule->return_days]
                        : null,
                ])->values()->all(),
            ];
        })];
    }

    /**
     * The unit price rounding, only while the tenant has the "presentations"
     * module on.
     *
     * @return array{unitPriceRounding?: array{value: int|null, options: list<int>}}
     */
    private function unitPriceRounding(Tenant $tenant): array
    {
        if (! $tenant->hasFeature(FeatureModule::Presentations->value)) {
            return [];
        }

        return ['unitPriceRounding' => [
            'value' => app(\App\Tenancy\TenantManager::class)->runAs($tenant, fn () => app(\App\Services\PresentationService::class)->rounding()),
            'options' => \App\Services\PresentationService::ROUNDINGS,
        ]];
    }

    public function create(): Response
    {
        return Inertia::render('admin/tenants/create');
    }

    public function store(Request $request, TenantProvisioner $provisioner): RedirectResponse
    {
        $validated = $request->validate([
            'business_name' => 'required|string|max:255',
            'branch_name' => 'nullable|string|max:255',
            'admin_name' => 'required|string|max:255',
            'admin_email' => 'required|email|max:255|unique:users,email',
            'admin_password' => ['required', 'confirmed', Password::min(8)],
        ]);

        $tenant = $provisioner->create($validated);

        return redirect()->route('admin.tenants.index')
            ->with('success', "Negocio «{$tenant->name}» creado correctamente.");
    }

    public function suspend(Tenant $tenant): RedirectResponse
    {
        $tenant->update(['status' => Tenant::STATUS_SUSPENDED]);

        return back()->with('success', "Negocio «{$tenant->name}» suspendido.");
    }

    public function activate(Tenant $tenant): RedirectResponse
    {
        $tenant->update(['status' => Tenant::STATUS_ACTIVE]);

        return back()->with('success', "Negocio «{$tenant->name}» activado.");
    }

    /**
     * Archive a business (soft delete). Its data is preserved and its users are
     * locked out (IdentifyTenant fails closed for a missing/deleted tenant).
     */
    public function destroy(Tenant $tenant): RedirectResponse
    {
        $tenant->delete();

        return redirect()->route('admin.tenants.index')
            ->with('success', "Negocio «{$tenant->name}» eliminado.");
    }

    /**
     * Edit a tenant's own identity fields — everything else (users, branches,
     * catalog) is managed by the tenant itself once created.
     */
    public function update(Request $request, Tenant $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => ['required', 'string', 'max:255', 'alpha_dash', Rule::unique('tenants', 'slug')->ignore($tenant->id)],
            'plan' => 'nullable|string|max:255',
        ]);

        $tenant->update($validated);

        return back()->with('success', "Negocio «{$tenant->name}» actualizado.");
    }

    /**
     * Support action: generate a one-time temporary password for a tenant
     * user and return it once in the flash message. No email dependency —
     * the super admin relays it to the client through whatever channel they
     * already use (the local .env mailer isn't a production-grade guarantee
     * of delivery).
     */
    public function resetUserPassword(Tenant $tenant, User $user): RedirectResponse
    {
        abort_unless($user->tenant_id === $tenant->id, 404);

        $temporaryPassword = Str::password(12);
        $user->update(['password' => Hash::make($temporaryPassword)]);

        return back()->with([
            'success' => "Contraseña de «{$user->name}» restablecida.",
            'temporaryPassword' => $temporaryPassword,
        ]);
    }

    /**
     * Log in as a tenant user with full control of their account ("Entrar
     * como este usuario"). Requires the super admin's own password in the
     * same request — validated directly here rather than via Laravel's
     * password.confirm + redirect dance, which needs a second round trip
     * to actually resume a POST action. Every entry is logged in
     * tenant_impersonations; ImpersonationController::stop() closes the
     * log and restores the super-admin session.
     *
     * Nested impersonation is structurally impossible: once Auth::login()
     * below switches the session to the tenant user, that user is not a
     * super admin, so a further attempt on this same route is always
     * rejected — either by the `super_admin` middleware (403, for a
     * same-tenant target) or earlier still by route-model binding, which
     * is itself tenant-scoped by IdentifyTenant to the impersonated user's
     * own tenant (404, for a cross-tenant target). The abort_if here is
     * defense in depth only.
     */
    public function impersonate(Request $request, Tenant $tenant, User $user): RedirectResponse
    {
        $request->validate(['password' => 'required|string']);

        if (! Auth::guard('web')->validate(['email' => $request->user()->email, 'password' => $request->string('password')])) {
            throw ValidationException::withMessages(['password' => 'La contraseña no es correcta.']);
        }

        abort_unless($user->tenant_id === $tenant->id, 404);
        abort_if($user->isSuperAdmin(), 403);
        abort_if($request->session()->has('impersonator_id'), 409);
        // A disabled account can't log in on its own (LoginRequest rejects
        // status=false) — impersonation must respect that same rule instead
        // of using Auth::login() to bypass it.
        abort_unless($user->status, 403, 'No se puede entrar como un usuario inactivo.');
        // A suspended/expired-trial tenant would 403 on the very first
        // request after login (IdentifyTenant), trapping the super admin on
        // a bare error page with no banner and no way back except editing
        // the URL by hand. Reactivate the tenant first if it needs a visit.
        abort_unless($tenant->isActive(), 409, 'Solo se puede entrar a un negocio activo.');

        $log = TenantImpersonation::create([
            'super_admin_id' => $request->user()->id,
            'tenant_id' => $tenant->id,
            'impersonated_user_id' => $user->id,
            'started_at' => now(),
            'ip_address' => $request->ip(),
        ]);

        // Set session data before Auth::login(): login() migrates the
        // session ID (prevents fixation) but keeps existing attributes.
        $request->session()->put('impersonator_id', $request->user()->id);
        $request->session()->put('impersonation_log_id', $log->id);
        // Don't let any earlier password.confirm timestamp carry over into
        // the impersonated session — no tenant-facing route uses it today,
        // but this keeps the session boundary honest if one ever does.
        $request->session()->forget('auth.password_confirmed_at');

        Auth::login($user);

        return redirect()->route('dashboard');
    }

    public function archivedIndex(): Response
    {
        $tenants = Tenant::onlyTrashed()->orderByDesc('deleted_at')->get()->map(fn (Tenant $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'slug' => $t->slug,
            'deleted_at' => $t->deleted_at?->format('Y-m-d'),
        ]);

        return Inertia::render('admin/tenants/archived', ['tenants' => $tenants]);
    }

    public function restore(int $tenant): RedirectResponse
    {
        $restored = Tenant::onlyTrashed()->findOrFail($tenant);
        $restored->restore();

        return redirect()->route('admin.tenants.index')
            ->with('success', "Negocio «{$restored->name}» restaurado.");
    }
}

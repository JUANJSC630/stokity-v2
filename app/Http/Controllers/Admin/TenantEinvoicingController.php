<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateEinvoicingAccountRequest;
use App\Http\Requests\Admin\UpdateEinvoicingBranchesRequest;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\EinvoicingAccount;
use App\Models\ElectronicDocument;
use App\Models\Tenant;
use App\Services\Einvoicing\EinvoicingException;
use App\Services\Einvoicing\FactusClient;
use App\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Super-admin-only setup of the optional "einvoicing" module of a business: its Factus credentials, whether they
 * work, the numbering ranges it may use, and which range each branch invoices with. The business never sees
 * any of it, and no credential is ever sent back to the page.
 */
class TenantEinvoicingController extends Controller
{
    /** Minutes a connection check and a range listing stay on the page: they are asked of Factus, not stored. */
    private const REMEMBER_MINUTES = 1440;

    public function __construct(private TenantManager $tenants) {}

    public function show(Tenant $tenant): Response
    {
        return $this->tenants->runAs($tenant, function () use ($tenant) {
            $account = EinvoicingAccount::query()->first();

            return Inertia::render('admin/tenants/einvoicing', [
                'tenant' => ['id' => $tenant->id, 'name' => $tenant->name, 'module_enabled' => $tenant->hasFeature('einvoicing')],
                'account' => $account === null ? null : [
                    'environment' => $account->environment,
                    'mode' => $account->mode,
                    'automatic_since' => $account->automatic_since?->toIso8601String(),
                    'is_vat_responsible' => $account->is_vat_responsible,
                    'zero_rate_vat' => $account->zero_rate_vat,
                    'credit_note_range_id' => $account->credit_note_range_id,
                    'has_credentials' => $account->hasCredentials(),
                    'verified_at' => $account->verified_at?->toIso8601String(),
                ],
                'business_nit' => BusinessSetting::getSettings()->nit,
                'branches' => Branch::query()->orderBy('name')->get(['id', 'name', 'address', 'phone', 'email', 'municipality_code', 'einvoice_numbering_range_id'])
                    ->map(fn (Branch $branch) => [
                        'id' => $branch->id, 'name' => $branch->name, 'range_id' => $branch->einvoice_numbering_range_id,
                        'municipality_code' => $branch->municipality_code, 'address' => $branch->address, 'phone' => $branch->phone, 'email' => $branch->email,
                    ]),
                'ranges' => Cache::get($this->key('ranges', $tenant)),
                'connection' => Cache::get($this->key('connection', $tenant)),
                'documents' => [
                    'validated' => ElectronicDocument::query()->where('status', ElectronicDocument::STATUS_VALIDATED)->count(),
                    'pending' => ElectronicDocument::query()->whereIn('status', [ElectronicDocument::STATUS_QUEUED, ElectronicDocument::STATUS_SENDING])->count(),
                    'rejected' => ElectronicDocument::query()->where('status', ElectronicDocument::STATUS_REJECTED)->count(),
                ],
            ]);
        });
    }

    public function update(UpdateEinvoicingAccountRequest $request, Tenant $tenant): RedirectResponse
    {
        $this->tenants->runAs($tenant, function () use ($request) {
            $account = EinvoicingAccount::query()->first() ?? new EinvoicingAccount;
            $changed = [];

            foreach (['client_id', 'client_secret', 'username', 'password'] as $credential) {
                if ($request->filled($credential)) {
                    $account->{$credential} = $request->input($credential);
                    $changed[] = $credential;
                }
            }

            $account->environment = $request->input('environment');
            $account->is_vat_responsible = $request->boolean('is_vat_responsible');
            $account->zero_rate_vat = $request->input('zero_rate_vat') ?: ($account->zero_rate_vat ?: 'excluded');
            $account->credit_note_range_id = $request->input('credit_note_range_id');

            // Turning automatic on starts from now: the sales already made are never invoiced by the task.
            $mode = $request->input('mode', $account->mode ?? 'on_request') ?: 'on_request';
            if ($mode === 'automatic' && $account->mode !== 'automatic') {
                $account->automatic_since = now();
            } elseif ($mode !== 'automatic') {
                $account->automatic_since = null;
            }
            $account->mode = $mode;

            // What was checked is no longer known to work once the way in changes.
            if ($changed !== [] || $account->isDirty('environment')) {
                $account->verified_at = null;
            }
            $account->save();

            Log::info('Einvoicing account updated by a super admin', [
                'tenant_id' => $account->tenant_id, 'super_admin_id' => $request->user()->id, 'environment' => $account->environment, 'credentials_changed' => $changed, 'mode' => $account->mode,
            ]);
        });

        Cache::forget($this->key('connection', $tenant));

        return back()->with('success', "Facturación electrónica de «{$tenant->name}» guardada. Prueba la conexión para verificarla.");
    }

    /** Asks Factus who the credentials belong to and what is left of the package. */
    public function test(Tenant $tenant): RedirectResponse
    {
        return $this->tenants->runAs($tenant, function () use ($tenant) {
            $account = EinvoicingAccount::query()->first();
            if ($account === null || ! $account->hasCredentials()) {
                return back()->with('error', 'Guarda primero las credenciales de Factus.');
            }

            try {
                $client = new FactusClient($account);
                $company = $client->company();
                $subscriptions = $client->subscriptions();
            } catch (EinvoicingException $e) {
                return back()->with('error', $e->getMessage());
            }

            $nit = (string) ($company['nit'] ?? '');
            $dv = (string) ($company['dv'] ?? '');
            $businessNit = preg_replace('/\D/', '', explode('-', (string) BusinessSetting::getSettings()->nit)[0]) ?? '';
            $matches = $nit !== '' && $businessNit !== '' && in_array($businessNit, [$nit, $nit.$dv], true);

            $account->forceFill(['verified_at' => now()])->save();
            Cache::put($this->key('connection', $tenant), [
                'company' => (string) ($company['graphic_representation_name'] ?? $company['names'] ?? ''),
                'nit' => $nit,
                'dv' => $dv,
                'nit_matches_business' => $matches,
                'packages' => array_values(array_map(fn (array $package) => [
                    'name' => $package['name'] ?? '',
                    'available' => $package['documents_available'] ?? null,
                    'unlimited' => (bool) ($package['has_unlimited_quota'] ?? false),
                    'expires_at' => $package['expires_at'] ?? null,
                    'active' => (bool) ($package['is_active'] ?? false) && ! ($package['has_expired'] ?? false),
                ], array_filter($subscriptions, fn ($package) => in_array('Factura de Venta', $package['supported_document_types'] ?? [], true)))),
                'checked_at' => now()->toIso8601String(),
            ], now()->addMinutes(self::REMEMBER_MINUTES));

            return $matches
                ? back()->with('success', "Conexión con Factus correcta: NIT {$nit}-{$dv}.")
                : back()->with('warning', "Conectó, pero el NIT de Factus ({$nit}-{$dv}) no coincide con el del negocio. Revisa que sean las credenciales de este negocio.");
        });
    }

    /** Lists the active invoice and credit note ranges Factus holds for the NIT. */
    public function syncRanges(Tenant $tenant): RedirectResponse
    {
        return $this->tenants->runAs($tenant, function () use ($tenant) {
            $account = EinvoicingAccount::query()->first();
            if ($account === null || ! $account->hasCredentials()) {
                return back()->with('error', 'Guarda primero las credenciales de Factus.');
            }

            try {
                $client = new FactusClient($account);
                $bills = $client->numberingRanges(21);
                $notes = $client->numberingRanges(22);
            } catch (EinvoicingException $e) {
                return back()->with('error', $e->getMessage());
            }

            $shape = fn (array $range) => [
                'id' => (int) $range['id'],
                'prefix' => (string) ($range['prefix'] ?? ''),
                'from' => $range['from'] ?? null,
                'to' => $range['to'] ?? null,
                'current' => $range['current'] ?? null,
                'end_date' => $range['end_date'] ?? null,
                'expired' => (bool) ($range['is_expired'] ?? false),
            ];

            Cache::put($this->key('ranges', $tenant), [
                'bills' => array_map($shape, $bills),
                'credit_notes' => array_map($shape, $notes),
                'synced_at' => now()->toIso8601String(),
            ], now()->addMinutes(self::REMEMBER_MINUTES));

            return back()->with('success', 'Rangos de numeración actualizados: '.count($bills).' de factura y '.count($notes).' de nota crédito.');
        });
    }

    public function updateBranches(UpdateEinvoicingBranchesRequest $request, Tenant $tenant): RedirectResponse
    {
        return $this->tenants->runAs($tenant, function () use ($request, $tenant) {
            $ranges = $request->input('ranges');
            $municipalities = (array) $request->input('municipalities', []);
            $branches = Branch::query()->whereIn('id', array_unique([...array_keys($ranges), ...array_keys($municipalities)]))->get()->keyBy('id');

            if (count($branches) !== count(array_unique([...array_keys($ranges), ...array_keys($municipalities)]))) {
                return back()->with('error', 'Alguna sede no pertenece a este negocio.');
            }

            foreach ($ranges as $branchId => $rangeId) {
                $branches[$branchId]->forceFill(['einvoice_numbering_range_id' => $rangeId])->save();
            }
            foreach ($municipalities as $branchId => $code) {
                $branches[$branchId]->forceFill(['municipality_code' => $code ?: null])->save();
            }

            Log::info('Einvoicing branch ranges updated by a super admin', ['tenant_id' => $tenant->id, 'super_admin_id' => $request->user()->id, 'ranges' => $ranges, 'municipalities' => $municipalities]);

            return back()->with('success', 'Rangos por sede guardados.');
        });
    }

    private function key(string $what, Tenant $tenant): string
    {
        return "einvoicing-{$what}:{$tenant->id}";
    }
}

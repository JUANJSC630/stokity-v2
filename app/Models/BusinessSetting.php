<?php

namespace App\Models;

use App\Enums\FeatureModule;
use App\Models\Concerns\BelongsToTenant;
use App\Tenancy\TenantManager;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * @property bool $prices_include_vat Whether the prices of the catalog carry their IVA (new businesses) or the IVA goes on top (businesses from before)
 */
class BusinessSetting extends Model
{
    use BelongsToTenant, HasFactory;

    private const CACHE_KEY = 'business_settings';

    private const CACHE_TTL = 3600; // 1 hour

    public const MEMO_BINDING = 'business_settings.memo';

    private ?string $resolvedLegacyDefaultImage = null;

    protected static function booted(): void
    {
        // Invalidate the per-tenant cache entry for this settings row.
        static::saved(function (self $model) {
            Cache::forget(self::cacheKey($model->tenant_id));
            self::memo()->exchangeArray([]);
        });
    }

    /**
     * Per-request memo of the resolved settings, keyed by tenant. It lives in the
     * container (bound in AppServiceProvider) so it dies with the request and
     * never leaks between requests, tenants or tests.
     *
     * @return \ArrayObject<int, self>
     */
    private static function memo(): \ArrayObject
    {
        return app(self::MEMO_BINDING);
    }

    /** Per-tenant cache key (falls back to a global key when no tenant context). */
    private static function cacheKey(?int $tenantId): string
    {
        return self::CACHE_KEY.':'.($tenantId ?? 'global');
    }

    protected $fillable = [
        'name',
        'logo',
        'default_product_image',
        'nit',
        'phone',
        'email',
        'address',
        'social_media',
        'currency_symbol',
        'brand_color',
        'brand_color_secondary',
        'require_cash_session',
        'prices_include_vat',
        'ticket_config',
        'module_config',
    ];

    protected $casts = [
        'ticket_config' => 'array',
        'prices_include_vat' => 'boolean',
        'module_config' => 'array',
        // Not fillable: only the super admin sets it (optional "presentations" module).
        'unit_price_rounding' => 'integer',
    ];

    /**
     * Every toggle-able module and its default state. Deliberately a small,
     * hand-picked set — modules core to any POS (dashboard, products, sales,
     * users, branches, settings...) are never in here, only genuinely
     * optional business features (Bloque 8 of ROLES_PERMISSIONS_PLAN.md).
     * Independent of the permission system: a permission answers "can this
     * role do X", this answers "does this business even use X at all".
     */
    public const MODULE_DEFAULTS = [
        'credits' => true,
        'suppliers' => true,
        'finances' => true, // bundles Gastos/expenses — same nav section, same route group
        'wholesale' => true, // custom wholesale orders, independent of the normal product catalog/stock
    ];

    /** Returns the merged module config (DB values override defaults). */
    public function getModuleConfig(): array
    {
        return array_merge(self::MODULE_DEFAULTS, $this->module_config ?? []);
    }

    /**
     * Unknown module names are treated as enabled — fail open, never silently
     * hide something real. The exception is the optional catalog
     * (App\Enums\FeatureModule): those keys live on the tenant, are switched
     * by the super admin only, and fail closed.
     */
    public function isModuleEnabled(string $module): bool
    {
        if (FeatureModule::owns($module)) {
            return $this->owningTenant()?->hasFeature($module) ?? false;
        }

        return $this->getModuleConfig()[$module] ?? true;
    }

    /**
     * The tenant these settings belong to — the one already resolved for the
     * request when it matches, so checking a feature costs no query.
     */
    private function owningTenant(): ?Tenant
    {
        $current = app(TenantManager::class)->get();

        if ($current !== null && $current->id === $this->tenant_id) {
            return $current;
        }

        return $this->tenant_id ? Tenant::find($this->tenant_id) : null;
    }

    /** Convenience for callers (routes, middleware) that only have a module name, not a loaded instance. */
    public static function moduleEnabled(string $module): bool
    {
        return self::getSettings()->isModuleEnabled($module);
    }

    /** Default ticket template configuration. */
    public const TICKET_DEFAULTS = [
        // ── Shared (header) ───────────────────────────────────────────────────
        'paper_width' => 58,
        'header_size' => 'large',
        'show_logo' => false,
        'show_nit' => false,
        'show_address' => true,
        'show_phone' => true,
        'show_social_media' => true,
        // ── Sale ticket ───────────────────────────────────────────────────────
        'show_seller' => true,
        'show_branch' => true,
        'show_tax' => true,
        'footer_line1' => '¡Gracias por su compra!',
        'footer_line2' => 'Vuelva pronto',
        'sale_code_graphic' => 'none',   // none | qr | barcode
        // ── Return ticket ─────────────────────────────────────────────────────
        'return_show_seller' => true,
        'return_show_branch' => true,
        'return_show_reason' => true,
        'return_footer_line1' => 'Devolución procesada.',
        'return_footer_line2' => 'Gracias por su preferencia.',
        'return_code_graphic' => 'none',   // none | qr | barcode
    ];

    /** Returns the merged ticket config (DB values override defaults). */
    public function getTicketConfig(): array
    {
        return array_merge(self::TICKET_DEFAULTS, $this->ticket_config ?? []);
    }

    protected $appends = ['logo_url', 'default_product_image_url'];

    /**
     * Transient, never-persisted default — used whenever there's no row to
     * show (no tenant in context) or none should be created on this
     * caller's behalf (see getSettingsReadOnly()).
     */
    private static function defaultSettings(): self
    {
        return new self([
            'name' => config('app.name', 'Mi Negocio'),
            'currency_symbol' => '$',
        ]);
    }

    /**
     * What a business that is created now starts with, the one place that says so: the symbol of the currency and the
     * IVA included in its prices. Only the provisioner creates new businesses; a row created any other way (lazily,
     * for a business that never had one) pre-dates this setting and keeps the IVA on top.
     *
     * @return array{currency_symbol: string, prices_include_vat: bool}
     */
    public static function defaultsForNewTenant(): array
    {
        return ['currency_symbol' => '$', 'prices_include_vat' => true];
    }

    /**
     * Returns the single business settings row, creating it with defaults if it doesn't exist.
     */
    public static function getSettings(): self
    {
        $tenantId = app(TenantManager::class)->id();

        // No tenant in context (guest pages like login, or the super-admin panel):
        // return a transient default — never read or persist another tenant's row.
        if (! $tenantId) {
            return self::defaultSettings();
        }

        $memo = self::memo();

        return $memo[$tenantId] ??= Cache::remember(self::cacheKey($tenantId), self::CACHE_TTL, function () {
            // static::first() is tenant-scoped via BelongsToTenant; create()
            // auto-stamps tenant_id from the current tenant context.
            return static::first() ?? static::create([
                'name' => config('app.name', 'Mi Negocio'),
                'currency_symbol' => '$',
                'prices_include_vat' => false,
            ]);
        });
    }

    /**
     * Same lookup as getSettings(), but NEVER creates a row — every real
     * tenant already gets one at provisioning time (TenantProvisioner), so
     * a missing row here just means "show the default", not "provision
     * one". Used by HandleInertiaRequests::resolveBusinessSettings() for
     * an unauthenticated guest whose browser recognizes a tenant via
     * cookie: an anonymous page load must never trigger a DB write.
     *
     * Deliberately bypasses Cache::remember()'s own miss-caching here:
     * sharing getSettings()'s cache key would risk caching a `null` under
     * a key typed to always return `self`, corrupting the next real
     * (write-capable) lookup for this tenant.
     */
    public static function getSettingsReadOnly(): self
    {
        $tenantId = app(TenantManager::class)->id();

        if (! $tenantId) {
            return self::defaultSettings();
        }

        return Cache::get(self::cacheKey($tenantId)) ?? static::first() ?? self::defaultSettings();
    }

    /**
     * Get the public URL for the default product image.
     */
    public function getDefaultProductImageUrlAttribute(): ?string
    {
        if ($this->default_product_image) {
            return $this->default_product_image;
        }

        // Legacy local file fallback (checked once per instance: it runs per product)
        $this->resolvedLegacyDefaultImage ??= file_exists(public_path('uploads/default-product.png'))
            ? asset('uploads/default-product.png')
            : '';

        return $this->resolvedLegacyDefaultImage ?: null;
    }

    /**
     * Get the public URL for the business logo.
     */
    public function getLogoUrlAttribute(): string
    {
        if ($this->logo && str_starts_with($this->logo, 'http')) {
            return $this->logo;
        }

        return asset('stokity-icon.png');
    }

    /**
     * Whether the tenant uploaded its own logo (as opposed to the platform default).
     */
    public function hasCustomLogo(): bool
    {
        return $this->logo_url !== asset('stokity-icon.png');
    }
}

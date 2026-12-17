<?php

namespace App\Models;

use App\Enums\FeatureModule;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $status
 * @property string|null $plan
 * @property bool $web_store_enabled
 * @property array<string, bool>|null $features
 * @property \Illuminate\Support\Carbon|null $trial_ends_at
 */
class Tenant extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_TRIAL = 'trial';

    protected $fillable = [
        'name',
        'slug',
        'status',
        'plan',
        'trial_ends_at',
    ];

    /**
     * Never serialized: a Tenant can ride along inside another payload (e.g.
     * auth.user while impersonating), and the module switches are internal.
     * Admin screens read them through hasFeature()/enabledFeatures().
     *
     * @var list<string>
     */
    protected $hidden = [
        'features',
    ];

    /**
     * web_store_enabled is deliberately NOT fillable: only the SuperAdmin
     * switch (Admin\TenantApiKeyController::toggleWebStore) changes it.
     * Same for features: only Admin\TenantFeatureController writes it.
     */
    protected $casts = [
        'trial_ends_at' => 'datetime',
        'web_store_enabled' => 'boolean',
        'features' => 'array',
    ];

    /**
     * A tenant can operate while active, or on trial that has not expired.
     */
    public function isActive(): bool
    {
        if ($this->status === self::STATUS_ACTIVE) {
            return true;
        }

        if ($this->status === self::STATUS_TRIAL) {
            return $this->trial_ends_at === null || $this->trial_ends_at->isFuture();
        }

        return false;
    }

    public function isSuspended(): bool
    {
        return $this->status === self::STATUS_SUSPENDED;
    }

    // --- Relationships ---

    public function businessSetting(): HasOne
    {
        return $this->hasOne(BusinessSetting::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function apiKeys(): HasMany
    {
        return $this->hasMany(TenantApiKey::class);
    }

    /**
     * A tenant "has a web store" when the SuperAdmin switch is on AND at
     * least one storefront API key is not revoked. The switch only controls
     * the panel UI — it never blocks the API itself.
     */
    public function hasWebStore(): bool
    {
        return $this->web_store_enabled && $this->apiKeys()->whereNull('revoked_at')->exists();
    }

    /**
     * Whether an optional catalog module ("batches") or one of its options
     * ("batches.fefo") is on. Fails closed: unknown, unreleased or never
     * stored keys are off, and an option only counts while its module is on.
     */
    public function hasFeature(string $key): bool
    {
        if (! in_array($key, FeatureModule::releasedKeys(), true)) {
            return false;
        }

        $features = $this->features ?? [];
        $module = explode('.', $key, 2)[0];

        return ($features[$module] ?? false) === true && ($features[$key] ?? false) === true;
    }

    /**
     * Every module/option key currently in effect for this tenant.
     *
     * @return list<string>
     */
    public function enabledFeatures(): array
    {
        return array_values(array_filter(FeatureModule::releasedKeys(), fn (string $key) => $this->hasFeature($key)));
    }

    /**
     * Stores one switch without touching the others. Turning a module off
     * keeps its options' stored values, so switching it back on restores
     * the same configuration. Callers persist the model.
     */
    public function setFeature(string $key, bool $enabled): void
    {
        $features = $this->features ?? [];
        $features[$key] = $enabled;
        ksort($features);

        $this->features = $features;
    }
}

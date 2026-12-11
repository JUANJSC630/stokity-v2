<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Platform-level log of every optional-module switch the super admin flips
 * on a tenant (Admin\TenantFeatureController). Not tenant business data —
 * deliberately does not use BelongsToTenant. Append-only.
 *
 * @property int $id
 * @property int|null $tenant_id
 * @property int|null $super_admin_id
 * @property string $feature
 * @property bool $enabled
 * @property string|null $profile
 * @property \Illuminate\Support\Carbon $created_at
 */
class TenantFeatureChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'super_admin_id',
        'feature',
        'enabled',
        'profile',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'created_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function superAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'super_admin_id');
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}

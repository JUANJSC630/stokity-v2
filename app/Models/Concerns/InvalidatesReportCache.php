<?php

namespace App\Models\Concerns;

use App\Services\ReportQueryService;
use App\Tenancy\TenantManager;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Reports are cached per tenant for a few minutes. A model that feeds them (sales, their lines, returns,
 * credit abonos) bumps its tenant's report version whenever it is saved or removed, once the transaction
 * that wrote it has committed, so the next report reads the new figures instead of the cached ones.
 */
trait InvalidatesReportCache
{
    protected static function bootInvalidatesReportCache(): void
    {
        $bump = static function (self $model): void {
            ReportQueryService::bumpCacheVersionAfterCommit($model->getAttribute('tenant_id') ?? app(TenantManager::class)->id());
        };

        static::saved(static function (self $model) use ($bump): void {
            $fields = $model->reportCacheAttributes();

            if ($fields === [] || $model->wasRecentlyCreated || $model->wasChanged($fields)) {
                $bump($model);
            }
        });
        static::deleted($bump);

        if (in_array(SoftDeletes::class, class_uses_recursive(static::class), true)) {
            static::registerModelEvent('restored', $bump);
        }
    }

    /**
     * The attributes whose change shows in a report, or an empty list when any saved change does. A model that is saved
     * far more often than a report reads it (a product whose stock moves) lists them to skip the rest.
     *
     * @return list<string>
     */
    public function reportCacheAttributes(): array
    {
        return [];
    }
}

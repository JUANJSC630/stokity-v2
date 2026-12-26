<?php

namespace App\Models\Concerns;

use App\Services\ReportQueryService;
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
            ReportQueryService::bumpCacheVersionAfterCommit($model->getAttribute('tenant_id'));
        };

        static::saved($bump);
        static::deleted($bump);

        if (in_array(SoftDeletes::class, class_uses_recursive(static::class), true)) {
            static::registerModelEvent('restored', $bump);
        }
    }
}

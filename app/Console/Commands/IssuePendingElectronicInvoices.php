<?php

namespace App\Console\Commands;

use App\Models\EinvoicingAccount;
use App\Models\ElectronicDocument;
use App\Models\Sale;
use App\Models\Tenant;
use App\Services\Einvoicing\EinvoicingException;
use App\Services\Einvoicing\ElectronicInvoiceService;
use App\Tenancy\TenantManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Invoices by itself the sales of the businesses switched to "automatic" (optional "einvoicing" module): the sale is
 * charged at once and this task, run by the scheduler, sends the invoice a few minutes later, one at a time per
 * business. It also asks again for invoices that were left waiting (Factus down, another invoice pending). What the
 * DIAN refused is left for a person to fix, and sales made before the switch are never touched.
 */
class IssuePendingElectronicInvoices extends Command
{
    /** Times a waiting invoice is asked for again before it is left for a person. */
    public const MAX_ATTEMPTS = 8;

    protected $signature = 'einvoicing:issue-pending {--limit=10 : Invoices per business in one run}';

    protected $description = 'Send the electronic invoices of the businesses set to automatic';

    public function handle(TenantManager $tenants, ElectronicInvoiceService $invoices): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $issued = 0;

        Tenant::query()->whereNotNull('features')->get()->each(function (Tenant $tenant) use ($tenants, $invoices, $limit, &$issued) {
            if (! $tenant->isActive() || ! $tenant->hasFeature('einvoicing')) {
                return;
            }

            try {
                $issued += $tenants->runAs($tenant, fn () => $this->forTenant($invoices, $limit));
            } catch (\Throwable $e) {
                // One business failing must not stop the others.
                Log::error('Automatic electronic invoicing failed for a business', ['tenant_id' => $tenant->id, 'message' => $e->getMessage()]);
            }
        });

        $this->info("Facturas procesadas: {$issued}.");

        return self::SUCCESS;
    }

    private function forTenant(ElectronicInvoiceService $invoices, int $limit): int
    {
        $account = EinvoicingAccount::query()->first();
        if ($account === null || ! $account->isAutomatic() || $account->automatic_since === null || ! $account->hasCredentials()) {
            return 0;
        }

        $sales = $this->waitingSales($limit)->concat($this->newSales($account, $limit))->take($limit);
        $done = 0;

        foreach ($sales as $sale) {
            try {
                $invoices->issueBill($sale);
                $done++;
            } catch (EinvoicingException $e) {
                Log::info('Automatic electronic invoice skipped', ['sale_id' => $sale->id, 'message' => $e->getMessage()]);

                // Another document holds the NIT: the next run goes on from here.
                if (str_contains($e->getMessage(), 'otro documento en proceso')) {
                    break;
                }
            }
        }

        return $done;
    }

    /**
     * Sales whose invoice was left waiting and is due to be asked for again.
     *
     * @return \Illuminate\Support\Collection<int, Sale>
     */
    private function waitingSales(int $limit)
    {
        $ids = ElectronicDocument::query()
            ->where('kind', ElectronicDocument::KIND_BILL)
            ->where('status', ElectronicDocument::STATUS_QUEUED)
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')
            ->limit($limit)
            ->pluck('sale_id');

        return Sale::query()->whereIn('id', $ids)->orderBy('id')->get();
    }

    /**
     * Completed sales made since the switch that have no invoice yet, in the branches that have a range.
     *
     * @return \Illuminate\Support\Collection<int, Sale>
     */
    private function newSales(EinvoicingAccount $account, int $limit)
    {
        return Sale::query()
            ->where('status', 'completed')
            ->whereNull('credit_sale_id')
            ->whereNull('wholesale_sale_id')
            ->where('created_at', '>=', $account->automatic_since)
            ->whereHas('branch', fn ($branch) => $branch->whereNotNull('einvoice_numbering_range_id'))
            ->whereDoesntHave('saleReturns')
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('electronic_documents')
                ->whereColumn('electronic_documents.sale_id', 'sales.id')->where('electronic_documents.kind', ElectronicDocument::KIND_BILL))
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }
}

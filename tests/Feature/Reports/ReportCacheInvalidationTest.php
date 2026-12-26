<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\CreditSale;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Services\ReportQueryService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-24 15:00:00'));
    Cache::flush();

    BusinessSetting::factory()->create(['require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'cash', 'name' => 'Efectivo', 'is_active' => true]);
    $this->branch = Branch::factory()->create(['status' => true]);
    $this->admin = adminUser($this->branch);
    $this->seller = vendedorUser($this->branch);
    $this->client = Client::factory()->create();
    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id, 'category_id' => Category::factory()->create()->id,
        'sale_price' => 150, 'purchase_price' => 50, 'stock' => 100, 'tax' => 0, 'status' => true, 'type' => 'producto',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function reportsScreen(): array
{
    return test()->actingAs(test()->admin)
        ->get(route('reports.index', ['date_from' => '2026-12-24', 'date_to' => '2026-12-24']))
        ->assertOk()
        ->viewData('page')['props']['dashboardData'];
}

function sellThroughThePos(float $price = 150): Sale
{
    test()->actingAs(test()->seller)->post(route('sales.store'), [
        'branch_id' => test()->branch->id, 'client_id' => test()->client->id, 'net' => 0, 'total' => 0,
        'amount_paid' => 150, 'change_amount' => 0, 'seller_id' => test()->seller->id, 'date' => now()->format('Y-m-d\TH:i'),
        'payment_method' => 'cash', 'status' => 'completed', 'discount_type' => 'none', 'discount_value' => 0,
        'products' => [['id' => test()->product->id, 'quantity' => 1, 'price' => $price, 'subtotal' => 150]],
    ])->assertSessionHasNoErrors();

    return Sale::latest('id')->firstOrFail();
}

describe('report cache', function () {
    it('uses the array cache store in the test environment', function () {
        expect(config('cache.default'))->toBe('array');
    });

    it('shows a sale made after the screen was opened', function () {
        $before = reportsScreen();
        expect($before['sales_summary']['current']['total_sales'])->toBe(0);

        sellThroughThePos();

        $after = reportsScreen();
        expect($after['sales_summary']['current']['total_sales'])->toBe(1)
            ->and($after['sales_summary']['current']['total_amount'])->toEqual(150.0);
    });

    it('shows a return made after the screen was opened', function () {
        $sale = sellThroughThePos();
        expect(reportsScreen()['returns_summary']->total_returns)->toBe(0);

        $this->actingAs($this->admin)->post(route('sales.returns.store', $sale), [
            'products' => [['product_id' => $this->product->id, 'quantity' => 1]], 'reason' => 'Defectuoso',
        ])->assertSessionHasNoErrors();

        expect(reportsScreen()['returns_summary']->total_returns)->toBe(1);
    });

    it('shows an abono registered after the screen was opened', function () {
        $credit = CreditSale::create([
            'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'seller_id' => $this->admin->id,
            'code' => 'CR-1', 'type' => 'due_date', 'total_amount' => 50000, 'balance' => 50000,
        ]);
        expect(reportsScreen()['sales_summary']['current']['credit_payments'])->toEqual(0.0);

        $this->actingAs($this->seller)->post(route('credits.payments.store', $credit), ['amount' => 4000, 'payment_method' => 'cash'])
            ->assertSessionHasNoErrors();

        expect(reportsScreen()['sales_summary']['current']['credit_payments'])->toEqual(4000.0);
    });

    it('exports the sale made after the previous export (csv)', function () {
        $query = ['date_from' => '2026-12-24', 'date_to' => '2026-12-24'];
        $before = $this->actingAs($this->admin)->get(route('reports.export.excel', $query))->assertOk()->streamedContent();

        sellThroughThePos();

        $after = $this->actingAs($this->admin)->get(route('reports.export.excel', $query))->assertOk()->streamedContent();
        expect($after)->not->toBe($before);
    });

    it('does not leak the refresh of one tenant to the cache of another', function () {
        $before = ReportQueryService::cacheVersion(1);

        ReportQueryService::bumpCacheVersion(2);

        expect(ReportQueryService::cacheVersion(1))->toBe($before)
            ->and(ReportQueryService::cacheVersion(2))->not->toBe('0');
    });

    it('refreshes the reports when a sale is cancelled (soft deleted)', function () {
        $sale = sellThroughThePos();
        expect(reportsScreen()['sales_summary']['current']['total_sales'])->toBe(1);

        $sale->delete();

        expect(reportsScreen()['sales_summary']['current']['total_sales'])->toBe(0);
    });

    it('keeps serving the cache while nothing changes', function () {
        sellThroughThePos();
        reportsScreen();

        DB::enableQueryLog();
        reportsScreen();
        $reportQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from `sales`') || str_contains($q['query'], 'from "sales"'));
        DB::disableQueryLog();

        expect($reportQueries)->toBeEmpty();
    });
});

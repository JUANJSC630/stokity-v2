<?php

use App\Models\Sale;
use App\Services\SaleRefunds;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // What the customer got back for each returned line (taxes and the
        // sale discount included), and the cash drawer it left from.
        Schema::table('sale_return_products', function (Blueprint $table) {
            $table->decimal('refund_amount', 12, 2)->nullable()->after('effective_price');
        });

        Schema::table('sale_returns', function (Blueprint $table) {
            $table->foreignId('cash_session_id')->nullable()->after('user_id')->constrained('cash_sessions')->nullOnDelete();
        });

        $this->backfill();
    }

    /**
     * Existing returns get the same values a new return would: their refund
     * per line (in the order they happened) and, as the cash close counted
     * them so far, the sale's drawer when it was still open at that moment.
     */
    private function backfill(): void
    {
        $refunds = app(SaleRefunds::class);

        $saleIds = DB::table('sale_returns')->distinct()->pluck('sale_id');
        foreach ($saleIds as $saleId) {
            $sale = Sale::withoutGlobalScopes()->withTrashed()->find($saleId);
            if ($sale === null) {
                continue;
            }

            $returned = [];
            $returns = DB::table('sale_returns')->where('sale_id', $saleId)->orderBy('created_at')->orderBy('id')->get();
            foreach ($returns as $return) {
                $lines = DB::table('sale_return_products')->where('sale_return_id', $return->id)->orderBy('id')->get();
                $amounts = $refunds->refundsFor($sale, $lines->pluck('quantity', 'product_id')->map(fn ($q) => (int) $q)->all(), $returned);

                foreach ($lines as $line) {
                    DB::table('sale_return_products')->where('id', $line->id)->update(['refund_amount' => $amounts[$line->product_id] ?? '0.00']);
                    $returned[$line->product_id] = ($returned[$line->product_id] ?? 0) + (int) $line->quantity;
                }

                if ($sale->session_id !== null) {
                    $openThen = DB::table('cash_sessions')
                        ->where('id', $sale->session_id)
                        ->where('opened_at', '<=', $return->created_at)
                        ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>=', $return->created_at))
                        ->exists();
                    if ($openThen) {
                        DB::table('sale_returns')->where('id', $return->id)->update(['cash_session_id' => $sale->session_id]);
                    }
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sale_returns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_session_id');
        });

        Schema::table('sale_return_products', function (Blueprint $table) {
            $table->dropColumn('refund_amount');
        });
    }
};

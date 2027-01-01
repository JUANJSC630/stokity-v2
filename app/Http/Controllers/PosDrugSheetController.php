<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\User;
use App\Services\DrugInfoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * The medicine sheet of a product (optional "drug_info" module), for the cashier who is at the POS: the same data the
 * product page shows, without leaving the sale.
 */
class PosDrugSheetController extends Controller
{
    public function __construct(private DrugInfoService $drugInfo) {}

    public function __invoke(Product $product): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();
        abort_unless(Product::query()->visibleInPos($user)->whereKey($product->id)->exists(), 404, 'Este producto no está disponible para ti.');

        $sheet = $this->drugInfo->sheetOf($product, $user);
        abort_if($sheet === null, 404, 'Este producto no tiene ficha del medicamento.');

        return response()->json($sheet);
    }
}

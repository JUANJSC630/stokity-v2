<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Services\Einvoicing\EinvoicingException;
use App\Services\Einvoicing\ElectronicInvoiceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class ElectronicInvoiceController extends Controller
{
    public function __construct(private ElectronicInvoiceService $invoices) {}

    /**
     * Sends the invoice of a completed sale to the DIAN, now. Asking again after a rejection or a pause tries again.
     */
    public function store(Sale $sale): RedirectResponse
    {
        $user = Auth::user();
        abort_if($user->isRestrictedToOwnBranch() && $sale->branch_id !== $user->branch_id, 403, 'No tienes acceso a esta venta.');

        try {
            $document = $this->invoices->issueBill($sale);
        } catch (EinvoicingException $e) {
            return redirect()->route('sales.show', $sale)->with('error', $e->getMessage());
        }

        if ($document->isValidated()) {
            return redirect()->route('sales.show', $sale)->with('success', "Factura electrónica {$document->number} validada por la DIAN.");
        }

        return redirect()->route('sales.show', $sale)->with('error', $document->last_error['message'] ?? 'No se pudo emitir la factura electrónica.');
    }
}

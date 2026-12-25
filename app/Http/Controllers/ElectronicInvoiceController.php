<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Services\Einvoicing\EinvoicingException;
use App\Services\Einvoicing\ElectronicInvoiceService;
use App\Services\Einvoicing\Nit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class ElectronicInvoiceController extends Controller
{
    public function __construct(private ElectronicInvoiceService $invoices) {}

    /**
     * Sends the invoice of a completed sale to the DIAN, now. Asking again after a rejection or a pause tries again.
     */
    public function store(Request $request, Sale $sale): RedirectResponse
    {
        $user = Auth::user();
        abort_if($user->isRestrictedToOwnBranch() && $sale->branch_id !== $user->branch_id, 403, 'No tienes acceso a esta venta.');

        $customer = $this->givenCustomer($request);

        try {
            $document = $this->invoices->issueBill($sale, $customer);
        } catch (EinvoicingException $e) {
            return $this->back($request, $sale)->with('error', $e->getMessage());
        }

        if ($document->isValidated()) {
            return $this->back($request, $sale)->with('success', "Factura electrónica {$document->number} validada por la DIAN.");
        }

        return $this->back($request, $sale)->with('error', $document->last_error['message'] ?? 'No se pudo emitir la factura electrónica.');
    }

    /** Back to where the request came from: the list of electronic invoices, or the sale. */
    private function back(Request $request, Sale $sale): RedirectResponse
    {
        return $request->query('from') === 'list' ? redirect()->route('einvoicing.index') : redirect()->route('sales.show', $sale);
    }

    /**
     * Who the invoice goes to, when the counter wrote it down: type and number of the document, name and e-mail, which
     * is all the law lets a seller ask for. All blank means consumidor final; no `customer` at all means the invoice
     * keeps what it had (the client of the sale, or what a retry already carries).
     *
     * @return array<string, string|null>|null
     */
    private function givenCustomer(Request $request): ?array
    {
        if (! $request->has('customer')) {
            return null;
        }

        $data = $request->validate([
            'customer' => ['nullable', 'array'],
            'customer.identification_type' => ['nullable', Rule::in(array_keys(ClientController::IDENTIFICATION_TYPES))],
            'customer.identification' => ['nullable', 'string', 'max:20'],
            'customer.name' => ['nullable', 'string', 'max:255'],
            'customer.email' => ['nullable', 'string', 'email', 'max:255'],
        ], [
            'customer.identification_type.in' => 'Elige un tipo de documento de la lista.',
            'customer.email.email' => 'El correo no es válido.',
        ])['customer'] ?? [];

        $document = trim((string) ($data['identification'] ?? ''));
        $type = Nit::documentType($data['identification_type'] ?? null, $document);
        if ($document !== '') {
            $errors = [];
            if (blank($data['name'] ?? null)) {
                $errors['customer.name'] = 'Escribe el nombre o la razón social del cliente.';
            }
            // Cédula is what the counter's form starts with, so a wrong check digit is a mistyped NIT there too.
            if (in_array($type, ['13', '31'], true) && ! Nit::hasValidCheckDigit($document)) {
                $errors['customer.identification'] = 'El dígito de verificación del NIT no es correcto.';
            }
            if ($errors !== []) {
                throw \Illuminate\Validation\ValidationException::withMessages($errors);
            }
        }

        return [
            'identification_type' => $document === '' ? null : $type,
            'identification' => $document === '' ? null : $document,
            'name' => $document === '' ? null : trim((string) $data['name']),
            'email' => filled($data['email'] ?? null) ? trim((string) $data['email']) : null,
        ];
    }
}

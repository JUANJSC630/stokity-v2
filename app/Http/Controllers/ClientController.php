<?php

namespace App\Http\Controllers;

use App\Models\BusinessSetting;
use App\Models\Client;
use App\Models\CreditSale;
use App\Models\SaleReturnProduct;
use App\Services\Einvoicing\ElectronicInvoiceService;
use App\Services\Einvoicing\Municipalities;
use App\Services\Einvoicing\Nit;
use App\Services\SaleRefunds;
use App\Tenancy\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ClientController extends Controller
{
    /** DIAN codes of the kinds of identification document a customer can have. */
    public const IDENTIFICATION_TYPES = [
        '13' => 'Cédula de ciudadanía',
        '31' => 'NIT',
        '22' => 'Cédula de extranjería',
        '12' => 'Tarjeta de identidad',
        '41' => 'Pasaporte',
        '11' => 'Registro civil',
        '21' => 'Tarjeta de extranjería',
        '42' => 'Documento de identificación extranjero',
        '47' => 'PEP (Permiso especial de permanencia)',
        '50' => 'NIT de otro país',
        '91' => 'NUIP',
    ];

    /** Constrain a unique rule to the current tenant. */
    private function perTenant(): \Closure
    {
        return fn ($q) => $q->where('tenant_id', app(TenantManager::class)->id());
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = Client::query();

        if ($request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('document', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $clients = $query->orderBy('created_at', 'desc')
            ->paginate(10)
            ->withQueryString();

        return Inertia::render('clients/index', [
            'clients' => $clients,
            'filters' => $request->only(['search']),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return Inertia::render('clients/create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'document' => ['required', 'string', 'max:20', Rule::unique('clients', 'document')->where($this->perTenant())],
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:255',
            'email' => ['nullable', 'string', 'email', 'max:255', Rule::unique('clients', 'email')->where($this->perTenant())],
            'birthdate' => 'nullable|date',
        ], $this->duplicateMessages());

        $validated = array_merge($validated, $this->validatedWholesaleFields($request), $this->validatedFiscalFields($request));

        $client = Client::create($validated);
        // Si la petición es Inertia, devolver redirect para Inertia

        return redirect()->back()->with('success', 'Cliente creado exitosamente.');
    }

    /**
     * What to say when the document or the email already belongs to another client of the business.
     *
     * @return array<string, string>
     */
    private function duplicateMessages(): array
    {
        return [
            'document.unique' => 'Ya existe un cliente con ese documento.',
            'email.unique' => 'Ya existe un cliente con ese correo.',
        ];
    }

    /**
     * Validates and returns the wholesale fields (is_wholesale,
     * wholesale_discount_pct) only when the caller holds
     * clients.wholesale.manage — otherwise returns an empty array, so those
     * fields are silently dropped from the request instead of erroring out
     * the rest of the client save. Admin-only by product decision (see
     * DefaultRoleProvisioner::encargadoPermissions()).
     *
     * @return array<string, mixed>
     */
    private function validatedWholesaleFields(Request $request): array
    {
        if (! $request->user()->can('clients.wholesale.manage')) {
            return [];
        }

        $validated = $request->validate([
            'is_wholesale' => ['boolean'],
            'wholesale_discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        // A client that isn't wholesale never keeps a stale rate — avoids
        // silently reviving an old percentage if the flag is toggled back
        // on later without re-entering a value.
        if (empty($validated['is_wholesale'])) {
            $validated['wholesale_discount_pct'] = null;
        }

        return $validated;
    }

    /**
     * The data the DIAN asks of a customer on an electronic invoice (optional "einvoicing" module): kind of
     * document, kind of person, whether it is responsible for IVA and its municipality. Dropped silently for a
     * business without the module, so its requests and its clients stay exactly as they were.
     *
     * @return array<string, mixed>
     */
    private function validatedFiscalFields(Request $request): array
    {
        if (! app(ElectronicInvoiceService::class)->enabled()) {
            return [];
        }

        $validated = $request->validate([
            'identification_type' => ['nullable', Rule::in(array_keys(self::IDENTIFICATION_TYPES))],
            'legal_organization' => ['nullable', Rule::in(['1', '2'])],
            'tribute_code' => ['nullable', Rule::in(['01', 'ZZ'])],
            'municipality_code' => ['nullable', 'string', fn ($attribute, $value, $fail) => Municipalities::exists((string) $value) ? null : $fail('Elige un municipio de la lista.')],
        ], [
            'identification_type.in' => 'Elige un tipo de documento de la lista.',
            'legal_organization.in' => 'Elige persona natural o jurídica.',
            'tribute_code.in' => 'Elige si es responsable de IVA o no.',
        ]);

        // A NIT written with its check digit must have the right one: the DIAN refuses the invoice otherwise.
        $type = Nit::documentType($validated['identification_type'] ?? null, (string) $request->input('document'));
        if ($type === '31' && ! Nit::hasValidCheckDigit((string) $request->input('document'))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['document' => 'El dígito de verificación del NIT no es correcto.']);
        }
        if (($validated['identification_type'] ?? null) === '13') {
            $validated['identification_type'] = $type;
        }

        return $validated;
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Client $client)
    {
        $user = Auth::user();

        if (! $user->can('clients.view_history')) {
            return Inertia::render('clients/show', ['client' => $client, 'sales' => null, 'stats' => null, 'credit' => $this->creditBalance($client)]);
        }

        $salesQuery = $client->sales()
            ->when($user->isRestrictedToOwnBranch(), fn ($q) => $q->where('branch_id', $user->branch_id));

        $sales = (clone $salesQuery)
            ->with('seller')
            ->addSelect(['returned_total' => SaleRefunds::returnedTotalSubquery()])
            ->orderBy('created_at', 'desc')
            ->paginate(10)
            ->withQueryString();

        // What the client actually bought: charged sales (credit ones included), not quotes or sales
        // cancelled by hand, less what was given back on their returns.
        $purchases = (clone $salesQuery)->where(fn ($q) => $q
            ->where('status', 'credit_pending')
            ->orWhere(fn ($q) => SaleRefunds::onlyCountedSales($q)));
        $statsRow = (clone $purchases)
            ->selectRaw('COUNT(*) as total_sales, COALESCE(SUM(total), 0) as total_spent, MAX(created_at) as last_purchase')
            ->first();
        $refunded = (float) SaleReturnProduct::query()
            ->whereHas('saleReturn', fn ($q) => $q->whereIn('sale_id', (clone $purchases)->select('sales.id')))
            ->sum('refund_amount');

        $stats = [
            'total_sales' => (int) $statsRow->total_sales,
            'total_spent' => (float) $statsRow->total_spent - $refunded,
            'last_purchase' => $statsRow->last_purchase,
        ];

        return Inertia::render('clients/show', [
            'client' => $client,
            'sales' => $sales,
            'stats' => $stats,
            'credit' => $this->creditBalance($client),
        ]);
    }

    /**
     * What the client owes on active credits, or null when the user or the business has no credits.
     *
     * @return array{balance: float, active: int}|null
     */
    private function creditBalance(Client $client): ?array
    {
        $user = Auth::user();

        if (! BusinessSetting::moduleEnabled('credits') || ! $user->can('credits.view')) {
            return null;
        }

        $row = CreditSale::query()
            ->where('client_id', $client->id)
            ->whereIn('status', [CreditSale::STATUS_ACTIVE, CreditSale::STATUS_OVERDUE])
            ->when($user->isRestrictedToOwnBranch(), fn ($q) => $q->where('branch_id', $user->branch_id))
            ->toBase()
            ->selectRaw('COUNT(*) as active, COALESCE(SUM(balance), 0) as balance')
            ->first();

        return ['balance' => (float) $row->balance, 'active' => (int) $row->active];
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Client $client)
    {
        return Inertia::render('clients/edit', [
            'client' => $client,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Client $client)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'document' => ['required', 'string', 'max:20', Rule::unique('clients', 'document')->ignore($client->id)->where($this->perTenant())],
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:255',
            'email' => ['nullable', 'string', 'email', 'max:255', Rule::unique('clients', 'email')->ignore($client->id)->where($this->perTenant())],
            'birthdate' => 'nullable|date',
        ], $this->duplicateMessages());

        $validated = array_merge($validated, $this->validatedWholesaleFields($request), $this->validatedFiscalFields($request));

        $client->update($validated);

        return redirect()->route('clients.show', $client)->with('success', 'Cliente actualizado exitosamente.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Client $client)
    {
        $client->delete();

        return redirect()->route('clients.index')->with('success', 'Cliente eliminado exitosamente.');
    }
}

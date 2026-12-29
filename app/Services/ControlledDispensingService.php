<?php

namespace App\Services;

use App\Models\BatchMovement;
use App\Models\Client;
use App\Models\ControlledDispensing;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Einvoicing\BillPayloadBuilder;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * What a controlled product asks for before it leaves the shop (optional "controlled_drugs" module): an identified
 * client and the number of the prescription, kept in a register that can be looked up and exported.
 *
 * The register is what this business wants to keep. Whether it is enough for the authority is not something this code
 * knows: no text shown to the user may say so.
 *
 * With the module off nothing is asked, queried or written.
 */
class ControlledDispensingService
{
    public function __construct(private ControlledDrugService $controls) {}

    /**
     * The prescription of a sale that is about to be charged, or null when nothing in it is controlled.
     *
     * @param  list<int>  $productIds
     * @return array{prescription_number: string, prescriber_name: string|null}|null
     *
     * @throws ValidationException
     */
    public function prescriptionFor(Request $request, array $productIds, int $clientId): ?array
    {
        $controlled = $this->controlledAmong($productIds);
        if ($controlled->isEmpty()) {
            return null;
        }

        $names = $this->quoted($controlled);
        $data = $request->validate([
            'dispensing.prescription_number' => ['required', 'string', 'max:50'],
            'dispensing.prescriber_name' => ['nullable', 'string', 'max:120'],
        ], [
            'dispensing.prescription_number.required' => "{$names} es de control especial: véndelo desde el punto de venta, con el cliente identificado y el número de la fórmula médica.",
            'dispensing.prescription_number.max' => 'El número de la fórmula médica no puede tener más de 50 caracteres.',
            'dispensing.prescriber_name.max' => 'El nombre de quien formula no puede tener más de 120 caracteres.',
        ])['dispensing'];

        $client = Client::query()->find($clientId);
        if ($client === null || BillPayloadBuilder::isFinalConsumer($client)) {
            throw ValidationException::withMessages(['client_id' => "{$names} es de control especial: elige al cliente que lo recibe, no Consumidor Final."]);
        }

        return [
            'prescription_number' => trim((string) $data['prescription_number']),
            'prescriber_name' => filled($data['prescriber_name'] ?? null) ? trim((string) $data['prescriber_name']) : null,
        ];
    }

    /**
     * Refuses a way of selling that cannot ask for the prescription when the product is handed over.
     *
     * @param  list<int>  $productIds
     *
     * @throws RuntimeException with $why after the name of the product
     */
    public function refuse(array $productIds, string $why): void
    {
        $controlled = $this->controlledAmong($productIds);

        if ($controlled->isNotEmpty()) {
            throw new RuntimeException($this->quoted($controlled).' es de control especial: '.$why);
        }
    }

    /**
     * Writes the entries of a sale that was just charged. Runs inside its transaction, once its lines exist and its
     * stock left: without an entry there is no sale.
     *
     * @param  array{prescription_number: string, prescriber_name: string|null}|null  $prescription
     *
     * @throws RuntimeException when something controlled got here without its prescription (it was marked a moment ago)
     */
    public function record(Sale $sale, ?array $prescription, User $user): void
    {
        /** @var Collection<int, \App\Models\SaleProduct> $lines */
        $lines = $sale->saleProducts()->get();
        $controlled = $this->controlledAmong($lines->pluck('product_id')->all());
        if ($controlled->isEmpty()) {
            return;
        }
        if ($prescription === null) {
            throw new RuntimeException($this->quoted($controlled).' es de control especial: faltan el cliente y el número de la fórmula médica.');
        }

        $client = Client::query()->findOrFail($sale->client_id);

        foreach ($lines->whereIn('product_id', $controlled->keys()) as $line) {
            $this->write([
                'branch_id' => $sale->branch_id,
                'sale_id' => $sale->id,
                'sale_product_id' => $line->id,
                'product_id' => $line->product_id,
                'client_id' => $client->id,
                'user_id' => $user->id,
                'sale_code' => $sale->code,
                'product_name' => $controlled[$line->product_id],
                'quantity' => $line->quantity,
                'lots' => $this->lotsOf($sale, $line->product_id),
                'patient_name' => $client->name,
                'patient_document' => (string) $client->document,
                ...$prescription,
                'dispensed_at' => now(),
            ]);
        }
    }

    /**
     * The lines a ticket prints under each controlled product of a sale: the prescription number, one line per lot the
     * units left from (as dispensed) and, after a return, how many came back. Nothing of the patient. Built here once, so
     * the thermal ticket and the one printed from the browser say the same; each only wraps them to its paper.
     *
     * A product line has one entry; if a line was registered twice, the latest one that was not annulled speaks.
     * Empty while the module is off and for whoever may not read them: the prescription number is health data, so only
     * who reads the register (controlled_drugs.view_register) and the seller of the sale, who hands over the ticket,
     * get it. Every way out (thermal receipt, sale page, browser ticket) comes through here; the rest of the ticket is
     * printed as usual.
     *
     * @return array<int, list<string>> sale line id => lines
     */
    public function ticketLines(Sale $sale, User $user): array
    {
        if (! $this->controls->enabled() || ! ($user->can('controlled_drugs.view_register') || $sale->seller_id === $user->id)) {
            return [];
        }

        return ControlledDispensing::query()
            ->where('sale_id', $sale->id)
            ->whereNull('annulled_at')
            ->whereNotNull('sale_product_id')
            ->orderByDesc('id')
            ->get(['id', 'sale_product_id', 'quantity', 'returned_quantity', 'prescription_number', 'lots'])
            ->unique('sale_product_id')
            ->mapWithKeys(fn (ControlledDispensing $entry) => [$entry->sale_product_id => $this->ticketTextOf($entry)])
            ->all();
    }

    /** @return list<string> */
    private function ticketTextOf(ControlledDispensing $entry): array
    {
        $lines = ['Fórmula: '.$entry->prescription_number];

        foreach ($entry->lots ?? [] as $lot) {
            $lines[] = 'Lote: '.$lot['batch_number'].' x'.number_format($lot['quantity'], 0, ',', '.')
                .($lot['expires_at'] !== null ? ' vence '.Carbon::parse($lot['expires_at'])->format('d/m/y') : '');
        }

        if ($entry->returned_quantity > 0) {
            $lines[] = 'Devuelto: '.number_format($entry->returned_quantity, 0, ',', '.').' de '.number_format($entry->quantity, 0, ',', '.');
        }

        return $lines;
    }

    /** Notes on the entry the units of a product that came back. */
    public function noteReturn(Sale $sale, int $productId, int $quantity): void
    {
        ControlledDispensing::query()->where('sale_id', $sale->id)->where('product_id', $productId)->get()
            ->each(fn (ControlledDispensing $entry) => $entry->forceFill(['returned_quantity' => min($entry->quantity, $entry->returned_quantity + $quantity)])->save());
    }

    /** Notes on its entries that the sale was deleted. */
    public function noteAnnulment(Sale $sale): void
    {
        ControlledDispensing::query()->where('sale_id', $sale->id)->whereNull('annulled_at')->update(['annulled_at' => now()]);
    }

    /**
     * @param  array<int, int>  $productIds
     * @return Collection<int, string> product id => name
     */
    private function controlledAmong(array $productIds): Collection
    {
        if (! $this->controls->enabled() || $productIds === []) {
            return collect();
        }

        return Product::withTrashed()->whereIn('id', $productIds)->whereHas('control', fn ($control) => $control->where('is_controlled', true))->pluck('name', 'id');
    }

    /** @param  Collection<int, string>  $products */
    private function quoted(Collection $products): string
    {
        return $products->map(fn (string $name) => "«{$name}»")->join(', ', ' y ');
    }

    /**
     * The lots the units left from, when the business keeps lots.
     *
     * @return list<array{batch_number: string, expires_at: string|null, quantity: int}>|null
     */
    private function lotsOf(Sale $sale, int $productId): ?array
    {
        $lots = BatchMovement::query()->with('batch:id,batch_number,expires_at')
            ->where('sale_id', $sale->id)->where('product_id', $productId)->where('type', BatchMovement::TYPE_CONSUMPTION)
            ->get()
            ->map(fn (BatchMovement $entry) => [
                'batch_number' => $entry->batch->batch_number ?? '—',
                'expires_at' => $entry->batch?->expires_at?->toDateString(),
                'quantity' => abs((int) $entry->quantity),
            ])
            ->values()->all();

        return $lots === [] ? null : $lots;
    }

    /**
     * A failed query carries its values in the message, and that message ends in the log: the patient must not.
     *
     * @param  array<string, mixed>  $entry
     */
    private function write(array $entry): void
    {
        try {
            ControlledDispensing::create($entry);
        } catch (QueryException $e) {
            throw new QueryException($e->getConnectionName(), $e->getSql(), [], $e->getPrevious() ?? new RuntimeException('Dispensing entry not written'));
        }
    }
}

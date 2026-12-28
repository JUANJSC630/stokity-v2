<?php

namespace App\Services\Credit;

use App\Models\CreditSale;
use App\Models\Product;
use App\Models\User;
use App\Services\Batches\BatchLedger;
use App\Services\ControlledDispensingService;
use App\Services\Credit\Strategies\CreditStrategyInterface;
use App\Services\Credit\Strategies\DeferredSaleStrategy;
use App\Services\Credit\Strategies\ImmediateSaleStrategy;
use App\Services\Einvoicing\EinvoicingException;
use App\Services\Einvoicing\ElectronicInvoiceService;
use App\Services\SalePricingService;
use App\Support\LockedTransaction;
use Illuminate\Support\Facades\DB;

class CreditService
{
    public function __construct(
        private DeferredSaleStrategy $deferredStrategy,
        private ImmediateSaleStrategy $immediateStrategy,
    ) {}

    public function resolveStrategy(string $type): CreditStrategyInterface
    {
        return match ($type) {
            CreditSale::TYPE_LAYAWAY, CreditSale::TYPE_HOLD => $this->deferredStrategy,
            CreditSale::TYPE_INSTALLMENTS, CreditSale::TYPE_DUE_DATE => $this->immediateStrategy,
            default => throw new \InvalidArgumentException("Tipo de crédito no soportado: {$type}"),
        };
    }

    /**
     * Create a new credit sale.
     *
     * @param  array  $data  Credit data (type, client_id, branch_id, notes, due_date, installments_count, initial_payment, prescription)
     * @param  array  $items  Array of ['product_id', 'quantity', 'unit_price', 'subtotal']
     * @param  User  $user  The user creating the credit
     *
     * @throws \RuntimeException
     */
    public function create(array $data, array $items, User $user): CreditSale
    {
        $strategy = $this->resolveStrategy($data['type']);

        return LockedTransaction::run(function () use ($data, $items, $user, $strategy) {
            // Validate stock availability
            $this->validateStock($items, $strategy->reservesStock());

            // Calculate total
            $totalAmount = collect($items)->sum('subtotal');

            // Generate code
            $code = CreditSale::generateCode($data['branch_id']);

            // Installments split what is still owed, so a down payment lowers each one.
            $installmentAmount = null;
            if ($data['type'] === CreditSale::TYPE_INSTALLMENTS && ! empty($data['installments_count'])) {
                $downPayment = min(max((float) ($data['initial_payment'] ?? 0), 0), (float) $totalAmount);
                $installmentAmount = round(($totalAmount - $downPayment) / $data['installments_count'], 2);
            }

            $credit = CreditSale::create([
                'client_id' => $data['client_id'],
                'branch_id' => $data['branch_id'],
                'seller_id' => $user->id,
                'code' => $code,
                'type' => $data['type'],
                'total_amount' => $totalAmount,
                'prices_include_vat' => app(SalePricingService::class)->pricesIncludeVat(),
                'amount_paid' => 0,
                'balance' => $totalAmount,
                'installments_count' => $data['installments_count'] ?? null,
                'installment_amount' => $installmentAmount,
                'due_date' => $data['due_date'] ?? null,
                'notes' => $data['notes'] ?? null,
                'status' => CreditSale::STATUS_ACTIVE,
            ]);

            // Snapshot products with purchase price
            $purchasePrices = Product::whereIn('id', collect($items)->pluck('product_id'))
                ->pluck('purchase_price', 'id');

            foreach ($items as $item) {
                $product = Product::find($item['product_id']);
                $credit->items()->create([
                    'product_id' => $item['product_id'],
                    'product_name' => $product->name,
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'subtotal' => $item['subtotal'],
                    'purchase_price_snapshot' => $purchasePrices->get($item['product_id']),
                ]);
            }

            $credit->load('items');

            // Apply stock effects
            $strategy->handleStockOnCreate($credit, $user);

            // For immediate sale types, create the Sale now
            if ($strategy instanceof ImmediateSaleStrategy) {
                $sale = $strategy->createSaleForCredit($credit, $user);
                app(ControlledDispensingService::class)->record($sale, $data['prescription'] ?? null, $user);
                $credit->sale_id = $sale->id;
                $credit->save();
            }

            return $credit;
        });
    }

    /**
     * Cancel a credit sale. Only admin/encargado can do this.
     */
    public function cancel(CreditSale $credit, User $user): void
    {
        $invoices = app(ElectronicInvoiceService::class);

        // With the electronic invoice the NIT is held from the check of the invoice to the end of the cancellation, so an
        // invoice cannot start for a credit that is being cancelled.
        try {
            $invoices->exclusively(function () use ($credit, $user, $invoices) {
                $credit->refresh();

                if (! in_array($credit->status, [CreditSale::STATUS_ACTIVE, CreditSale::STATUS_OVERDUE])) {
                    throw new \RuntimeException('Solo se pueden cancelar créditos activos.');
                }

                $this->annulElectronicInvoice($credit, $invoices);

                $strategy = $this->resolveStrategy($credit->type);

                DB::transaction(function () use ($credit, $user, $strategy) {
                    $credit->load('items');
                    $strategy->handleCancellation($credit, $user);
                });
            });
        } catch (EinvoicingException $e) {
            throw new \RuntimeException($e->getMessage());
        }
    }

    /**
     * Update the installment plan (count + due date) of an active, unpaid
     * "Cuotas" credit — the amount/date entered wrong at creation time is a
     * common slip and forcing "cancel and redo" for a typo is unnecessarily
     * disruptive. Deliberately narrow to avoid side effects:
     * - Only CreditSale::TYPE_INSTALLMENTS has a plan to edit at all (layaway/
     *   hold/due_date don't use installments_count/installment_amount).
     * - Only while active/overdue — a completed or cancelled credit's plan
     *   is history, not something to rewrite.
     * - Only before any payment is registered — payments are a running
     *   balance with no link to a specific installment number, so changing
     *   the count after money has already moved would make "installment 2
     *   of 3" meaningless. Recreate the credit instead in that case.
     * total_amount/balance and the mirror Sale (which never stored a plan)
     * are untouched — this only rewrites installments_count/installment_amount/due_date.
     *
     * @throws \RuntimeException
     */
    public function updateInstallments(CreditSale $credit, int $installmentsCount, string $dueDate): CreditSale
    {
        if ($credit->type !== CreditSale::TYPE_INSTALLMENTS) {
            throw new \RuntimeException('Solo los créditos en cuotas tienen un plan de pagos editable.');
        }

        if (! in_array($credit->status, [CreditSale::STATUS_ACTIVE, CreditSale::STATUS_OVERDUE])) {
            throw new \RuntimeException('Solo se puede editar el plan de un crédito activo.');
        }

        if (bccomp((string) $credit->amount_paid, '0', 2) !== 0) {
            throw new \RuntimeException('No se puede editar el plan de cuotas de un crédito que ya tiene abonos registrados.');
        }

        $invoices = app(ElectronicInvoiceService::class);
        if ($invoices->enabled() && $credit->sale !== null && ($reason = $invoices->blocksDueDateChange($credit->sale))) {
            throw new \RuntimeException($reason);
        }

        $credit->update([
            'installments_count' => $installmentsCount,
            'installment_amount' => round((float) $credit->total_amount / $installmentsCount, 2),
            'due_date' => $dueDate,
        ]);

        return $credit->fresh();
    }

    /**
     * Validate that there is enough stock for the requested items.
     */
    private function validateStock(array $items, bool $checkReserved): void
    {
        // One check per product: two lines of the same product must not each
        // pass against the same available units.
        $quantities = [];
        foreach ($items as $item) {
            $quantities[$item['product_id']] = ($quantities[$item['product_id']] ?? 0) + $item['quantity'];
        }

        foreach ($quantities as $productId => $quantity) {
            $item = ['product_id' => $productId, 'quantity' => $quantity];
            $product = Product::find($item['product_id']);
            if (! $product || $product->isService()) {
                continue;
            }

            // Without the optional "batches" module (or its block_expired
            // option) sellable() is the plain stock and runs no query.
            $sellable = app(BatchLedger::class)->sellable($product);
            $available = $checkReserved ? max(0, $sellable - ($product->reserved_stock ?? 0)) : $sellable;

            if ($available < $item['quantity']) {
                throw new \RuntimeException(
                    "Stock insuficiente para {$product->name}. Disponible: {$available}"
                    .($sellable < $product->stock ? ' (sin contar unidades vencidas)' : '')
                );
            }
        }
    }

    /**
     * A credit whose sale has a validated electronic invoice is annulled with its credit note first: cancelling it
     * without one would leave the invoice standing at the DIAN. Nothing happens for a business without the module
     * or for a credit that was never invoiced.
     *
     * @throws \RuntimeException when the credit cannot be cancelled yet
     */
    private function annulElectronicInvoice(CreditSale $credit, ElectronicInvoiceService $invoices): void
    {
        if (! $invoices->enabled() || $credit->sale === null) {
            return;
        }

        if ($reason = $invoices->blocksDeletion($credit->sale)) {
            throw new \RuntimeException($reason);
        }

        try {
            $note = $invoices->annul($credit->sale);
        } catch (EinvoicingException $e) {
            throw new \RuntimeException('No se canceló el crédito: '.$e->getMessage());
        }

        if ($note !== null && ! $note->isValidated()) {
            throw new \RuntimeException('No se canceló el crédito: la nota crédito que anula su factura electrónica no pasó. '.($note->last_error['message'] ?? 'Inténtalo de nuevo.'));
        }
    }
}

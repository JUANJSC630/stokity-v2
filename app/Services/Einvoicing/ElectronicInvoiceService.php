<?php

namespace App\Services\Einvoicing;

use App\Models\EinvoicingAccount;
use App\Models\ElectronicDocument;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Services\SaleRefunds;
use App\Tenancy\TenantManager;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Sends the invoice of a sale, and the credit notes that undo it, to the DIAN through Factus, on request and in
 * the same call: there is no queue.
 *
 * Whatever Factus answers ends in one of three places. validated: the DIAN accepted it and the document holds its
 * number, CUFE (CUDE for a note) and QR. rejected: Factus or the DIAN refused it; the business fixes the data and
 * asks again, and the refused document is removed from Factus so it does not block the NIT. queued: nobody could
 * answer (Factus down, another document pending on the same NIT, bad credentials); the same reference is sent
 * again on the next request, which is safe because a repeated reference is settled by looking it up.
 */
class ElectronicInvoiceService
{
    /** Seconds a single send may hold the NIT: Factus accepts one pending document per NIT at a time. */
    private const LOCK_SECONDS = 90;

    /** DIAN correction concepts of a credit note. */
    public const CONCEPT_PARTIAL_RETURN = 1;

    public const CONCEPT_ANNULMENT = 2;

    public function __construct(private BillPayloadBuilder $builder, private SaleRefunds $refunds) {}

    /** Whether the current business has the optional "einvoicing" module on (it fails closed). */
    public function enabled(): bool
    {
        return app(TenantManager::class)->get()?->hasFeature('einvoicing') ?? false;
    }

    public function billOf(Sale $sale): ?ElectronicDocument
    {
        return ElectronicDocument::query()->where('sale_id', $sale->id)->where('kind', ElectronicDocument::KIND_BILL)->latest('id')->first();
    }

    /**
     * @throws EinvoicingException when the sale cannot be invoiced yet; the message is shown to the business
     */
    public function issueBill(Sale $sale): ElectronicDocument
    {
        $account = $this->account();
        $rangeId = $this->billRange($sale);

        $existing = $this->billOf($sale);
        if ($existing?->isValidated()) {
            return $existing;
        }
        if ($sale->saleReturns()->exists()) {
            throw new EinvoicingException('Esta venta ya tiene devoluciones: la factura electrónica se emite antes de devolver productos.');
        }

        return $this->withLock($account, $existing, fn () => $this->transmit(
            $account, $existing, $rangeId, ElectronicDocument::KIND_BILL, ['sale_id' => $sale->id], $sale->total,
            fn (string $reference) => $this->builder->build($sale, $account, $rangeId, $reference),
            fn () => sprintf('STK-%d-S%d-%d', $sale->tenant_id, $sale->id, $this->tries($sale->id, ElectronicDocument::KIND_BILL, null) + 1),
        ));
    }

    /**
     * The credit note of a partial return. Null when the sale has no validated invoice: there is nothing to credit.
     *
     * @throws EinvoicingException when the note cannot be made yet
     */
    public function issueCreditNote(SaleReturn $saleReturn): ?ElectronicDocument
    {
        $sale = $saleReturn->sale;
        $bill = $this->billOf($sale);
        if ($bill === null || ! $bill->isValidated()) {
            return null;
        }

        $existing = ElectronicDocument::query()->where('sale_return_id', $saleReturn->id)->where('kind', ElectronicDocument::KIND_CREDIT_NOTE)->latest('id')->first();
        if ($existing?->isValidated()) {
            return $existing;
        }

        $account = $this->account();
        $rangeId = $this->creditNoteRange($account);

        $saleReturn->loadMissing('lines');
        $units = $saleReturn->lines->pluck('quantity', 'product_id')->map(fn ($quantity) => (int) $quantity)->all();
        $targetCents = (int) round($saleReturn->lines->sum(fn ($line) => (float) $line->refund_amount) * 100);

        return $this->withLock($account, $existing, fn () => $this->transmit(
            $account, $existing, $rangeId, ElectronicDocument::KIND_CREDIT_NOTE,
            ['sale_id' => $sale->id, 'sale_return_id' => $saleReturn->id, 'parent_id' => $bill->id], number_format($targetCents / 100, 2, '.', ''),
            fn (string $reference) => $this->builder->buildCreditNote($sale, $account, $rangeId, $reference, (string) $bill->number, self::CONCEPT_PARTIAL_RETURN, $units, $targetCents, "Devolución de la venta {$sale->code}"),
            fn () => sprintf('STK-%d-R%d-%d', $sale->tenant_id, $saleReturn->id, $this->tries($sale->id, ElectronicDocument::KIND_CREDIT_NOTE, $saleReturn->id) + 1),
        ));
    }

    /**
     * Whether the invoice of a sale stands in the way of deleting it. Null when it does not: no invoice, one the
     * DIAN never validated, or one already credited in full. Otherwise the reason, to show the business.
     */
    public function blocksDeletion(Sale $sale): ?string
    {
        $bill = $this->billOf($sale);
        if ($bill === null || $bill->status === ElectronicDocument::STATUS_REJECTED) {
            return null;
        }
        if (in_array($bill->status, [ElectronicDocument::STATUS_QUEUED, ElectronicDocument::STATUS_SENDING], true)) {
            return 'La factura electrónica de esta venta está pendiente. Termina de emitirla (o espera a que la DIAN la confirme) antes de eliminar la venta.';
        }

        $returnIds = $sale->saleReturns()->pluck('id');
        $credited = ElectronicDocument::query()->where('kind', ElectronicDocument::KIND_CREDIT_NOTE)->where('status', ElectronicDocument::STATUS_VALIDATED)
            ->whereIn('sale_return_id', $returnIds)->pluck('sale_return_id');
        if ($returnIds->diff($credited)->isNotEmpty()) {
            return 'Una devolución de esta venta no tiene su nota crédito electrónica validada. Termínala de emitir antes de eliminar la venta.';
        }

        return null;
    }

    /**
     * Cancels what is left of the validated invoice of a sale about to be deleted. Null when there is nothing left to
     * cancel (no validated invoice, or it was already returned in full).
     *
     * @throws EinvoicingException when the note cannot be made yet
     */
    public function annul(Sale $sale): ?ElectronicDocument
    {
        $bill = $this->billOf($sale);
        if ($bill === null || ! $bill->isValidated()) {
            return null;
        }

        $sale->loadMissing('saleProducts');
        $returned = $this->refunds->returnedQuantities($sale);
        $units = [];
        foreach ($sale->saleProducts as $line) {
            $left = (int) $line->quantity - (int) ($returned[$line->product_id] ?? 0);
            if ($left > 0) {
                $units[$line->product_id] = $left;
            }
        }
        $refundedCents = (int) round($sale->saleReturns()->with('lines')->get()->sum(fn (SaleReturn $return) => $return->lines->sum(fn ($line) => (float) $line->refund_amount)) * 100);
        $targetCents = (int) round((float) $sale->total * 100) - $refundedCents;
        if ($units === [] || $targetCents <= 0) {
            return null;
        }

        $existing = ElectronicDocument::query()->where('sale_id', $sale->id)->whereNull('sale_return_id')->where('kind', ElectronicDocument::KIND_CREDIT_NOTE)->latest('id')->first();
        if ($existing?->isValidated()) {
            return $existing;
        }

        $account = $this->account();
        $rangeId = $this->creditNoteRange($account);
        $concept = $refundedCents === 0 ? self::CONCEPT_ANNULMENT : self::CONCEPT_PARTIAL_RETURN;

        return $this->withLock($account, $existing, fn () => $this->transmit(
            $account, $existing, $rangeId, ElectronicDocument::KIND_CREDIT_NOTE,
            ['sale_id' => $sale->id, 'parent_id' => $bill->id], number_format($targetCents / 100, 2, '.', ''),
            fn (string $reference) => $this->builder->buildCreditNote($sale, $account, $rangeId, $reference, (string) $bill->number, $concept, $units, $targetCents, "Anulación de la venta {$sale->code}"),
            fn () => sprintf('STK-%d-A%d-%d', $sale->tenant_id, $sale->id, $this->tries($sale->id, ElectronicDocument::KIND_CREDIT_NOTE, null) + 1),
        ));
    }

    private function account(): EinvoicingAccount
    {
        if (! $this->enabled()) {
            throw new EinvoicingException('El negocio no tiene activa la facturación electrónica.');
        }

        $account = EinvoicingAccount::query()->first();
        if ($account === null || ! $account->hasCredentials()) {
            throw new EinvoicingException('La facturación electrónica del negocio todavía no está configurada. Escríbenos para terminarla.');
        }

        return $account;
    }

    private function billRange(Sale $sale): int
    {
        $rangeId = $sale->branch?->einvoice_numbering_range_id;
        if ($rangeId === null) {
            throw new EinvoicingException('La sede de esta venta no tiene un rango de numeración de facturas asignado.');
        }

        return (int) $rangeId;
    }

    private function creditNoteRange(EinvoicingAccount $account): int
    {
        if ($account->credit_note_range_id === null) {
            throw new EinvoicingException('El negocio no tiene un rango de numeración de notas crédito asignado.');
        }

        return (int) $account->credit_note_range_id;
    }

    /**
     * @param  Closure(): ElectronicDocument  $send
     */
    private function withLock(EinvoicingAccount $account, ?ElectronicDocument $existing, Closure $send): ElectronicDocument
    {
        if ($existing?->status === ElectronicDocument::STATUS_SENDING && $existing->updated_at->gt(now()->subSeconds(self::LOCK_SECONDS))) {
            throw new EinvoicingException('Este documento ya se está enviando. Espera un momento y revisa su estado.');
        }

        $lock = Cache::lock('einvoicing:'.$account->tenant_id, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new EinvoicingException('Hay otro documento en proceso. Inténtalo de nuevo en unos segundos.');
        }

        try {
            return $send();
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, int>  $owner  sale_id, sale_return_id, parent_id of the document
     * @param  Closure(string): array{payload: array<string, mixed>, total: string}  $build
     * @param  Closure(): string  $newReference
     */
    private function transmit(EinvoicingAccount $account, ?ElectronicDocument $previous, int $rangeId, string $kind, array $owner, string|float $fallbackTotal, Closure $build, Closure $newReference): ElectronicDocument
    {
        $reuse = in_array($previous?->status, [ElectronicDocument::STATUS_QUEUED, ElectronicDocument::STATUS_SENDING], true);
        $reference = $reuse ? $previous->reference_code : $newReference();

        try {
            $built = $build($reference);
        } catch (EinvoicingException $e) {
            return $this->refused($previous, $owner, $kind, $account, $reference, $rangeId, (string) $fallbackTotal, $e->getMessage());
        }

        $document = $reuse ? $previous : new ElectronicDocument($owner + ['kind' => $kind, 'reference_code' => $reference]);
        $document->fill(['status' => ElectronicDocument::STATUS_SENDING, 'environment' => $account->environment, 'numbering_range_id' => $rangeId, 'total' => $built['total']]);
        $document->forceFill(['parent_id' => $owner['parent_id'] ?? null]);
        $document->attempts = (int) $document->attempts + 1;
        $document->last_error = null;
        $document->next_attempt_at = null;
        $document->save();

        $noun = $kind === ElectronicDocument::KIND_BILL ? 'factura' : 'nota crédito';

        try {
            $client = new FactusClient($account);
            $response = $kind === ElectronicDocument::KIND_BILL ? $client->validateBill($built['payload']) : $client->validateCreditNote($built['payload']);

            if ($response->status() === 409) {
                return $this->settlePending($document, $client);
            }

            if ($response->successful() && filled($response->json('data.number'))) {
                if ($response->json('data.is_validated') === false) {
                    return $this->reject($document, $client, "La DIAN no validó la {$noun}.", (array) $response->json('data.errors', []));
                }

                return $this->validated($document, (array) $response->json('data'));
            }

            if ($response->status() === 422 || $response->status() === 400) {
                $details = (array) ($response->json('data.errors') ?? $response->json('errors') ?? []);

                return $this->reject($document, $client, (string) ($response->json('message') ?: "Factus rechazó la {$noun}."), $details);
            }

            return $this->postponed($document, $response->status() === 429 || $response->serverError()
                ? 'Factus no pudo atender la solicitud. Inténtalo de nuevo en unos minutos.'
                : 'Factus respondió algo inesperado ('.$response->status().'). Inténtalo de nuevo o avísanos si se repite.');
        } catch (EinvoicingException $e) {
            return $this->postponed($document, $e->getMessage());
        }
    }

    /**
     * Factus said another document is pending on the NIT. If the pending one is ours (an answer was lost), take its
     * result; if it is someone else's, wait.
     */
    private function settlePending(ElectronicDocument $document, FactusClient $client): ElectronicDocument
    {
        $isBill = $document->kind === ElectronicDocument::KIND_BILL;
        $ours = $isBill ? $client->findBillByReference($document->reference_code) : $client->findCreditNoteByReference($document->reference_code);

        if ($ours !== null && filled($ours['number'] ?? null)) {
            $full = $isBill ? $client->bill((string) $ours['number']) : $client->creditNote((string) $ours['number']);
            if ($full->successful() && $full->json('data.is_validated') === true) {
                return $this->validated($document, (array) $full->json('data'));
            }
        }

        return $this->postponed($document, 'La DIAN todavía tiene un documento de este negocio por confirmar. Inténtalo de nuevo en unos minutos.');
    }

    /** @param  array<string, mixed>  $data */
    private function validated(ElectronicDocument $document, array $data): ElectronicDocument
    {
        $document->forceFill([
            'status' => ElectronicDocument::STATUS_VALIDATED,
            'number' => $data['number'] ?? null,
            'document_key' => $data['cufe'] ?? $data['cude'] ?? null,
            'qr_url' => $data['links']['qr'] ?? null,
            'validated_at' => now(),
            'last_error' => null,
            'next_attempt_at' => null,
        ])->save();

        return $document;
    }

    /** @param  array<int|string, mixed>  $details */
    private function reject(ElectronicDocument $document, FactusClient $client, string $message, array $details): ElectronicDocument
    {
        $document->forceFill([
            'status' => ElectronicDocument::STATUS_REJECTED,
            'last_error' => ['message' => $message, 'details' => $details],
            'next_attempt_at' => null,
        ])->save();

        try {
            $document->kind === ElectronicDocument::KIND_BILL ? $client->deleteBill($document->reference_code) : $client->deleteCreditNote($document->reference_code);
        } catch (EinvoicingException $e) {
            Log::warning('Could not remove a rejected document from Factus', ['reference' => $document->reference_code, 'message' => $e->getMessage()]);
        }

        return $document;
    }

    private function postponed(ElectronicDocument $document, string $message): ElectronicDocument
    {
        $document->forceFill([
            'status' => ElectronicDocument::STATUS_QUEUED,
            'last_error' => ['message' => $message, 'details' => []],
            'next_attempt_at' => now()->addMinutes(2),
        ])->save();

        return $document;
    }

    /**
     * What cannot become a document as it is: nothing is sent, the reason is kept for the business to fix.
     *
     * @param  array<string, int>  $owner
     */
    private function refused(?ElectronicDocument $previous, array $owner, string $kind, EinvoicingAccount $account, string $reference, int $rangeId, string $total, string $message): ElectronicDocument
    {
        $document = ($previous !== null && $previous->status !== ElectronicDocument::STATUS_VALIDATED)
            ? $previous
            : new ElectronicDocument($owner + ['kind' => $kind, 'reference_code' => $reference]);

        $document->fill(['environment' => $account->environment, 'numbering_range_id' => $rangeId, 'total' => $total]);
        $document->forceFill([
            'parent_id' => $owner['parent_id'] ?? null,
            'status' => ElectronicDocument::STATUS_REJECTED,
            'last_error' => ['message' => $message, 'details' => []],
            'next_attempt_at' => null,
        ])->save();

        return $document;
    }

    /** One reference per try after a rejection: Factus keeps no trace of a deleted one, but never reuses it blindly. */
    private function tries(int $saleId, string $kind, ?int $returnId): int
    {
        return ElectronicDocument::query()->where('sale_id', $saleId)->where('kind', $kind)
            ->when($returnId !== null, fn ($query) => $query->where('sale_return_id', $returnId), fn ($query) => $query->whereNull('sale_return_id'))
            ->count();
    }
}

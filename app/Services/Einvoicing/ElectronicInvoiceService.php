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

    /** Whether this instance holds the NIT already (see exclusively()). */
    private bool $holding = false;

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
     * @param  array<string, mixed>|null  $customer  who the invoice goes to, when it is asked for at the counter (type,
     *                                               number, name, e-mail; all empty means consumidor final). Without it: what the
     *                                               invoice already had when it is being retried, or else the client of the sale
     *
     * @throws EinvoicingException when the sale cannot be invoiced yet; the message is shown to the business
     */
    public function issueBill(Sale $sale, ?array $customer = null): ElectronicDocument
    {
        $account = $this->account();
        $rangeId = $this->billRange($sale);

        return $this->withLock($account, function () use ($sale, $account, $rangeId, $customer) {
            $existing = $this->billOf($sale);
            if ($existing?->isValidated()) {
                return $existing;
            }
            $this->refuseIfSending($existing);
            if ($sale->saleReturns()->exists()) {
                throw new EinvoicingException('Esta venta ya tiene devoluciones: la factura electrónica se emite antes de devolver productos.');
            }

            // Asking again without writing anything (a retry, from the list too) keeps who the invoice was for; writing
            // something replaces it, also after a rejection.
            $customer ??= $existing?->customer;
            if ($customer !== null) {
                $customer = $this->withKnownBuyer($sale, $customer);
            }

            return $this->transmit(
                $account, $existing, $rangeId, ElectronicDocument::KIND_BILL, ['sale_id' => $sale->id], $sale->total,
                fn (string $reference) => $this->builder->build($sale, $account, $rangeId, $reference, $customer),
                fn () => sprintf('STK-%d-S%d-%d', $sale->tenant_id, $sale->id, $this->tries($sale->id, ElectronicDocument::KIND_BILL, null) + 1),
                $customer,
            );
        });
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

        $account = $this->account();
        $rangeId = $this->creditNoteRange($account);

        $saleReturn->loadMissing('lines');
        $units = $saleReturn->lines->pluck('quantity', 'product_id')->map(fn ($quantity) => (int) $quantity)->all();
        $targetCents = (int) round($saleReturn->lines->sum(fn ($line) => (float) $line->refund_amount) * 100);

        return $this->withLock($account, function () use ($saleReturn, $sale, $bill, $account, $rangeId, $units, $targetCents) {
            $existing = ElectronicDocument::query()->where('sale_return_id', $saleReturn->id)->where('kind', ElectronicDocument::KIND_CREDIT_NOTE)->latest('id')->first();
            if ($existing?->isValidated()) {
                return $existing;
            }
            $this->refuseIfSending($existing);

            return $this->transmit(
                $account, $existing, $rangeId, ElectronicDocument::KIND_CREDIT_NOTE,
                ['sale_id' => $sale->id, 'sale_return_id' => $saleReturn->id, 'parent_id' => $bill->id], number_format($targetCents / 100, 2, '.', ''),
                fn (string $reference) => $this->builder->buildCreditNote($sale, $account, $rangeId, $reference, (string) $bill->number, self::CONCEPT_PARTIAL_RETURN, $units, $targetCents, "Devolución de la venta {$sale->code}", $bill->customer),
                fn () => sprintf('STK-%d-R%d-%d', $sale->tenant_id, $saleReturn->id, $this->tries($sale->id, ElectronicDocument::KIND_CREDIT_NOTE, $saleReturn->id) + 1),
            );
        });
    }

    /**
     * Whether the sale has an invoice that was sent (or may have been) and so can no longer change what it says.
     * The reason to show the business, or null when the sale is still free to edit.
     */
    public function blocksEditing(Sale $sale): ?string
    {
        $bill = $this->billOf($sale);

        return $bill !== null && $bill->status !== ElectronicDocument::STATUS_REJECTED
            ? 'Esta venta tiene factura electrónica: su estado, total, cliente y método de pago ya no se pueden cambiar. Para corregirla, haz una devolución o elimínala (se anula con una nota crédito).'
            : null;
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
        $refundedCents = (int) round(SaleReturn::query()->where('sale_id', $sale->id)->with('lines')->get()->sum(fn (SaleReturn $return) => (float) $return->lines->sum(fn ($line) => (float) $line->refund_amount)) * 100);
        $targetCents = (int) round((float) $sale->total * 100) - $refundedCents;
        if ($units === [] || $targetCents <= 0) {
            return null;
        }

        $account = $this->account();
        $rangeId = $this->creditNoteRange($account);
        $concept = $refundedCents === 0 ? self::CONCEPT_ANNULMENT : self::CONCEPT_PARTIAL_RETURN;

        return $this->withLock($account, function () use ($sale, $bill, $account, $rangeId, $concept, $units, $targetCents) {
            $existing = ElectronicDocument::query()->where('sale_id', $sale->id)->whereNull('sale_return_id')->where('kind', ElectronicDocument::KIND_CREDIT_NOTE)->latest('id')->first();
            if ($existing?->isValidated()) {
                return $existing;
            }
            $this->refuseIfSending($existing);

            return $this->transmit(
                $account, $existing, $rangeId, ElectronicDocument::KIND_CREDIT_NOTE,
                ['sale_id' => $sale->id, 'parent_id' => $bill->id], number_format($targetCents / 100, 2, '.', ''),
                fn (string $reference) => $this->builder->buildCreditNote($sale, $account, $rangeId, $reference, (string) $bill->number, $concept, $units, $targetCents, "Anulación de la venta {$sale->code}", $bill->customer),
                fn () => sprintf('STK-%d-A%d-%d', $sale->tenant_id, $sale->id, $this->tries($sale->id, ElectronicDocument::KIND_CREDIT_NOTE, null) + 1),
            );
        });
    }

    /**
     * What the counter shows to fill in when the invoice is asked for: what the invoice already had, or the client of the
     * sale when it is someone identified, or nothing (consumidor final).
     *
     * @return array{identification_type: string, identification: string, name: string, email: string}
     */
    public function customerPrefill(Sale $sale): array
    {
        $given = $this->billOf($sale)?->customer;
        if ($given !== null) {
            return [
                'identification_type' => (string) ($given['identification_type'] ?? ''),
                'identification' => (string) ($given['identification'] ?? ''),
                'name' => (string) ($given['name'] ?? ''),
                'email' => (string) ($given['email'] ?? ''),
            ];
        }

        $client = $sale->client;
        if ($client === null || BillPayloadBuilder::isFinalConsumer($client)) {
            return ['identification_type' => '', 'identification' => '', 'name' => '', 'email' => ''];
        }

        $document = trim((string) $client->document);

        return [
            'identification_type' => Nit::documentType($client->identification_type, $document),
            'identification' => $document,
            'name' => (string) $client->name,
            'email' => (string) $client->email,
        ];
    }

    /**
     * The e-mail the documents of a sale are offered to be sent to: the one of who the invoice was made out to, which
     * may be left blank on purpose, or the one of the client of the sale when nobody was written at the counter.
     */
    public function buyerEmail(Sale $sale): ?string
    {
        $given = $this->billOf($sale)?->customer;
        $client = $sale->client;
        // The generic client may carry a filler e-mail: an invoice must never be offered to it.
        $email = $given !== null ? ($given['email'] ?? null) : ($client === null || BillPayloadBuilder::isFinalConsumer($client) ? null : $client->email);

        return filled($email) ? (string) $email : null;
    }

    /**
     * Who the invoice of a sale was made out to, to name it on screen and on the ticket: it may not be the client of the
     * sale. Null when the invoice says nothing of its own and the client of the sale is the one to name.
     *
     * @return array{name: string, identification: string}|null
     */
    public function buyer(?ElectronicDocument $bill): ?array
    {
        $given = $bill?->customer;
        if ($given === null) {
            return null;
        }

        return filled($given['identification'] ?? null)
            ? ['name' => (string) ($given['name'] ?? ''), 'identification' => (string) $given['identification']]
            : ['name' => 'Consumidor final', 'identification' => ''];
    }

    /** The number of the validated invoice that deleting the sale would annul with a credit note, or null. */
    public function invoiceToAnnul(Sale $sale): ?string
    {
        $bill = $this->billOf($sale);

        return $bill !== null && $bill->isValidated() && $sale->status !== 'cancelled' ? (string) $bill->number : null;
    }

    /**
     * When what was written is the client of the sale (same document), the invoice keeps what that client has on file
     * about the kind of person, the tax responsibility and the address; for anybody else it is worked out from the document.
     *
     * @param  array<string, string|null>  $customer
     * @return array<string, string|null>
     */
    private function withKnownBuyer(Sale $sale, array $customer): array
    {
        $client = $sale->client;
        $document = $this->documentKey((string) ($customer['identification'] ?? ''));
        if ($client === null || $document === '' || BillPayloadBuilder::isFinalConsumer($client) || $document !== $this->documentKey((string) $client->document)) {
            return $customer;
        }

        return $customer + [
            'legal_organization' => $client->legal_organization ?: null,
            'tribute_code' => $client->tribute_code ?: null,
            ...(filled($client->address) && filled($client->municipality_code) ? ['address' => $client->address, 'municipality_code' => $client->municipality_code] : []),
        ];
    }

    /** A document without its check digit or punctuation, to tell whether two writings are the same one. */
    private function documentKey(string $document): string
    {
        [$base] = explode('-', trim($document), 2);

        return strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $base) ?? '');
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
     * Runs a send while holding the NIT, so two requests never decide from the same stale document.
     *
     * @param  Closure(): ElectronicDocument  $send
     */
    private function withLock(EinvoicingAccount $account, Closure $send): ElectronicDocument
    {
        if ($this->holding) {
            return $send();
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
     * Runs something while holding the NIT, so that no invoice of this business starts in the middle of it. A sale or a
     * credit is cancelled this way: the invoice check, the credit note and the cancellation itself happen with no
     * invoice able to slip in between, and the credit note taken inside does not ask for the NIT again.
     *
     * @template T
     *
     * @param  Closure(): T  $then
     * @return T
     *
     * @throws EinvoicingException when another document of the business is in process
     */
    public function exclusively(Closure $then): mixed
    {
        $account = $this->enabled() ? EinvoicingAccount::query()->first() : null;
        if ($account === null || $this->holding) {
            return $then();
        }

        $lock = Cache::lock('einvoicing:'.$account->tenant_id, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new EinvoicingException('Hay otro documento en proceso. Inténtalo de nuevo en unos segundos.');
        }

        $this->holding = true;
        try {
            return $then();
        } finally {
            $this->holding = false;
            $lock->release();
        }
    }

    /**
     * The reason the due date of the credit cannot change: its invoice already says it.
     */
    public function blocksDueDateChange(Sale $sale): ?string
    {
        $bill = $this->billOf($sale);

        return $bill !== null && $bill->status !== ElectronicDocument::STATUS_REJECTED
            ? 'Este crédito ya tiene factura electrónica: la fecha de vencimiento está en la factura y no se puede cambiar.'
            : null;
    }

    private function refuseIfSending(?ElectronicDocument $existing): void
    {
        if ($existing?->status === ElectronicDocument::STATUS_SENDING && $existing->updated_at->gt(now()->subSeconds(self::LOCK_SECONDS))) {
            throw new EinvoicingException('Este documento ya se está enviando. Espera un momento y revisa su estado.');
        }
    }

    /**
     * @param  array<string, int>  $owner  sale_id, sale_return_id, parent_id of the document
     * @param  Closure(string): array{payload: array<string, mixed>, total: string}  $build
     * @param  Closure(): string  $newReference
     */
    private function transmit(EinvoicingAccount $account, ?ElectronicDocument $previous, int $rangeId, string $kind, array $owner, string|float $fallbackTotal, Closure $build, Closure $newReference, ?array $customer = null): ElectronicDocument
    {
        $reuse = in_array($previous?->status, [ElectronicDocument::STATUS_QUEUED, ElectronicDocument::STATUS_SENDING], true);

        // A refused document Factus did not confirm removing still blocks the NIT: settle it before anything new.
        if ($previous?->status === ElectronicDocument::STATUS_REJECTED && ($previous->last_error['cleanup_pending'] ?? false)) {
            try {
                if (! $this->remove($previous, new FactusClient($account))) {
                    return $this->keepCleanupPending($previous, 'Factus todavía no confirmó quitar el documento rechazado anterior. Inténtalo de nuevo en unos minutos.');
                }
            } catch (EinvoicingException $e) {
                return $this->keepCleanupPending($previous, $e->getMessage());
            }
        }

        // The answer to a send may have been lost: if Factus already validated this reference, take it instead of
        // judging the sale again (it may have changed since) and risking a second fiscal document.
        if ($reuse) {
            try {
                $found = $this->lookup($previous, new FactusClient($account));
                if ($found !== null) {
                    return $this->validated($previous, $found);
                }
            } catch (EinvoicingException $e) {
                return $this->postponed($previous, $e->getMessage());
            }
        }

        $reference = $reuse ? $previous->reference_code : $newReference();

        try {
            $built = $build($reference);
        } catch (EinvoicingException $e) {
            return $this->refused($previous, $owner, $kind, $account, $reference, $rangeId, (string) $fallbackTotal, $e->getMessage(), $customer);
        }

        $document = $reuse ? $previous : new ElectronicDocument($owner + ['kind' => $kind, 'reference_code' => $reference]);
        $document->fill(['status' => ElectronicDocument::STATUS_SENDING, 'environment' => $account->environment, 'numbering_range_id' => $rangeId, 'total' => $built['total']]);
        $document->forceFill(['parent_id' => $owner['parent_id'] ?? null]);
        $document->customer = $customer ?? ($reuse ? $document->customer : null);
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
        $found = $this->lookup($document, $client);
        if ($found !== null) {
            return $this->validated($document, $found);
        }

        return $this->postponed($document, 'La DIAN todavía tiene un documento de este negocio por confirmar. Inténtalo de nuevo en unos minutos.');
    }

    /**
     * What Factus holds, validated, under the reference of the document; null when it holds nothing or not yet validated.
     *
     * @return array<string, mixed>|null
     */
    private function lookup(ElectronicDocument $document, FactusClient $client): ?array
    {
        $isBill = $document->kind === ElectronicDocument::KIND_BILL;
        $ours = $isBill ? $client->findBillByReference($document->reference_code) : $client->findCreditNoteByReference($document->reference_code);

        if ($ours === null || blank($ours['number'] ?? null)) {
            return null;
        }

        $full = $isBill ? $client->bill((string) $ours['number']) : $client->creditNote((string) $ours['number']);

        return $full->successful() && $full->json('data.is_validated') === true ? (array) $full->json('data') : null;
    }

    /** @param  array<string, mixed>  $data */
    private function validated(ElectronicDocument $document, array $data): ElectronicDocument
    {
        $document->forceFill([
            'status' => ElectronicDocument::STATUS_VALIDATED,
            'number' => $data['number'] ?? null,
            'document_key' => $data['cufe'] ?? $data['cude'] ?? null,
            'qr_url' => $data['links']['qr'] ?? null,
            'public_url' => $data['links']['public_url'] ?? null,
            'issuer_nit' => $this->issuerNit($data),
            'validated_at' => now(),
            'last_error' => null,
            'next_attempt_at' => null,
        ])->save();

        return $document;
    }

    /**
     * The NIT (with its check digit) Factus says issued the document: what the ticket must show even if the business
     * edits its NIT later.
     *
     * @param  array<string, mixed>  $data
     */
    private function issuerNit(array $data): ?string
    {
        $nit = $data['company']['nit'] ?? null;
        if (blank($nit)) {
            return null;
        }

        $dv = $data['company']['dv'] ?? null;

        return filled($dv) ? "{$nit}-{$dv}" : (string) $nit;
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
            $this->remove($document, $client);
        } catch (EinvoicingException $e) {
            Log::warning('Could not remove a rejected document from Factus', ['reference' => $document->reference_code, 'message' => $e->getMessage()]);
            $this->keepCleanupPending($document, $document->last_error['message'] ?? $message);
        }

        return $document;
    }

    /**
     * Removes a refused document from Factus. Done when Factus says so or has no such document; otherwise the
     * document is marked, and the next attempt removes it before sending anything new.
     */
    private function remove(ElectronicDocument $document, FactusClient $client): bool
    {
        $response = $document->kind === ElectronicDocument::KIND_BILL ? $client->deleteBill($document->reference_code) : $client->deleteCreditNote($document->reference_code);

        if ($response->successful() || $response->status() === 404) {
            if ($document->last_error['cleanup_pending'] ?? false) {
                $document->forceFill(['last_error' => ['message' => $document->last_error['message'] ?? '', 'details' => $document->last_error['details'] ?? []]])->save();
            }

            return true;
        }

        Log::warning('Factus did not confirm removing a refused document', ['reference' => $document->reference_code, 'status' => $response->status()]);
        $this->keepCleanupPending($document, $document->last_error['message'] ?? '');

        return false;
    }

    private function keepCleanupPending(ElectronicDocument $document, string $message): ElectronicDocument
    {
        $document->forceFill(['last_error' => ['message' => $message, 'details' => $document->last_error['details'] ?? [], 'cleanup_pending' => true]])->save();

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
    private function refused(?ElectronicDocument $previous, array $owner, string $kind, EinvoicingAccount $account, string $reference, int $rangeId, string $total, string $message, ?array $customer = null): ElectronicDocument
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
            'customer' => $customer ?? $document->customer,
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

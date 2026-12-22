<?php

namespace App\Services\Einvoicing;

use App\Models\EinvoicingAccount;
use App\Models\ElectronicDocument;
use App\Models\Sale;
use App\Tenancy\TenantManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Sends the invoice of a sale to the DIAN through Factus, on request and in the same call: there is no queue.
 *
 * Whatever Factus answers ends in one of three places. validated: the DIAN accepted it and the document holds its
 * number, CUFE and QR. rejected: Factus or the DIAN refused it; the business fixes the data and asks again, and the
 * refused document is removed from Factus so it does not block the NIT. queued: nobody could answer (Factus down,
 * another invoice pending on the same NIT, bad credentials); the same reference is sent again on the next request,
 * which is safe because Factus answers a repeated reference with the document it already has.
 */
class ElectronicInvoiceService
{
    /** Seconds a single send may hold the NIT: Factus accepts one pending invoice per NIT at a time. */
    private const LOCK_SECONDS = 90;

    public function __construct(private BillPayloadBuilder $builder) {}

    /** Whether the current business has the optional "einvoicing" module on (it fails closed). */
    public function enabled(): bool
    {
        return app(TenantManager::class)->get()?->hasFeature('einvoicing') ?? false;
    }

    /**
     * @throws EinvoicingException when the sale cannot be invoiced yet; the message is shown to the business
     */
    public function issueBill(Sale $sale): ElectronicDocument
    {
        if (! $this->enabled()) {
            throw new EinvoicingException('El negocio no tiene activa la facturación electrónica.');
        }

        $account = EinvoicingAccount::query()->first();
        if ($account === null || ! $account->hasCredentials()) {
            throw new EinvoicingException('La facturación electrónica del negocio todavía no está configurada. Escríbenos para terminarla.');
        }

        $rangeId = $sale->branch?->einvoice_numbering_range_id;
        if ($rangeId === null) {
            throw new EinvoicingException('La sede de esta venta no tiene un rango de numeración de facturas asignado.');
        }

        $existing = ElectronicDocument::query()->where('sale_id', $sale->id)->where('kind', ElectronicDocument::KIND_BILL)->latest('id')->first();
        if ($existing?->isValidated()) {
            return $existing;
        }
        if ($existing?->status === ElectronicDocument::STATUS_SENDING && $existing->updated_at->gt(now()->subSeconds(self::LOCK_SECONDS))) {
            throw new EinvoicingException('Esta factura ya se está enviando. Espera un momento y revisa su estado.');
        }

        $lock = Cache::lock('einvoicing:'.$account->tenant_id, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new EinvoicingException('Hay otra factura en proceso. Inténtalo de nuevo en unos segundos.');
        }

        try {
            return $this->send($sale, $account, (int) $rangeId, $existing);
        } finally {
            $lock->release();
        }
    }

    private function send(Sale $sale, EinvoicingAccount $account, int $rangeId, ?ElectronicDocument $previous): ElectronicDocument
    {
        $reuse = $previous?->status === ElectronicDocument::STATUS_QUEUED || $previous?->status === ElectronicDocument::STATUS_SENDING;
        $reference = $reuse ? $previous->reference_code : $this->newReference($sale);

        try {
            $built = $this->builder->build($sale, $account, $rangeId, $reference);
        } catch (EinvoicingException $e) {
            return $this->refused($previous, $sale, $account, $reference, $rangeId, $e->getMessage());
        }

        $document = $reuse ? $previous : new ElectronicDocument(['sale_id' => $sale->id, 'kind' => ElectronicDocument::KIND_BILL, 'reference_code' => $reference]);
        $document->fill(['status' => ElectronicDocument::STATUS_SENDING, 'environment' => $account->environment, 'numbering_range_id' => $rangeId, 'total' => $built['total']]);
        $document->attempts = (int) $document->attempts + 1;
        $document->last_error = null;
        $document->next_attempt_at = null;
        $document->save();

        try {
            $client = new FactusClient($account);
            $response = $client->validateBill($built['payload']);

            if ($response->status() === 409) {
                return $this->settlePending($document, $client);
            }

            if ($response->successful() && filled($response->json('data.number'))) {
                if ($response->json('data.is_validated') === false) {
                    return $this->reject($document, $client, 'La DIAN no validó la factura.', (array) $response->json('data.errors', []));
                }

                return $this->validated($document, (array) $response->json('data'));
            }

            if ($response->status() === 422 || $response->status() === 400) {
                $details = (array) ($response->json('data.errors') ?? $response->json('errors') ?? []);

                return $this->reject($document, $client, (string) ($response->json('message') ?: 'Factus rechazó la factura.'), $details);
            }

            return $this->postponed($document, $response->status() === 429 || $response->serverError()
                ? 'Factus no pudo atender la solicitud. Inténtalo de nuevo en unos minutos.'
                : 'Factus respondió algo inesperado ('.$response->status().'). Inténtalo de nuevo o avísanos si se repite.');
        } catch (EinvoicingException $e) {
            return $this->postponed($document, $e->getMessage());
        }
    }

    /**
     * Factus said another invoice is pending on the NIT. If the pending one is ours (an answer was lost), take its
     * result; if it is someone else's, wait.
     */
    private function settlePending(ElectronicDocument $document, FactusClient $client): ElectronicDocument
    {
        $ours = $client->findBillByReference($document->reference_code);

        if ($ours !== null && filled($ours['number'] ?? null)) {
            $full = $client->bill((string) $ours['number']);
            if ($full->successful() && $full->json('data.is_validated') === true) {
                return $this->validated($document, (array) $full->json('data'));
            }
        }

        return $this->postponed($document, 'La DIAN todavía tiene una factura de este negocio por confirmar. Inténtalo de nuevo en unos minutos.');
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
            $client->deleteBill($document->reference_code);
        } catch (EinvoicingException $e) {
            Log::warning('Could not remove a rejected invoice from Factus', ['reference' => $document->reference_code, 'message' => $e->getMessage()]);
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

    /** The sale cannot become an invoice as it is: nothing is sent, the reason is kept for the business to fix. */
    private function refused(?ElectronicDocument $previous, Sale $sale, EinvoicingAccount $account, string $reference, int $rangeId, string $message): ElectronicDocument
    {
        $document = ($previous !== null && $previous->status !== ElectronicDocument::STATUS_VALIDATED)
            ? $previous
            : new ElectronicDocument(['sale_id' => $sale->id, 'kind' => ElectronicDocument::KIND_BILL, 'reference_code' => $reference]);

        $document->fill(['environment' => $account->environment, 'numbering_range_id' => $rangeId, 'total' => $sale->total]);
        $document->forceFill([
            'status' => ElectronicDocument::STATUS_REJECTED,
            'last_error' => ['message' => $message, 'details' => []],
            'next_attempt_at' => null,
        ])->save();

        return $document;
    }

    /** One reference per try after a rejection: Factus keeps no trace of a deleted one, but never reuses it blindly. */
    private function newReference(Sale $sale): string
    {
        $tries = ElectronicDocument::query()->where('sale_id', $sale->id)->where('kind', ElectronicDocument::KIND_BILL)->count();

        return sprintf('STK-%d-S%d-%d', $sale->tenant_id, $sale->id, $tries + 1);
    }
}

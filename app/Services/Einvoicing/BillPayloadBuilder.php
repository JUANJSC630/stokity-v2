<?php

namespace App\Services\Einvoicing;

use App\Enums\VatTreatment;
use App\Models\Client;
use App\Models\CreditSale;
use App\Models\EinvoicingAccount;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Support\DiscountSpread;
use App\Support\VatMath;

/**
 * Turns a completed sale into the body of POST /v2/bills/validate.
 *
 * The invoice must add up to exactly what the customer paid (sales.total).
 * Factus has no invoice-level discount yet, so the sale's discount — taken
 * from the price with taxes, as the POS does — is spread over the lines in
 * proportion to their value with taxes and sent as each line's discount
 * before taxes. The cents that rounding leaves go in cash_rounding_amount,
 * which Factus accepts up to ±500. Every amount is handled in whole cents.
 *
 * When the prices of the sale carried their IVA, the price of an item on the invoice is the base of one unit (the
 * price without its IVA, rounded to the cent), so an invoice and the credit notes of its units always say the same
 * price; what that rounding leaves goes in cash_rounding_amount too.
 */
class BillPayloadBuilder
{
    /** IVA rates the module accepts; anything else is refused instead of guessed. */
    public const VAT_RATES = [0, 5, 19];

    public const FINAL_CONSUMER_ID = '222222222222';

    private const MAX_CASH_ROUNDING_CENTS = 50000;

    /** What the total of a credit may differ from its products with IVA: the cents the taxes of each line round by, not a discount. */
    private const CREDIT_TOTAL_TOLERANCE_CENTS = 100;

    /**
     * @param  array<string, mixed>|null  $customer  who the invoice goes to when it is not the client of the sale (see customer())
     * @return array{payload: array<string, mixed>, total: string}
     *
     * @throws EinvoicingException
     */
    public function build(Sale $sale, EinvoicingAccount $account, int $numberingRangeId, string $referenceCode, ?array $customer = null): array
    {
        if ($sale->wholesale_sale_id !== null) {
            throw new EinvoicingException('Las ventas mayoristas todavía no se facturan electrónicamente.');
        }
        $credit = $this->creditOf($sale);
        if (! in_array($sale->status, $credit === null ? ['completed'] : ['completed', 'credit_pending'], true)) {
            throw new EinvoicingException('Solo se facturan ventas completadas.');
        }

        $sale->loadMissing(['saleProducts.product' => fn ($query) => $query->withTrashed(), 'client']);
        if ($sale->saleProducts->isEmpty()) {
            throw new EinvoicingException('La venta no tiene productos.');
        }

        $totalCents = self::cents($sale->total);
        $lines = $sale->saleProducts->map(fn (SaleProduct $line) => $this->line($line, $account, includesVat: (bool) $sale->prices_include_vat))->values()->all();
        $lines = $this->spreadDiscount($lines, $totalCents);

        $invoiceCents = array_sum(array_column($lines, 'total_cents'));
        $roundingCents = $totalCents - $invoiceCents;
        if (abs($roundingCents) > self::MAX_CASH_ROUNDING_CENTS) {
            throw new EinvoicingException('Los totales de la venta no cuadran con los de la factura. Revisa los precios y el descuento.');
        }
        // A credit sale has no discount: if its total is not what its products add up to, with their IVA, the
        // difference would go out as a discount nobody gave.
        if ($credit !== null && abs($totalCents - array_sum(array_column($lines, 'gross_cents'))) > self::CREDIT_TOTAL_TOLERANCE_CENTS) {
            throw new EinvoicingException('El total de este crédito no es el de sus productos con IVA: no se puede facturar sin inventar un descuento. Revisa el crédito.');
        }

        $payload = [
            'reference_code' => $referenceCode,
            'document' => '01',
            'numbering_range_id' => $numberingRangeId,
            'operation_type' => '10',
            'observation' => $credit === null ? "Venta {$sale->code}" : "Venta a crédito {$sale->code}",
            'payment_details' => [self::paymentDetail($sale, $credit, $totalCents)],
            'cash_rounding_amount' => self::money($roundingCents),
            'customer' => self::withAddress(self::customer($sale->client, $customer), $sale),
            'items' => array_map(fn (array $line) => $line['item'], $lines),
        ];
        if ($establishment = self::establishment($sale)) {
            $payload['establishment'] = $establishment;
        }
        $payload['send_email'] = isset($payload['customer']['email']);

        return ['payload' => $payload, 'total' => self::money($totalCents)];
    }

    /**
     * The body of POST /v2/credit-notes/validate for units that go back: a partial return (concept 1) or the
     * annulment of what is left of the invoice (concept 2). The note carries the same unit prices as the lines of the invoice it corrects, with the same IVA and discount
     * logic as the invoice, and adds up to what the customer gets back, $targetCents, exactly like the invoice
     * adds up to what was paid.
     *
     * @param  array<int, int>  $units  product_id => units credited
     * @param  array<string, mixed>|null  $customer  the customer the invoice was issued to, so the note names the same one
     * @return array{payload: array<string, mixed>, total: string}
     *
     * @throws EinvoicingException
     */
    public function buildCreditNote(Sale $sale, EinvoicingAccount $account, int $numberingRangeId, string $referenceCode, string $billNumber, int $concept, array $units, int $targetCents, string $observation, ?array $customer = null): array
    {
        $sale->loadMissing(['saleProducts.product' => fn ($query) => $query->withTrashed(), 'client']);

        $lines = $sale->saleProducts
            ->filter(fn (SaleProduct $line) => ($units[$line->product_id] ?? 0) > 0)
            ->map(fn (SaleProduct $line) => $this->line($line, $account, (int) $units[$line->product_id], (bool) $sale->prices_include_vat))
            ->values()->all();
        if ($lines === [] || $targetCents <= 0) {
            throw new EinvoicingException('No hay nada que acreditar en esta nota crédito.');
        }

        $lines = $this->spreadDiscount($lines, $targetCents);
        $roundingCents = $targetCents - array_sum(array_column($lines, 'total_cents'));
        if (abs($roundingCents) > self::MAX_CASH_ROUNDING_CENTS) {
            throw new EinvoicingException('Los totales de la devolución no cuadran con los de la nota crédito. Revisa los precios y el descuento.');
        }

        return [
            'payload' => [
                'reference_code' => $referenceCode,
                'correction_concept_code' => (string) $concept,
                'customization_id' => '20',
                'bill_number' => $billNumber,
                'numbering_range_id' => $numberingRangeId,
                'observation' => $observation,
                'payment_details' => [self::paymentDetail($sale, $this->creditOf($sale), $targetCents)],
                'cash_rounding_amount' => self::money($roundingCents),
                'customer' => self::withAddress(self::customer($sale->client, $customer), $sale),
                'items' => array_map(fn (array $line) => $line['item'], $lines),
            ],
            'total' => self::money($targetCents),
        ];
    }

    /**
     * The credit behind a sale, when it is one the module can invoice: a credit whose goods were delivered at once
     * (installments or due date). Layaways and holds are sold when they are completed and stay out for now.
     *
     * @throws EinvoicingException
     */
    private function creditOf(Sale $sale): ?CreditSale
    {
        if ($sale->credit_sale_id === null) {
            return null;
        }

        $credit = CreditSale::query()->find($sale->credit_sale_id);
        if ($credit === null || ! in_array($credit->type, [CreditSale::TYPE_INSTALLMENTS, CreditSale::TYPE_DUE_DATE], true)) {
            throw new EinvoicingException('Los apartados y retenciones todavía no se facturan electrónicamente.');
        }
        if ($credit->status === CreditSale::STATUS_CANCELLED) {
            throw new EinvoicingException('Este crédito está cancelado: no se factura.');
        }
        if ($credit->due_date === null) {
            throw new EinvoicingException('El crédito no tiene fecha de vencimiento: ponla antes de facturar.');
        }

        return $credit;
    }

    /**
     * How the document is paid: in cash on the spot, or on credit with the date it is due.
     *
     * @return array<string, string>
     */
    private static function paymentDetail(Sale $sale, ?CreditSale $credit, int $amountCents): array
    {
        $detail = [
            'payment_form' => $credit === null ? '1' : '2',
            'payment_method_code' => self::paymentMethodCode((string) $sale->payment_method),
            'amount' => self::money($amountCents),
        ];

        if ($credit !== null) {
            $detail['due_date'] = $credit->due_date->format('Y-m-d');
        }

        return $detail;
    }

    /**
     * @return array{item: array<string, mixed>, residual_cents: int, base_cents: int, rate: int|null, gross_cents: int, total_cents: int}
     */
    /** What a line at 0 % was when it was sold; for an older line, what the product or the business says now. */
    private function treatmentOf(SaleProduct $line, EinvoicingAccount $account): VatTreatment
    {
        return VatTreatment::tryFrom((string) ($line->vat_treatment ?? data_get($line->product, 'vat_treatment') ?? $account->zero_rate_vat)) ?? VatTreatment::Excluded;
    }

    private function line(SaleProduct $line, EinvoicingAccount $account, ?int $units = null, bool $includesVat = false): array
    {
        $product = $line->product;
        if ($line->tax_rate === null) {
            throw new EinvoicingException("«{$product?->name}» no tiene guardada la tarifa de IVA de la venta: la venta es anterior a la facturación electrónica.");
        }

        $rate = (float) $line->tax_rate;
        if (! $account->is_vat_responsible && $rate > 0) {
            throw new EinvoicingException("«{$product?->name}» cobra IVA, pero el negocio está configurado como no responsable de IVA.");
        }
        if (! in_array($rate, array_map('floatval', self::VAT_RATES), true)) {
            throw new EinvoicingException("La tarifa de IVA {$rate} % de «{$product?->name}» no es válida para la factura (solo 0, 5 o 19 %).");
        }

        $quantity = $units ?? (int) $line->quantity;
        $residualCents = 0;
        if ($includesVat) {
            // The unit price is the one of the line of the invoice: the base of the whole line the sale says, rounded up
            // to the cent. A credit note for some of its units keeps that price, and what the rounding adds goes out
            // as a discount of its line, so every line is worth its base to the cent.
            $soldUnits = max(1, (int) $line->quantity);
            $soldBaseCents = VatMath::split(self::cents($line->price) * $soldUnits, $rate)['base_cents'];
            $unitCents = (int) ceil($soldBaseCents / $soldUnits);
            $wantedBaseCents = VatMath::split(self::cents($line->price) * $quantity, $rate)['base_cents'];
            $residualCents = max(0, $unitCents * $quantity - $wantedBaseCents);
            $baseCents = $unitCents * $quantity - $residualCents;
        } else {
            $unitCents = self::cents($line->price);
            $baseCents = $unitCents * $quantity;
        }
        // Excluded: outside the tax, no IVA element at all. Exempt and taxed carry IVA, the exempt one at 0 %.
        $excluded = ! $account->is_vat_responsible || ($rate === 0.0 && $this->treatmentOf($line, $account) === VatTreatment::Excluded);
        $rateOrNull = $excluded ? null : (int) $rate;
        $grossCents = $baseCents + DiscountSpread::taxCents($baseCents, $rateOrNull);

        $item = [
            'code_reference' => mb_substr((string) ($product?->code ?: $line->product_id), 0, 50),
            'name' => mb_substr((string) ($product?->name ?? 'Producto'), 0, 250),
            'quantity' => number_format($quantity, 2, '.', ''),
            'discount_rate' => '0.00',
            'price' => self::money($unitCents),
            'unit_measure_code' => '94',
            'standard_code' => '999',
            'taxes' => $rateOrNull === null
                ? [['is_excluded' => true]]
                : [['code' => '01', 'rate' => number_format($rateOrNull, 2, '.', '')]],
        ];
        if ($residualCents > 0) {
            $item['discount_amount'] = self::money($residualCents);
            unset($item['discount_rate']);
        }

        return [
            'item' => $item,
            'residual_cents' => $residualCents,
            'base_cents' => $baseCents,
            'rate' => $rateOrNull,
            'gross_cents' => $grossCents,
            'total_cents' => $grossCents,
        ];
    }

    /**
     * @param  list<array{item: array<string, mixed>, residual_cents: int, base_cents: int, rate: int|null, gross_cents: int, total_cents: int}>  $lines
     * @return list<array{item: array<string, mixed>, residual_cents: int, base_cents: int, rate: int|null, gross_cents: int, total_cents: int}>
     */
    private function spreadDiscount(array $lines, int $totalCents): array
    {
        $grossCents = array_sum(array_column($lines, 'gross_cents'));
        $discountCents = $grossCents - $totalCents;
        if ($discountCents <= 0 || $grossCents === 0) {
            return $lines;
        }

        foreach (DiscountSpread::over($lines, $totalCents) as $index => $share) {
            if ($share['discount_cents'] > 0) {
                $lines[$index]['item']['discount_amount'] = self::money($share['discount_cents'] + $lines[$index]['residual_cents']);
                unset($lines[$index]['item']['discount_rate']);
            }
            $lines[$index]['total_cents'] = $lines[$index]['base_cents'] - $share['discount_cents'] + $share['tax_cents'];
        }

        return $lines;
    }

    /**
     * @return array<string, string>
     */
    /**
     * Who the invoice goes to. The law asks of the buyer only a name, an identification and an e-mail: with nothing
     * given it is "consumidor final". $given is what was written when the invoice was asked for (identification_type,
     * identification, name, email); without it, the client of the sale. The address is never asked for: withAddress().
     *
     * @param  array<string, mixed>|null  $given
     * @return array<string, string>
     */
    private static function customer(?Client $client, ?array $given = null): array
    {
        if ($given !== null) {
            return self::fromGiven($given);
        }

        if ($client === null || self::isFinalConsumer($client)) {
            return self::finalConsumer(null);
        }

        $document = trim((string) $client->document);
        // A document written as a NIT with its check digit ("900123456-8") is a NIT even if nobody said so: a cédula
        // never carries one. Anything else without a type is taken for a cédula.
        $type = Nit::documentType($client->identification_type, $document);
        $legalOrganization = $client->legal_organization ?: ($type === '31' ? '1' : '2');

        $customer = self::identified($type, $document, $legalOrganization, (string) $client->name, $client->tribute_code ?: 'ZZ');

        foreach (['email' => $client->email, 'phone' => $client->phone] as $key => $value) {
            if (filled($value)) {
                $customer[$key] = (string) $value;
            }
        }

        return $customer + self::address($client->address, $client->municipality_code);
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, string>
     */
    private static function fromGiven(array $given): array
    {
        $email = filled($given['email'] ?? null) ? (string) $given['email'] : null;
        $document = trim((string) ($given['identification'] ?? ''));
        if ($document === '') {
            return self::finalConsumer($email);
        }

        $type = Nit::documentType($given['identification_type'] ?? null, $document);
        $legalOrganization = (string) ($given['legal_organization'] ?? '') ?: ($type === '31' ? '1' : '2');
        $customer = self::identified($type, $document, $legalOrganization, (string) ($given['name'] ?? ''), (string) ($given['tribute_code'] ?? '') ?: 'ZZ');
        if ($email !== null) {
            $customer['email'] = $email;
        }

        return $customer + self::address($given['address'] ?? null, $given['municipality_code'] ?? null);
    }

    /**
     * The DIAN wants to know where an identified buyer is (notice FAK08 on the invoice, CAK28 on the note), and nobody
     * has to give an address at the counter: without a complete one on file it is the branch that sold, address and
     * municipality together, never half of each.
     *
     * @param  array<string, string>  $customer
     * @return array<string, string>
     */
    private static function withAddress(array $customer, Sale $sale): array
    {
        return isset($customer['address']) || $customer['identification'] === self::FINAL_CONSUMER_ID
            ? $customer
            : $customer + self::address($sale->branch?->address, $sale->branch?->municipality_code);
    }

    /** @return array<string, string> nothing unless both are known: the DIAN warns about half an address */
    private static function address(?string $address, ?string $municipalityCode): array
    {
        return blank($address) || blank($municipalityCode)
            ? []
            : ['address' => mb_substr((string) $address, 0, 250), 'municipality_code' => (string) $municipalityCode, 'country_code' => 'CO'];
    }

    /** @return array<string, string> */
    private static function finalConsumer(?string $email): array
    {
        $customer = [
            'identification_document_code' => '13',
            'identification' => self::FINAL_CONSUMER_ID,
            'names' => 'Consumidor final',
            'legal_organization_code' => '2',
            'tribute_code' => 'ZZ',
        ];

        return $email === null ? $customer : $customer + ['email' => $email];
    }

    /** @return array<string, string> */
    private static function identified(string $type, string $document, string $legalOrganization, string $name, string $tributeCode): array
    {
        $customer = [
            'identification_document_code' => $type,
            'legal_organization_code' => $legalOrganization,
            'tribute_code' => $tributeCode,
        ];

        if ($type === '31') {
            [$nit, $dv] = array_pad(explode('-', $document, 2), 2, null);
            $customer['identification'] = preg_replace('/\D/', '', $nit) ?? '';
            if ($dv !== null && preg_match('/^\d$/', trim($dv)) === 1) {
                $customer['dv'] = trim($dv);
            }
        } else {
            $customer['identification'] = preg_replace('/[^0-9A-Za-z]/', '', $document) ?? '';
        }

        $customer[$legalOrganization === '1' ? 'company' : 'names'] = $name;

        return $customer;
    }

    public static function isFinalConsumer(Client $client): bool
    {
        return trim((string) $client->document, ' 0') === '' || mb_strtolower(trim($client->name)) === 'consumidor final';
    }

    /**
     * The branch that sold, as the establishment that issues the invoice (its name, address, phone, e-mail and
     * municipality). Only when the branch has an address and a municipality, which Factus asks for when it is sent;
     * otherwise the invoice goes out with the establishment registered for the NIT.
     *
     * @return array<string, string>|null
     */
    private static function establishment(Sale $sale): ?array
    {
        $branch = $sale->branch;
        if ($branch === null || blank($branch->address) || blank($branch->municipality_code)) {
            return null;
        }

        $phone = preg_replace('/\D/', '', (string) $branch->phone);

        return array_filter([
            'name' => mb_substr((string) $branch->name, 0, 100),
            'address' => mb_substr((string) $branch->address, 0, 250),
            'phone_number' => $phone === '' ? null : mb_substr($phone, 0, 15),
            'email' => filled($branch->email) ? (string) $branch->email : null,
            'municipality_code' => (string) $branch->municipality_code,
        ], fn ($value) => $value !== null && $value !== '');
    }

    /** DIAN payment method codes (Factus reference tables). */
    public static function paymentMethodCode(string $code): string
    {
        return match ($code) {
            'cash', 'efectivo' => '10',
            'credit_card', 'tarjeta_credito' => '48',
            'debit_card', 'tarjeta_debito' => '49',
            'bank_transfer', 'transfer', 'transferencia', 'nequi', 'daviplata', 'pse', 'bancolombia' => '47',
            // On credit nothing is paid yet: "instrument not defined" (DIAN code 1).
            'credito' => '1',
            default => 'ZZZ',
        };
    }

    private static function cents(string|int|float|null $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private static function money(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);

        return $sign.intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}

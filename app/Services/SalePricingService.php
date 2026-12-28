<?php

namespace App\Services;

use App\Models\BusinessSetting;
use App\Models\Client;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\User;
use App\Support\DiscountCap;
use App\Support\DiscountSpread;
use App\Support\PaymentMethodGroup;
use App\Support\PriceLimit;
use App\Support\VatMath;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Server-side source of truth for what a sale line costs.
 *
 * The browser sends price, subtotal and net, but none of them can be trusted:
 * a seller could post `price: 1`. Lines are priced from the catalog; only
 * variable-price services may take a price from the request, and only for
 * users holding `pos.sell_variable_price`.
 *
 * A business prices its catalog with the IVA included or on top of it (business_settings.prices_include_vat). The
 * choice is read once per request, here, and every figure that follows from it (a line's stored subtotal, net, tax,
 * total) is worked out by this class. Included: the price is what the customer pays, the base and the IVA come out of
 * it and a line's stored subtotal is its base. On top: the IVA is added to the price and the stored subtotal is the
 * price times the units.
 */
class SalePricingService
{
    private const PRICE_TOLERANCE = 0.01;

    /** Whether the business prices its catalog with the IVA included; the one place that reads the setting. */
    public function pricesIncludeVat(): bool
    {
        return (bool) BusinessSetting::getSettings()->prices_include_vat;
    }

    /**
     * `list_price` is the catalog's list price when the line was sold with the product's promotion, null otherwise.
     *
     * @param  list<array{id: int|string, quantity: int|string, price: float|int|string}>  $lines
     * @param  array<int, float>  $acceptedPrices  product id => price already saved on the quote being edited
     * @param  string  $errorKeyTemplate  sprintf template of the error key, receives the line index
     * @param  bool|null  $includesVat  how the sale being priced was priced when it was saved (a quote keeps it); null follows the business
     * @return array{lines: list<array{id: int, quantity: int, price: float, subtotal: float, list_price: float|null}>, net: float, gross: float, errors: array<string, string>, prices_include_vat: bool}
     */
    public function priceLines(User $user, array $lines, array $acceptedPrices = [], string $errorKeyTemplate = 'products.%d.price', ?bool $includesVat = null): array
    {
        $includesVat ??= $this->pricesIncludeVat();
        $products = Product::query()->whereIn('id', collect($lines)->pluck('id'))->get()->keyBy('id');
        $priced = [];
        $errors = [];
        $net = 0.0;
        $gross = 0.0;

        foreach ($lines as $index => $line) {
            $product = $products->get((int) $line['id']);
            $quantity = (int) $line['quantity'];
            $errorKey = sprintf($errorKeyTemplate, $index);

            if (! $product) {
                $errors[$errorKey] = "Producto ID {$line['id']} no encontrado.";

                continue;
            }

            $price = $this->resolvePrice($user, $product, round((float) $line['price'], 2), $acceptedPrices[$product->id] ?? null, $error);

            if ($error !== null) {
                $errors[$errorKey] = $error;

                continue;
            }

            $lineTotal = round($price * $quantity, 2);
            $subtotal = $lineTotal;
            $lineGross = $this->withTax($lineTotal, (float) $product->tax);

            if ($includesVat) {
                $subtotal = VatMath::split(VatMath::cents($lineTotal), (float) $product->tax)['base_cents'] / 100;
                $lineGross = $lineTotal;
            }

            $net += $subtotal;
            $gross += $lineGross;
            $priced[] = [
                'id' => $product->id,
                'quantity' => $quantity,
                'price' => $price,
                'subtotal' => $subtotal,
                'list_price' => $this->listPriceIfDiscounted($product, $price),
            ];
        }

        return ['lines' => $priced, 'net' => round($net, 2), 'gross' => round($gross, 2), 'errors' => $errors, 'prices_include_vat' => $includesVat];
    }

    /**
     * Whether the discount may be given: the user must hold a discount permission, stay within his cap and leave
     * something to charge. Three discounts are not his to decide, so neither the permission nor the cap applies to
     * them: up to the wholesale rate of the client of the sale (a price list of the client, applied by itself), the
     * one a quote already carried while it is not worth more of the sale than when it was saved, and nothing else.
     * No discount, exempt or not, may leave the sale at $0.
     *
     * @param  array{lines: list<array{id: int, quantity: int, price: float, subtotal: float}>, net: float, gross: float, errors: array<string, string>, prices_include_vat?: bool}  $priced
     * @return array<string, string>
     */
    public function discountErrors(User $user, array $priced, string $type, float $value, ?Sale $existing = null, ?int $clientId = null): array
    {
        if ($type === 'none' || $value <= 0) {
            return [];
        }

        if ($type === 'percentage' && $value > 100) {
            return ['discount_value' => 'El descuento no puede ser mayor al 100%.'];
        }

        $cap = DiscountCap::percentFor($user);
        $exempt = null;
        $isExempt = function () use (&$exempt, $type, $value, $clientId, $existing, $priced): bool {
            return $exempt ??= $this->isWholesaleRate($type, $value, $clientId) || $this->isSavedQuoteDiscount($existing, $type, $value, $priced['gross']);
        };

        if ($cap <= 0 && ! $isExempt()) {
            return ['discount_type' => 'No tienes permiso para aplicar descuentos.'];
        }

        if ($priced['errors'] !== [] || $priced['lines'] === []) {
            return [];
        }

        $gross = $priced['gross'];

        if ($type === 'fixed' && round($value, 2) > $gross) {
            return ['discount_value' => 'El descuento ($'.number_format($value, 0, ',', '.').') no puede ser mayor al total de la venta ($'.number_format($gross, 0, ',', '.').').'];
        }

        $allowedPesos = floor(round($gross * $cap / 100, 6));

        if (($type === 'fixed' ? round($value, 2) > $allowedPesos : round($value, 6) > $cap) && ! $isExempt()) {
            $limit = $type === 'fixed' ? ' ($'.number_format($allowedPesos, 0, ',', '.').' en esta venta)' : '';

            return ['discount_value' => 'Tu rol permite descuentos de hasta '.DiscountCap::display($cap).$limit.'. Para uno mayor, pide que haga la venta alguien con un tope más alto.'];
        }

        if ($this->totals($priced['lines'], $type, $value, $priced['prices_include_vat'] ?? false)['total'] <= 0) {
            return ['discount_value' => 'El descuento deja la venta en $0. Baja el descuento: una venta con descuento siempre debe cobrar algo.'];
        }

        return [];
    }

    private function withTax(float $amount, float $taxPercent): float
    {
        return $amount * (1 + $taxPercent / 100);
    }

    /**
     * The quote keeps the discount it was saved with only while the sale takes off no more than it did when it was
     * saved: a percentage while the sale is not worth more, a fixed amount while it is not worth less.
     */
    private function isSavedQuoteDiscount(?Sale $existing, string $type, float $value, float $gross): bool
    {
        if (! $existing || $existing->discount_type !== $type || round((float) $existing->discount_value, 2) !== round($value, 2)) {
            return false;
        }

        /** @var Collection<int, SaleProduct> $saved */
        $saved = $existing->saleProducts()->with('product')->get();
        $savedGross = round($saved->sum(fn (SaleProduct $line): float => $existing->prices_include_vat
            ? round((float) $line->price * (int) $line->quantity, 2)
            : $this->withTax((float) $line->subtotal, (float) ($line->product->tax ?? 0))), 2);

        return $saved->isNotEmpty() && ($type === 'percentage' ? round($gross, 2) <= $savedGross : round($gross, 2) >= $savedGross);
    }

    /**
     * The rate of a wholesale client is a price list: any percentage up to it is not an act of the seller.
     */
    private function isWholesaleRate(string $type, float $value, ?int $clientId): bool
    {
        if ($type !== 'percentage' || $clientId === null) {
            return false;
        }

        $client = Client::query()->find($clientId);

        return $client !== null
            && $client->is_wholesale
            && (float) $client->wholesale_discount_pct > 0
            && round($value, 6) <= (float) $client->wholesale_discount_pct;
    }

    /**
     * What the customer handed over and the change, checked against the total worked out here. Only cash can be more
     * than the total; any other method is charged for exactly what the sale is worth.
     *
     * @return array{amount_paid: float, change_amount: float}
     *
     * @throws ValidationException
     */
    public function settlePayment(string $paymentMethod, float $amountPaid, float $total): array
    {
        if (! in_array($paymentMethod, PaymentMethodGroup::CASH_CODES, true)) {
            return ['amount_paid' => $total, 'change_amount' => 0.0];
        }

        $amountPaid = round($amountPaid, 2);
        $total = round($total, 2);

        if ($amountPaid < $total) {
            $this->throwIfAny(['amount_paid' => 'El monto recibido ($'.number_format($amountPaid, 0, ',', '.').') es menor que el total de la venta ($'.number_format($total, 0, ',', '.').').']);
        }

        return ['amount_paid' => $amountPaid, 'change_amount' => round($amountPaid - $total, 2)];
    }

    /**
     * What the sale adds up to: net − discount_amount + tax = total, always. A discount comes off before the IVA, so
     * it lowers the IVA too, and leaves the total in whole pesos; a sale without one is not rounded. With the IVA
     * included the lines are worth what they cost, the net is their base and the IVA is what is left of the total.
     *
     * @param  list<array{id: int, quantity: int, price: float, subtotal: float}>  $pricedLines
     * @param  bool|null  $includesVat  how the lines were priced (see priceLines()); null follows the business
     * @return array{net: float, tax: float, discount_amount: float, total: float, prices_include_vat: bool}
     */
    public function totals(array $pricedLines, string $discountType, float $discountValue, ?bool $includesVat = null): array
    {
        $includesVat ??= $this->pricesIncludeVat();
        $taxRates = Product::query()->whereIn('id', collect($pricedLines)->pluck('id'))->pluck('tax', 'id');

        if ($includesVat) {
            return $this->totalsWithVatIncluded($pricedLines, $taxRates->all(), $discountType, $discountValue);
        }

        $net = round((float) collect($pricedLines)->sum('subtotal'), 2);
        $tax = (float) collect($pricedLines)->sum(fn ($line) => $line['subtotal'] * (($taxRates[$line['id']] ?? 0) / 100));
        $gross = $net + $tax;
        $discount = $this->discountOn($gross, $discountType, $discountValue);

        if ($discount <= 0) {
            return ['net' => $net, 'tax' => $tax, 'discount_amount' => 0.0, 'total' => $gross, 'prices_include_vat' => false];
        }

        $total = $this->wholePesos($gross, $discount);

        $lines = array_map(function (array $line) use ($taxRates): array {
            $rate = (float) ($taxRates[$line['id']] ?? 0);
            $baseCents = (int) round($line['subtotal'] * 100);

            return ['base_cents' => $baseCents, 'rate' => $rate, 'gross_cents' => $baseCents + DiscountSpread::taxCents($baseCents, $rate)];
        }, $pricedLines);
        $taxCents = array_sum(array_column(DiscountSpread::over($lines, (int) round($total * 100)), 'tax_cents'));

        return [
            'net' => $net,
            'tax' => $taxCents / 100,
            'discount_amount' => round($net + $taxCents / 100 - $total, 2),
            'total' => $total,
            'prices_include_vat' => false,
        ];
    }

    /**
     * @param  list<array{id: int, quantity: int, price: float, subtotal: float}>  $pricedLines
     * @param  array<int|string, mixed>  $taxRates  product id => IVA rate
     * @return array{net: float, tax: float, discount_amount: float, total: float, prices_include_vat: bool}
     */
    private function totalsWithVatIncluded(array $pricedLines, array $taxRates, string $discountType, float $discountValue): array
    {
        $lines = array_map(function (array $line) use ($taxRates): array {
            $rate = (float) ($taxRates[$line['id']] ?? 0);
            $grossCents = VatMath::cents(round($line['price'] * $line['quantity'], 2));

            return ['base_cents' => VatMath::split($grossCents, $rate)['base_cents'], 'rate' => $rate, 'gross_cents' => $grossCents, 'included' => true];
        }, $pricedLines);
        $netCents = array_sum(array_column($lines, 'base_cents'));
        $gross = array_sum(array_column($lines, 'gross_cents')) / 100.0;
        $discount = $this->discountOn($gross, $discountType, $discountValue);
        $total = $discount <= 0 ? $gross : $this->wholePesos($gross, $discount);
        $taxCents = array_sum(array_column(DiscountSpread::over($lines, (int) round($total * 100)), 'tax_cents'));

        return [
            'net' => $netCents / 100.0,
            'tax' => $taxCents / 100.0,
            'discount_amount' => $discount <= 0 ? 0.0 : round(($netCents + $taxCents) / 100 - $total, 2),
            'total' => $total,
            'prices_include_vat' => true,
        ];
    }

    private function discountOn(float $gross, string $type, float $value): float
    {
        return match ($type) {
            'percentage' => round($gross * ($value / 100), 2),
            'fixed' => min($value, $gross),
            default => 0,
        };
    }

    /** What the sale charges once a discount is taken off: whole pesos, never more than it was worth. */
    private function wholePesos(float $gross, float $discount): float
    {
        $exact = max(0, round($gross - $discount, 2));

        return round($exact) > $gross ? floor($exact) : round($exact);
    }

    /**
     * A sale (price plus tax) must fit the decimal(10,2) total of the sales table.
     *
     * @param  array{gross: float}  $priced
     * @return array<string, string>
     */
    public function totalLimitErrors(array $priced): array
    {
        return $priced['gross'] > PriceLimit::MAX
            ? ['products' => PriceLimit::message('El total de la venta').' Divide la venta en dos.']
            : [];
    }

    /**
     * @param  array<string, string>  $errors
     *
     * @throws ValidationException
     */
    public function throwIfAny(array $errors): void
    {
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function listPriceIfDiscounted(Product $product, float $price): ?float
    {
        if ($product->activeDiscountPercent() <= 0 || abs($price - $product->effectivePrice()) >= self::PRICE_TOLERANCE) {
            return null;
        }

        return round((float) $product->sale_price, 2);
    }

    private function resolvePrice(User $user, Product $product, float $requested, ?float $acceptedPrice, ?string &$error): float
    {
        $error = null;

        if ($product->isService() && $product->variable_price) {
            if (! $user->can('pos.sell_variable_price')) {
                $error = "No tienes permiso para fijar el precio de {$product->name}.";
            }

            return $requested;
        }

        $catalogPrice = $product->effectivePrice();

        $isAccepted = $acceptedPrice !== null && abs($requested - $acceptedPrice) < self::PRICE_TOLERANCE;

        if (round((float) $product->sale_price, 2) <= 0 && ! $isAccepted) {
            $error = "{$product->name} no tiene precio de venta, así que no se puede cobrar. Asígnale un precio en el catálogo.";

            return $requested;
        }

        if (abs($requested - $catalogPrice) < self::PRICE_TOLERANCE) {
            return $catalogPrice;
        }

        if ($isAccepted) {
            return round((float) $acceptedPrice, 2);
        }

        $error = "El precio de {$product->name} es ".number_format($catalogPrice, 0, ',', '.').'. Actualiza el carrito.';

        return $requested;
    }
}

<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Support\PaymentMethodGroup;
use Illuminate\Validation\ValidationException;

/**
 * Server-side source of truth for what a sale line costs.
 *
 * The browser sends price, subtotal and net, but none of them can be trusted:
 * a seller could post `price: 1`. Lines are priced from the catalog; only
 * variable-price services may take a price from the request, and only for
 * users holding `pos.sell_variable_price`.
 */
class SalePricingService
{
    private const PRICE_TOLERANCE = 0.01;

    /**
     * `list_price` is the catalog's list price when the line was sold with the product's promotion, null otherwise.
     *
     * @param  list<array{id: int|string, quantity: int|string, price: float|int|string}>  $lines
     * @param  array<int, float>  $acceptedPrices  product id => price already saved on the quote being edited
     * @param  string  $errorKeyTemplate  sprintf template of the error key, receives the line index
     * @return array{lines: list<array{id: int, quantity: int, price: float, subtotal: float, list_price: float|null}>, net: float, errors: array<string, string>}
     */
    public function priceLines(User $user, array $lines, array $acceptedPrices = [], string $errorKeyTemplate = 'products.%d.price'): array
    {
        $products = Product::query()->whereIn('id', collect($lines)->pluck('id'))->get()->keyBy('id');
        $priced = [];
        $errors = [];
        $net = 0.0;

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

            $subtotal = round($price * $quantity, 2);
            $net += $subtotal;
            $priced[] = [
                'id' => $product->id,
                'quantity' => $quantity,
                'price' => $price,
                'subtotal' => $subtotal,
                'list_price' => $this->listPriceIfDiscounted($product, $price),
            ];
        }

        return ['lines' => $priced, 'net' => round($net, 2), 'errors' => $errors];
    }

    /**
     * @return array<string, string>
     */
    public function discountErrors(User $user, string $type, float $value, ?Sale $existing = null): array
    {
        if ($type === 'none' || $value <= 0) {
            return [];
        }

        $errors = [];

        if ($type === 'percentage' && $value > 100) {
            $errors['discount_value'] = 'El descuento no puede ser mayor al 100%.';
        }

        $isUnchangedQuoteDiscount = $existing
            && $existing->discount_type === $type
            && round((float) $existing->discount_value, 2) === round($value, 2);

        if (! $isUnchangedQuoteDiscount && ! $user->can('pos.apply_discount')) {
            $errors['discount_type'] = 'No tienes permiso para aplicar descuentos.';
        }

        return $errors;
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
     * @param  list<array{id: int, quantity: int, price: float, subtotal: float}>  $pricedLines
     */
    public function totalTax(array $pricedLines): float
    {
        $taxRates = Product::query()->whereIn('id', collect($pricedLines)->pluck('id'))->pluck('tax', 'id');

        return (float) collect($pricedLines)->sum(fn ($line) => $line['subtotal'] * (($taxRates[$line['id']] ?? 0) / 100));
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

        if (abs($requested - $catalogPrice) < self::PRICE_TOLERANCE) {
            return $catalogPrice;
        }

        if ($acceptedPrice !== null && abs($requested - $acceptedPrice) < self::PRICE_TOLERANCE) {
            return round($acceptedPrice, 2);
        }

        $error = "El precio de {$product->name} es ".number_format($catalogPrice, 0, ',', '.').'. Actualiza el carrito.';

        return $requested;
    }
}

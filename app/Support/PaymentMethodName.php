<?php

namespace App\Support;

use App\Models\PaymentMethod;

/** How to write a payment method: the name the business gave it, never its internal code ("bank_transfer"). */
final class PaymentMethodName
{
    public static function of(?string $code): string
    {
        $code = trim((string) $code);
        if ($code === '') {
            return '';
        }

        $name = PaymentMethod::withTrashed()->where('code', $code)->value('name');
        if (is_string($name) && $name !== '') {
            return $name;
        }

        return match (strtolower($code)) {
            'cash', 'efectivo' => 'Efectivo',
            'nequi' => 'Nequi',
            'daviplata' => 'DaviPlata',
            'card', 'credit_card' => 'Tarjeta de crédito',
            'debit_card' => 'Tarjeta débito',
            'bank_transfer', 'transfer', 'transferencia' => 'Transferencia',
            default => ucfirst(str_replace('_', ' ', $code)),
        };
    }
}

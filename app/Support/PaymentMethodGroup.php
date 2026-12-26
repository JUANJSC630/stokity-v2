<?php

namespace App\Support;

/**
 * Groups the payment method codes a business can configure into the four
 * families every cash report speaks in: cash, card, transfer and everything else.
 */
class PaymentMethodGroup
{
    public const CASH = 'cash';

    public const CARD = 'card';

    public const TRANSFER = 'transfer';

    public const OTHER = 'other';

    /** @var list<string> */
    public const CASH_CODES = ['cash', 'efectivo'];

    /** @var list<string> */
    public const CARD_CODES = ['credit_card', 'debit_card', 'tarjeta_credito', 'tarjeta_debito'];

    /** @var list<string> */
    public const TRANSFER_CODES = ['nequi', 'daviplata', 'addi', 'transfer', 'transferencia', 'bank_transfer', 'pse', 'bancolombia'];

    /** @var array<string, string> */
    public const LABELS = [self::CASH => 'efectivo', self::CARD => 'tarjeta', self::TRANSFER => 'transf.', self::OTHER => 'otros'];

    /**
     * @return 'cash'|'card'|'transfer'|'other'
     */
    public static function of(string $code): string
    {
        $code = self::normalize($code);

        return match (true) {
            in_array($code, self::CASH_CODES, true) => self::CASH,
            in_array($code, self::CARD_CODES, true) => self::CARD,
            in_array($code, self::TRANSFER_CODES, true) => self::TRANSFER,
            default => self::OTHER,
        };
    }

    public static function isCash(string $code): bool
    {
        return self::of($code) === self::CASH;
    }

    /**
     * How a code is compared with the lists: codes saved before they were normalized may carry capitals or spaces.
     */
    public static function normalize(string $code): string
    {
        return mb_strtolower(trim($code));
    }

    /**
     * How a code is stored: lowercase, with underscores instead of spaces.
     */
    public static function normalizeCode(string $code): string
    {
        return (string) preg_replace('/\s+/', '_', self::normalize($code));
    }
}

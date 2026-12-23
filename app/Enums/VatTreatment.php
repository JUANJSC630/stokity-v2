<?php

namespace App\Enums;

/**
 * How a product is treated for IVA on an electronic invoice. A product with a rate above zero is always Taxed; one at
 * zero is either Exempt (taxed at 0 %, the seller keeps the right to deduct) or Excluded (outside the tax). A business
 * that is not responsible for IVA invoices everything as Excluded, whatever the product says.
 */
enum VatTreatment: string
{
    case Taxed = 'taxed';
    case Exempt = 'exempt';
    case Excluded = 'excluded';

    public function label(): string
    {
        return match ($this) {
            self::Taxed => 'Gravado',
            self::Exempt => 'Exento',
            self::Excluded => 'Excluido',
        };
    }

    /**
     * What can be chosen for a product or a business at 0 %.
     *
     * @return list<string>
     */
    public static function atZeroRate(): array
    {
        return [self::Exempt->value, self::Excluded->value];
    }
}

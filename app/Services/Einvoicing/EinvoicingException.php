<?php

namespace App\Services\Einvoicing;

use RuntimeException;

/**
 * A sale that cannot become an electronic document as it is, or a Factus
 * answer that is not a validation. The message is shown to the business.
 */
class EinvoicingException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details  DIAN rules or Factus validation errors, when there are any
     */
    public function __construct(string $message, public readonly array $details = [], public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}

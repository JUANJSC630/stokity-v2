<?php

namespace App\Services\Einvoicing;

/**
 * The NIT of a company or person in Colombia and its check digit (DV), calculated as the DIAN does.
 */
class Nit
{
    private const PRIMES = [3, 7, 13, 17, 19, 23, 29, 37, 41, 43, 47, 53, 59, 67, 71];

    public static function checkDigit(string $digits): int
    {
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $index => $digit) {
            $sum += (int) $digit * self::PRIMES[$index];
        }
        $rest = $sum % 11;

        return $rest > 1 ? 11 - $rest : $rest;
    }

    /**
     * Splits "900123456-8" (or "900.123.456-8", or just "900123456") into its digits and its check digit.
     *
     * @return array{digits: string, dv: string|null}|null null when it does not look like a NIT
     */
    public static function parse(string $document): ?array
    {
        if (preg_match('/^\s*([\d.]{6,14})(?:\s*-\s*(\d))?\s*$/', $document, $matches) !== 1) {
            return null;
        }

        $digits = str_replace('.', '', $matches[1]);
        if (strlen($digits) < 6 || strlen($digits) > 10) {
            return null;
        }

        return ['digits' => $digits, 'dv' => $matches[2] ?? null];
    }

    /** Whether a document is written as a NIT with its check digit ("900123456-8"): a cédula never carries one. */
    public static function looksLikeNit(string $document): bool
    {
        $parsed = self::parse($document);

        return $parsed !== null && $parsed['dv'] !== null;
    }

    /**
     * The DIAN code of the kind of document: the chosen one, except that a number with the check digit of a NIT is one
     * even when it was left as a cédula. Without a choice, one written as a NIT is a NIT and the rest are cédulas.
     */
    public static function documentType(?string $chosen, string $document): string
    {
        return match ((string) $chosen) {
            '' => self::looksLikeNit($document) ? '31' : '13',
            '13' => self::looksLikeNit($document) && self::hasValidCheckDigit($document) ? '31' : '13',
            default => (string) $chosen,
        };
    }

    /** Whether a document written with its check digit has the right one. A document without one passes. */
    public static function hasValidCheckDigit(string $document): bool
    {
        $parsed = self::parse($document);

        return $parsed === null || $parsed['dv'] === null || (int) $parsed['dv'] === self::checkDigit($parsed['digits']);
    }
}

<?php

namespace App\Services\Einvoicing;

use Illuminate\Support\Str;

/**
 * The municipalities of Colombia with their DANE code (DIVIPOLA, datos.gov.co): what the DIAN asks for in the
 * address of a customer. Factus v2 has no endpoint for them, so the list is kept with the app. It does not change
 * for a business; only a new municipality would, and the file is replaced as a whole.
 */
class Municipalities
{
    /** @var list<array{code: string, name: string, department: string}>|null */
    private static ?array $all = null;

    /**
     * @return list<array{code: string, name: string, department: string}>
     */
    public static function all(): array
    {
        if (self::$all === null) {
            /** @var list<array{0: string, 1: string, 2: string}> $rows */
            $rows = json_decode((string) file_get_contents(resource_path('data/dane-municipalities.json')), true, 512, JSON_THROW_ON_ERROR);
            self::$all = array_map(fn (array $row) => ['code' => $row[0], 'name' => $row[1], 'department' => $row[2]], $rows);
        }

        return self::$all;
    }

    public static function exists(string $code): bool
    {
        return self::find($code) !== null;
    }

    /**
     * @return array{code: string, name: string, department: string}|null
     */
    public static function find(string $code): ?array
    {
        foreach (self::all() as $municipality) {
            if ($municipality['code'] === $code) {
                return $municipality;
            }
        }

        return null;
    }

    /**
     * Municipalities whose name, department or code contain what was typed, ignoring case and accents, the ones
     * whose name starts with it first.
     *
     * @return list<array{code: string, name: string, department: string}>
     */
    public static function search(string $term, int $limit = 15): array
    {
        $needle = self::normalize($term);
        if ($needle === '') {
            return [];
        }

        $starts = [];
        $contains = [];
        foreach (self::all() as $municipality) {
            $name = self::normalize($municipality['name']);
            if (str_starts_with($name, $needle) || $municipality['code'] === $needle) {
                $starts[] = $municipality;
            } elseif (str_contains($name, $needle) || str_contains(self::normalize($municipality['department']), $needle)) {
                $contains[] = $municipality;
            }
        }

        return array_slice([...$starts, ...$contains], 0, $limit);
    }

    private static function normalize(string $text): string
    {
        return Str::lower(Str::ascii(trim($text)));
    }
}

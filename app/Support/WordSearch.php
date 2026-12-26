<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Search by words the way a counter asks for things: "colgate 75" finds "Colgate Triple Acción 75 ml". Each word is
 * looked up on its own, so their order and what goes between them do not matter; accents and case do not either.
 */
class WordSearch
{
    private const MAX_WORDS = 8;

    private const ACCENTS = ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n'];

    /**
     * @return list<string>
     */
    public static function words(string $text): array
    {
        return array_slice(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, self::MAX_WORDS);
    }

    /**
     * Adds "or the column contains the word". The collation of MySQL (utf8mb4_unicode_ci) already ignores accents;
     * SQLite only ignores the case of plain letters, so there both sides are compared without accents.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function orContains(Builder $query, string $column, string $word): void
    {
        if ($query->getModel()->getConnection()->getDriverName() !== 'sqlite') {
            $query->orWhere($column, 'like', "%{$word}%");

            return;
        }

        $expression = $query->getGrammar()->wrap($column);
        foreach (self::ACCENTS as $accented => $plain) {
            $expression = "replace({$expression}, '{$accented}', '{$plain}')";
        }

        $query->orWhereRaw("{$expression} like ?", ['%'.Str::ascii($word).'%']);
    }
}

<?php

/**
 * Folds Hebrew text the way scripts/fold.py folds product names when it builds prices.sqlite, so a query
 * finds a product however either was spelled. Both are tested on config/fold_cases.json.
 */
final class Fold
{
    public static function text(string $text): string
    {
        $text = preg_replace('/[\x{0591}-\x{05C7}]/u', '', $text);
        $text = preg_replace('/["\'`׳״’‘”“]/u', '', $text);
        $text = strtr($text, ['ך' => 'כ', 'ם' => 'מ', 'ן' => 'נ', 'ף' => 'פ', 'ץ' => 'צ']);
        $text = mb_strtolower($text);

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * The words of a query, folded, as an FTS5 match: every word, each as a prefix ("חלב 3" finds "חלב 3% טרה"),
     * without a plural or feminine ending, so "עגבניות" finds "עגבניה" too.
     */
    public static function match(string $query): ?string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', self::text($query), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === []) {
            return null;
        }

        return implode(' ', array_map(fn ($word) => '"'.self::stem($word).'"*', array_slice($words, 0, 8)));
    }

    /** A Hebrew word without its plural or feminine ending (words of four letters or more). */
    public static function stem(string $word): string
    {
        return mb_strlen($word) > 3 ? preg_replace('/(ימ|ות|ה|י)$/u', '', $word) : $word;
    }
}

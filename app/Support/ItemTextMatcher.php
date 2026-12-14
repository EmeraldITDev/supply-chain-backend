<?php

namespace App\Support;

/**
 * Explainable text matching for procurement items (no AI).
 *
 * Text is lowercased, split on non-alphanumerics, and stripped of filler words
 * and units. Part-number-like tokens (letters + digits, e.g. "g4", "f7",
 * "592x592") and longer brand/technical words carry more weight.
 */
final class ItemTextMatcher
{
    private const STOP_WORDS = [
        'a', 'an', 'and', 'are', 'as', 'at', 'be', 'by', 'for', 'from', 'in', 'into', 'is', 'it', 'of', 'on', 'or',
        'per', 'the', 'to', 'with', 'without', 'type', 'new', 'used', 'other', 'others', 'item', 'items', 'supply',
        'supplies', 'provision', 'purchase', 'procurement', 'quantity', 'qty', 'request', 'required', 'size', 'sizes',
        'class', 'grade', 'model', 'series', 'standard', 'spec', 'specs', 'specification', 'approx', 'brand',
        'service', 'services', 'material', 'materials', 'general', 'misc', 'various', 'assorted', 'including', 'incl',
        // units
        'pcs', 'pc', 'piece', 'pieces', 'unit', 'units', 'set', 'sets', 'each', 'ea', 'no', 'nos', 'pair', 'pairs',
        'kg', 'kgs', 'g', 'mg', 'ton', 'tons', 'tonne', 'tonnes', 'lb', 'lbs', 'm', 'mm', 'cm', 'km', 'ft', 'inch',
        'inches', 'in', 'l', 'ltr', 'ltrs', 'litre', 'litres', 'liter', 'liters', 'ml', 'gal', 'gallon', 'gallons',
        'box', 'boxes', 'carton', 'cartons', 'pack', 'packs', 'roll', 'rolls', 'drum', 'drums', 'bag', 'bags',
        'lot', 'lots', 'job', 'jobs', 'day', 'days', 'hour', 'hours', 'month', 'months',
    ];

    /**
     * @return list<string>
     */
    public static function tokens(?string ...$texts): array
    {
        $text = mb_strtolower(implode(' ', array_filter($texts, fn ($t) => $t !== null && $t !== '')));
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $tokens = [];
        foreach ($parts as $part) {
            if (in_array($part, self::STOP_WORDS, true)) {
                continue;
            }
            $isPart = self::isPartLike($part);
            if (! $isPart && (mb_strlen($part) < 3 || ctype_digit($part))) {
                continue;
            }
            $tokens[$part] = true;
        }

        return array_keys($tokens);
    }

    public static function isPartLike(string $token): bool
    {
        return (bool) preg_match('/\p{L}/u', $token) && (bool) preg_match('/\p{N}/u', $token);
    }

    public static function weight(string $token): float
    {
        if (self::isPartLike($token)) {
            return 3.0;
        }

        return mb_strlen($token) >= 6 ? 1.5 : 1.0;
    }

    /**
     * Share of the line's (weighted) tokens found in the candidate text, 0..1,
     * plus the tokens that matched.
     *
     * @param  list<string>  $lineTokens
     * @param  list<string>  $candidateTokens
     * @return array{score: float, matched: list<string>}
     */
    public static function similarity(array $lineTokens, array $candidateTokens): array
    {
        if ($lineTokens === [] || $candidateTokens === []) {
            return ['score' => 0.0, 'matched' => []];
        }

        $candidate = array_flip($candidateTokens);
        $total = 0.0;
        $hit = 0.0;
        $matched = [];

        foreach ($lineTokens as $token) {
            $w = self::weight($token);
            $total += $w;
            if (isset($candidate[$token]) || self::stemMatch($token, $candidate)) {
                $hit += $w;
                $matched[] = $token;
            }
        }

        $score = $total > 0 ? $hit / $total : 0.0;

        // An exact part-number match is strong evidence on its own.
        foreach ($matched as $token) {
            if (self::isPartLike($token)) {
                $score = max($score, 0.75);
                break;
            }
        }

        return ['score' => round(min(1.0, $score), 3), 'matched' => $matched];
    }

    /**
     * The most distinctive tokens, used to pre-filter history with LIKE queries.
     *
     * @param  list<string>  $tokens
     * @return list<string>
     */
    public static function searchTerms(array $tokens, int $limit = 5): array
    {
        usort($tokens, fn ($a, $b) => [self::weight($b), mb_strlen($b)] <=> [self::weight($a), mb_strlen($a)]);

        return array_slice(array_values(array_unique($tokens)), 0, $limit);
    }

    /**
     * Plural / simple suffix tolerance: "filters" ≈ "filter".
     *
     * @param  array<string, int>  $candidate
     */
    private static function stemMatch(string $token, array $candidate): bool
    {
        if (self::isPartLike($token) || mb_strlen($token) < 4) {
            return false;
        }

        $stem = preg_replace('/(es|s)$/u', '', $token);
        foreach ([$stem, $stem.'s', $stem.'es'] as $variant) {
            if ($variant !== $token && isset($candidate[$variant])) {
                return true;
            }
        }

        return false;
    }
}

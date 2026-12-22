<?php

namespace App\Services\Claude;

/**
 * Reads the text fields of a JSON answer that Claude is still writing.
 */
class UnfinishedAnswer
{
    private const FIELD = '/"(\w+)"\s*:\s*(?:\{|"((?:[^"\\\\]++|\\\\u[0-9a-fA-F]{4}|\\\\[^u])*+)("?))/';

    /**
     * An emoji is written as two escapes, and only the first half may be there yet.
     */
    private const HALF_CHARACTER = '/\\\\u[dD][89abAB][0-9a-fA-F]{2}$/';

    /**
     * Every field in the order it was written. A field that opens an object has no text.
     *
     * @return list<array{name: string, text: string|null, isComplete: bool}>
     */
    public static function fields(string $json): array
    {
        preg_match_all(self::FIELD, $json, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        return array_map(fn (array $match): array => [
            'name' => $match[1],
            'text' => $match[2] === null ? null : self::unescape($match[2]),
            'isComplete' => $match[3] === '"',
        ], $matches);
    }

    public static function text(string $json, string $name): string
    {
        foreach (self::fields($json) as $field) {
            if ($field['name'] === $name) {
                return (string) $field['text'];
            }
        }

        return '';
    }

    private static function unescape(string $escapedText): string
    {
        return json_decode('"'.$escapedText.'"')
            ?? json_decode('"'.preg_replace(self::HALF_CHARACTER, '', $escapedText).'"')
            ?? '';
    }
}

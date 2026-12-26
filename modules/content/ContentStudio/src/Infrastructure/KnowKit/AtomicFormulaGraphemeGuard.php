<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\KnowKit;

use DomainException;

final class AtomicFormulaGraphemeGuard
{
    /**
     * Each reviewed span includes both the condition and the formula it qualifies.
     *
     * @param  list<string>  $groups
     */
    public function truncate(string $text, int $limit, array $groups): string
    {
        $length = grapheme_strlen($text);
        if (! is_int($length) || $limit < 0) {
            throw new DomainException('Invalid grapheme budget or text.');
        }
        $cut = min($length, $limit);
        $ranges = [];
        foreach ($groups as $group) {
            $size = grapheme_strlen($group);
            if (! is_int($size) || $size < 1 || grapheme_strpos($text, $group) === false) {
                throw new DomainException('Missing atomic span.');
            }
            $offset = 0;
            while ($offset < $length && ($start = grapheme_strpos($text, $group, $offset)) !== false) {
                if (grapheme_substr($text, $start, $size) !== $group) {
                    throw new DomainException('Misaligned atomic span.');
                }
                $ranges[] = [$start, $start + $size];
                $offset = $start + 1;
            }
        }

        // Scan backwards so retreating into an overlapping group protects it too.
        rsort($ranges);
        foreach ($ranges as [$start, $end]) {
            if ($start < $cut && $cut < $end) {
                $cut = $start;
            }
        }

        $prefix = grapheme_substr($text, 0, $cut);

        return is_string($prefix) ? $prefix : throw new DomainException('Invalid grapheme boundary.');
    }
}

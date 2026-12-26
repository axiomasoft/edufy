<?php

declare(strict_types=1);

namespace Edufy\Runtime\Observability;

/**
 * Checksum-verified PII and secret redactor preserving correlation identifiers (S11).
 */
final class OtelPiiRedactor
{
    #[\NoDiscard]
    public static function redact(string $value): string
    {
        // DSNs
        $value = preg_replace('/(postgres(?:ql)?:\/\/[^\s:]+:)[^@\s]+(@)/i', '$1[REDACTED:DSN]$2', $value) ?? $value;
        $value = preg_replace('/(redis(?:s)?:\/\/[^\s:]*:)[^@\s]+(@)/i', '$1[REDACTED:DSN]$2', $value) ?? $value;
        // Bearer / JWT
        $value = preg_replace('/\bBearer\s+[A-Za-z0-9._\-]{12,}/i', 'Bearer [REDACTED:TOKEN]', $value) ?? $value;
        $value = preg_replace('/\beyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\b/', '[REDACTED:JWT]', $value) ?? $value;
        // Payment cards passing Luhn check (13-19 digits with optional spaces/dashes)
        $value = preg_replace_callback('/\b(?:\d[ -]?){13,19}\b/', static function (array $m): string {
            $digits = preg_replace('/\D/', '', $m[0]) ?? '';
            if (strlen($digits) < 13 || strlen($digits) > 19) {
                return $m[0];
            }

            return self::passesLuhn($digits) ? '[REDACTED:PAN]' : $m[0];
        }, $value) ?? $value;

        return $value;
    }

    private static function passesLuhn(string $digits): bool
    {
        $sum = 0;
        $alt = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = ! $alt;
        }

        return ($sum % 10) === 0;
    }
}

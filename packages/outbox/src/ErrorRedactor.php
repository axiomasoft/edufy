<?php

declare(strict_types=1);

namespace Edufy\Outbox;

final class ErrorRedactor
{
    public static function redact(string $message): string
    {
        $clean = preg_replace('/(postgres(?:ql)?:\/\/[^\s:]+:)[^@\s]+(@)/i', '$1[REDACTED:DSN]$2', $message) ?? $message;
        $clean = preg_replace('/(Bearer\s+)[A-Za-z0-9._\-]+/i', '$1[REDACTED:TOKEN]', $clean) ?? $clean;

        return substr($clean, 0, 1024);
    }
}

<?php

declare(strict_types=1);

namespace Files\Application;

/** A type owned by this module. Foreign types are not registered and are not asked for a callback. */
final class LocalAttachable
{
    public static function is(string $type): bool
    {
        return $type === 'att_files' || str_starts_with($type, 'Files\\');
    }
}

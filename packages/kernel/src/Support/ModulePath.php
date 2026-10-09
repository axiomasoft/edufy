<?php

declare(strict_types=1);

namespace Edufy\Kernel\Support;

use LogicException;

/**
 * Workspace layout helper (ADR-006): a module lives at modules/<service>/<Module>.
 * Resolves "<Module>[/<sub/path>]" below a workspace root without knowing the service.
 */
final class ModulePath
{
    public static function resolve(string $root, string $relative): string
    {
        $parts = explode('/', trim($relative, '/'), 2);
        if (preg_match('/^[A-Z][A-Za-z0-9]*$/D', $parts[0]) !== 1) {
            throw new LogicException("Invalid module name in '{$relative}'.");
        }
        $matches = glob(rtrim($root, '/').'/modules/*/'.$parts[0], GLOB_ONLYDIR) ?: [];
        if (count($matches) !== 1) {
            throw new LogicException("Module {$parts[0]} must exist exactly once under modules/<service>/ (found ".count($matches).').');
        }

        return $matches[0].(isset($parts[1]) && $parts[1] !== '' ? '/'.$parts[1] : '');
    }
}

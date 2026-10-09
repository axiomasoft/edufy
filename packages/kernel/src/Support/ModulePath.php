<?php

declare(strict_types=1);

namespace Edufy\Kernel\Support;

use Composer\InstalledVersions;
use LogicException;

/**
 * Module location helper (ADR-006). Inside an application (apps/<service>) a module is the installed Composer
 * package edufy/<kebab> (vendor, mirrored or symlinked); in the workspace it lives at modules/<service>/<Module>.
 * Resolves "<Module>[/<sub/path>]": installed package first, then the workspace layout below $root.
 */
final class ModulePath
{
    public static function resolve(string $root, string $relative): string
    {
        $parts = explode('/', trim($relative, '/'), 2);
        if (preg_match('/^[A-Z][A-Za-z0-9]*$/D', $parts[0]) !== 1) {
            throw new LogicException("Invalid module name in '{$relative}'.");
        }
        $sub = isset($parts[1]) && $parts[1] !== '' ? '/'.$parts[1] : '';
        $package = 'edufy/'.strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $parts[0]));
        if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled($package)) {
            $path = InstalledVersions::getInstallPath($package);
            if (is_string($path) && is_dir($path)) {
                return (realpath($path) ?: $path).$sub;
            }
        }
        $matches = glob(rtrim($root, '/').'/modules/*/'.$parts[0], GLOB_ONLYDIR) ?: [];
        if (count($matches) !== 1) {
            throw new LogicException("Module {$parts[0]} must exist exactly once under modules/<service>/ (found ".count($matches).').');
        }

        return $matches[0].$sub;
    }
}

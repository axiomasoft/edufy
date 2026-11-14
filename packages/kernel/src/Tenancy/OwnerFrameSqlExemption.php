<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

use Illuminate\Database\Connection;

/**
 * Base of an owner's tenant SQL exemption whose only grant is read-only SELECT from its own named classes or
 * namespaces (operational detectors, retention hold readers). The owner names the prefixes; nothing is granted
 * by default.
 */
abstract class OwnerFrameSqlExemption implements TenantSqlOwnerExemption
{
    /** @return list<string> class names or namespace prefixes (ending in a backslash) of the owner */
    abstract protected function selectFramePrefixes(): array;

    public function bypassesStatement(string $sql): bool
    {
        return false;
    }

    public function bypassesPlatformRead(string $sql, array $frames): bool
    {
        return false;
    }

    public function bypassesSelect(string $table, array $frames): bool
    {
        $prefixes = $this->selectFramePrefixes();
        foreach ($frames as $frame) {
            $class = $frame['class'] ?? null;
            if (! is_string($class)) {
                continue;
            }
            foreach ($prefixes as $prefix) {
                if ($prefix !== '' && self::frameMatches($class, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A namespace prefix ends with a backslash. A class name matches only that class
     * (and an anonymous class created inside it); `Reader` must not grant `ReaderExtra`.
     */
    private static function frameMatches(string $class, string $prefix): bool
    {
        if (str_ends_with($prefix, '\\')) {
            return str_starts_with($class, $prefix);
        }

        return $class === $prefix || str_starts_with($class, $prefix.'@');
    }

    public function bypassesSchoolCarrier(string $sql, array $bindings, string $table, array $frames, Connection $connection): bool
    {
        return false;
    }
}

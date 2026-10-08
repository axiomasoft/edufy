<?php

declare(strict_types=1);

namespace Government\Infrastructure\Composition;

use App\Runtime\CompositionManifest;

/** Admission belongs to the existing owner entrypoint, before collaborator effects. */
final class GovernmentAdmission
{
    public static function require(string $capability): void
    {
        app(CompositionManifest::class)->requireCapability($capability);
    }

    /** Lazy resolution is called only by an already admitted operation. */
    public static function resolve(object|null $dependency, string $contract): object
    {
        $resolved = $dependency instanceof \Closure ? $dependency() : ($dependency ?? app($contract));
        if (! $resolved instanceof $contract) {
            throw new \LogicException('Government collaborator does not implement '.$contract);
        }
        return $resolved;
    }
}

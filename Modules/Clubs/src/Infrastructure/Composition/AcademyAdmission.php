<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Composition;

use App\Runtime\CapabilityUnavailable;
use App\Runtime\CompositionManifest;

final class AcademyAdmission
{
    public static function require(string $capability): void
    {
        if (! app()->bound(CompositionManifest::class)) {
            throw new CapabilityUnavailable($capability, 'academy', 'runtime_selection_missing');
        }
        app(CompositionManifest::class)->requireCapability($capability);
    }

    /** Resolve only the collaborator needed by the admitted or local branch. */
    public static function resolve(object|null $dependency, string $contract): object
    {
        $resolved = $dependency instanceof \Closure ? $dependency() : ($dependency ?? app($contract));
        if (! $resolved instanceof $contract) {
            throw new \LogicException('Academy collaborator does not implement '.$contract);
        }

        return $resolved;
    }
}

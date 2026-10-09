<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Composition;

use Edufy\Runtime\ServiceCatalog;

final class AcademyAdmission
{
    public static function require(string $capability): void
    {
        ServiceCatalog::requireCapability($capability, 'academy');
    }

    /** Resolve only the collaborator needed by the admitted or local branch. */
    public static function resolve(?object $dependency, string $contract): object
    {
        $resolved = $dependency instanceof \Closure ? $dependency() : ($dependency ?? app($contract));
        if (! $resolved instanceof $contract) {
            throw new \LogicException('Academy collaborator does not implement '.$contract);
        }

        return $resolved;
    }
}

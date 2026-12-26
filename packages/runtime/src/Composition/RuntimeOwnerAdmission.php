<?php

declare(strict_types=1);

namespace Edufy\Runtime\Composition;

use Edufy\Kernel\Contracts\OwnerAdmission;
use Edufy\Runtime\ServiceCatalog;
use LogicException;

final readonly class RuntimeOwnerAdmission implements OwnerAdmission
{
    public function __construct(private string $serviceId) {}

    public function require(string $capability): void
    {
        ServiceCatalog::requireCapability($capability, $this->serviceId);
    }

    public function resolve(object|false|null $dependency, string $contract): object
    {
        return self::resolveCollaborator($dependency, $contract);
    }

    public static function requireFor(string $capability, ?string $serviceId = null): void
    {
        ServiceCatalog::requireCapability($capability, $serviceId);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return T
     */
    public static function resolveCollaborator(object|false|null $dependency, string $contract): object
    {
        $resolved = $dependency instanceof \Closure
            ? $dependency()
            : (is_object($dependency) ? $dependency : app($contract));
        if (! $resolved instanceof $contract) {
            throw new LogicException('Owner collaborator does not implement '.$contract);
        }

        return $resolved;
    }
}

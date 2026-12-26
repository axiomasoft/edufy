<?php

declare(strict_types=1);

namespace Edufy\Kernel\Contracts;

interface OwnerAdmission
{
    public function require(string $capability): void;

    /**
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return T
     */
    public function resolve(object|false|null $dependency, string $contract): object;
}

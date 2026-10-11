<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Platform;

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Illuminate\Database\Eloquent\Model;

/** Local consumer copy of Platform/Contracts/DataLifecycleRegistry (owner: platform); C1.1: implemented school-locally by Infrastructure/Lifecycle/SchoolDataLifecycleRegistry (B4.2 owner-local lifecycle). */
interface DataLifecycleRegistry
{
    /** @param class-string<Model> $model
     * @param class-string<RetentionPolicy> $policy */
    public function register(string $model, string $policy): void;

    /** @param class-string<Model> $model */
    public function policyFor(string $model): RetentionPolicy;

    /** @return array<class-string<Model>, RetentionPolicy> */
    public function policies(): array;

    /** @param class-string<ErasureHandler> $handler
     * @param list<class-string<Model>> $models */
    public function registerErasure(string $contour, string $handler, array $models, ?string $retentionBasis = null): void;

    /** @return array<string, ErasureHandler> */
    public function erasureHandlers(): array;

    /** @param class-string<Model> $model */
    public function erasureFor(string $model): ErasureHandler;

    /** Visits platform rows and every school, restoring the caller's scoped context. */
    public function forEachContext(callable $operation): void;
}

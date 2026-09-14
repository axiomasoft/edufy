<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface DataLifecycleRegistry
{
    /** @param class-string $model
     * @param class-string<RetentionPolicy> $policy */
    public function register(string $model, string $policy): void;

    /** @param class-string $model */
    public function policyFor(string $model): RetentionPolicy;

    /** @return array<class-string, RetentionPolicy> */
    public function policies(): array;

    /** @param class-string<ErasureHandler> $handler
     * @param list<class-string> $models */
    public function registerErasure(string $contour, string $handler, array $models, ?string $retentionBasis = null): void;

    /** @return array<string, ErasureHandler> */
    public function erasureHandlers(): array;

    public function erasureFor(string $model): ErasureHandler;

    /** Visits platform rows and every school, restoring the caller's scoped context. */
    public function forEachContext(callable $operation): void;
}

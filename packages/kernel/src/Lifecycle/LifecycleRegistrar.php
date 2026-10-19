<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

interface LifecycleRegistrar
{
    public function register(string $model, string $policy): void;

    public function registerErasure(string $contour, string $handler, array $models, ?string $retentionBasis = null): void;
}

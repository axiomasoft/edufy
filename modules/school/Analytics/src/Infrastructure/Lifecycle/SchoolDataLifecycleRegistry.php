<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Lifecycle;

use Analytics\Application\Ports\Platform\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Illuminate\Contracts\Container\Container;
use LogicException;
use SchoolOrg\Contracts\SchoolLifecycleContexts;

/**
 * C1.1 (after B4.2): the school service's own lifecycle registry. Declarations live in the service-local
 * LocalLifecycleRegistry; contexts are the school's own tenants (SchoolOrg). The platform only sends erasure
 * commands and never reads or deletes school tables.
 */
final readonly class SchoolDataLifecycleRegistry implements DataLifecycleRegistry
{
    public function __construct(private Container $container, private LocalLifecycleRegistry $declarations, private SchoolLifecycleContexts $contexts) {}

    public function register(string $model, string $policy): void
    {
        $this->declarations->register(model: $model, policy: $policy);
    }

    public function policyFor(string $model): RetentionPolicy
    {
        /** @var RetentionPolicy $policy */
        $policy = $this->container->make($this->declarations->policyClass($model) ?? throw new LogicException("Missing retention policy: {$model}"));

        return $policy;
    }

    public function policies(): array
    {
        $models = array_keys($this->declarations->snapshot()['policies']);

        return array_map(fn (string $model): RetentionPolicy => $this->policyFor(model: $model), array_combine($models, $models));
    }

    public function registerErasure(string $contour, string $handler, array $models, ?string $retentionBasis = null): void
    {
        $this->declarations->registerErasure(contour: $contour, handler: $handler, models: $models, retentionBasis: $retentionBasis);
    }

    public function erasureHandlers(): array
    {
        $handlers = [];
        foreach ($this->declarations->snapshot()['erasures'] as $contour => $declaration) {
            /** @var ErasureHandler $handler */
            $handler = $this->container->make($declaration['handler']);
            $handlers[$contour] = $handler;
        }

        return $handlers;
    }

    public function erasureFor(string $model): ErasureHandler
    {
        $contour = $this->declarations->erasureContour($model) ?? throw new LogicException("Missing erasure handler: {$model}");
        /** @var ErasureHandler $handler */
        $handler = $this->container->make($this->declarations->snapshot()['erasures'][$contour]['handler']);

        return $handler;
    }

    public function forEachContext(callable $operation): void
    {
        $this->contexts->forEachContext($operation);
    }
}

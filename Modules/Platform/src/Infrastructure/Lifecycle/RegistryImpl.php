<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\RetentionPolicy;

final class RegistryImpl implements DataLifecycleRegistry
{
    /** @var array<class-string<Model>, class-string<RetentionPolicy>> */
    private array $policies = [];

    public function __construct(private readonly Container $container) {}

    /** @param class-string<Model> $model
     * @param class-string<RetentionPolicy> $policy */
    public function register(string $model, string $policy): void
    {
        if (isset($this->policies[$model])) {
            throw new LogicException("Retention policy already registered: {$model}");
        }
        $this->policies[$model] = $policy;
    }

    /** @param class-string<Model> $model */
    public function policyFor(string $model): RetentionPolicy
    {
        /** @var RetentionPolicy $policy */
        $policy = $this->container->make($this->policies[$model] ?? throw new LogicException("Missing retention policy: {$model}"));

        return $policy;
    }

    public function policies(): array
    {
        return array_map(fn (string $model): RetentionPolicy => $this->policyFor(model: $model), array_combine(array_keys($this->policies), array_keys($this->policies)));
    }
}

<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

use Closure;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Contracts\ErasureHandler;
use Platform\Contracts\RetentionPolicy;

/** Descriptors only: no container resolution, traversal or purge decision. */
final class LocalLifecycleRegistry implements LifecycleRegistrar
{
    private array $policies = [];

    private array $erasures = [];

    private array $erasureModels = [];

    public function __construct(private readonly Closure $allowsClass) {}

    public function register(string $model, string $policy): void
    {
        $this->assertLocal($model);
        $this->assertLocal($policy);
        if (! is_subclass_of($model, Model::class) || ! is_subclass_of($policy, RetentionPolicy::class)) {
            throw new LogicException('Lifecycle requires a real local model and retention policy.');
        }
        if (isset($this->policies[$model])) {
            throw new LogicException("Retention policy already registered: {$model}");
        }
        $this->policies[$model] = $policy;
    }

    public function registerErasure(string $contour, string $handler, array $models, ?string $retentionBasis = null): void
    {
        $this->assertLocal($handler);
        if (! is_subclass_of($handler, ErasureHandler::class)) {
            throw new LogicException('Erasure declaration requires a real local handler.');
        }
        if (trim($contour) === '' || isset($this->erasures[$contour])) {
            throw new LogicException('Erasure contour must be nonempty and unique.');
        }
        if (count($models) !== count(array_unique($models))) {
            throw new LogicException('An erasure model may occur only once.');
        }
        foreach ($models as $model) {
            $this->assertLocal($model);
            if (! is_subclass_of($model, Model::class)) {
                throw new LogicException('Erasure declaration requires real local models.');
            }
            if (isset($this->erasureModels[$model])) {
                throw new LogicException("Erasure model already registered: {$model}");
            }
        }
        // Validate the whole declaration before mutating any map.
        foreach ($models as $model) {
            $this->erasureModels[$model] = $contour;
        }
        $policiesPresent = [];
        foreach ($models as $model) {
            $policiesPresent[$model] = isset($this->policies[$model]);
        }
        // Registration-order evidence only; the owner decides retention behavior.
        $this->erasures[$contour] = ['handler' => $handler, 'models' => $models, 'retention_basis' => $retentionBasis, 'policies_present_at_registration' => $policiesPresent];
    }

    public function policyClass(string $model): ?string
    {
        return $this->policies[$model] ?? null;
    }

    public function erasureContour(string $model): ?string
    {
        return $this->erasureModels[$model] ?? null;
    }

    public function snapshot(): array
    {
        $policies = $this->policies;
        $erasures = $this->erasures;
        ksort($policies);
        ksort($erasures);
        foreach ($erasures as &$declaration) {
            sort($declaration['models']);
            ksort($declaration['policies_present_at_registration']);
        }

        return ['policies' => $policies, 'erasures' => $erasures];
    }

    private function assertLocal(string $class): void
    {
        if ($class === '' || ($this->allowsClass)($class) !== true) {
            throw new LogicException("Foreign lifecycle class: {$class}");
        }
    }
}

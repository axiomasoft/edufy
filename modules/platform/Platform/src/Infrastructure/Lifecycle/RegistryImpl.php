<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\LifecycleSchoolDirectory;

final class RegistryImpl implements DataLifecycleRegistry
{
    /** @var array<class-string<Model>, RetentionPolicy> */
    private array $retained = [];

    private readonly LocalLifecycleRegistry $declarations;

    public function __construct(private readonly Container $container, ?LocalLifecycleRegistry $declarations = null)
    {
        $this->declarations = $declarations ?? $container->make(LocalLifecycleRegistry::class);
    }

    /** @param class-string<Model> $model
     * @param class-string<RetentionPolicy> $policy */
    public function register(string $model, string $policy): void
    {
        $this->declarations->register(model: $model, policy: $policy);
    }

    /** @param class-string<Model> $model */
    public function policyFor(string $model): RetentionPolicy
    {
        if (isset($this->retained[$model])) {
            return $this->retained[$model];
        }
        $policyClass = $this->declarations->policyClass($model);
        if (($contour = $this->declarations->erasureContour($model)) !== null) {
            $declaration = $this->declarations->snapshot()['erasures'][$contour];
            $basis = $declaration['retention_basis'];
            if ($basis !== null && ! $declaration['policies_present_at_registration'][$model]) {
                return $this->retained[$model] = new RetainPersonalDataPolicy(modelClass: $model, basis: $basis);
            }
        }
        /** @var RetentionPolicy $policy */
        $policy = $this->container->make($policyClass ?? throw new LogicException("Missing retention policy: {$model}"));

        return $policy;
    }

    public function policies(): array
    {
        $snapshot = $this->declarations->snapshot();
        $retainedModels = [];
        foreach ($snapshot['erasures'] as $declaration) {
            if ($declaration['retention_basis'] !== null) {
                foreach ($declaration['models'] as $model) {
                    $retainedModels[$model] = true;
                }
            }
        }
        $models = array_keys($snapshot['policies'] + $this->retained + $retainedModels);

        return array_map(fn (string $model): RetentionPolicy => $this->policyFor(model: $model), array_combine($models, $models));
    }

    /** @param class-string<ErasureHandler> $handler
     * @param list<class-string<Model>> $models */
    public function registerErasure(string $contour, string $handler, array $models, ?string $retentionBasis = null): void
    {
        $this->declarations->registerErasure(contour: $contour, handler: $handler, models: $models, retentionBasis: $retentionBasis);
        foreach ($models as $model) {
            if ($retentionBasis !== null && $this->declarations->policyClass($model) === null) {
                $this->retained[$model] = new RetainPersonalDataPolicy(modelClass: $model, basis: $retentionBasis);
            }
        }
    }

    public function erasureHandlers(): array
    {
        $handlers = [];
        foreach ($this->declarations->snapshot()['erasures'] as $contour => $declaration) {
            /** @var ErasureHandler $handler */
            $handler = $this->container->make($declaration['handler']);
            $handlers[$contour] = $handler;
        }
        // Учётные данные отключаются после успешного обхода сервисных контуров.
        if (isset($handlers['identity'])) {
            $identity = $handlers['identity'];
            unset($handlers['identity']);
            $handlers['identity'] = $identity;
        }

        return $handlers;
    }

    /** @param class-string<Model> $model */
    public function erasureFor(string $model): ErasureHandler
    {
        $contour = $this->declarations->erasureContour($model) ?? throw new LogicException("Missing erasure handler: {$model}");

        /** @var ErasureHandler $handler */
        $handler = $this->container->make($this->declarations->snapshot()['erasures'][$contour]['handler']);

        return $handler;
    }

    public function forEachContext(callable $operation): void
    {
        $tenant = $this->container->make(TenantContext::class);
        $tenant->runFor(TenantKey::platform(), operation: $operation);
        // Проекция каталога возвращает только ID школ через контракт владельца.
        /** @var LifecycleSchoolDirectory $directory */
        $directory = $this->container->make(LifecycleSchoolDirectory::class);
        foreach ($directory->schoolIds() as $schoolId) {
            $tenant->runFor(new TenantKey('school', $schoolId), $operation);
        }
    }
}

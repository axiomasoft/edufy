<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\ErasureHandler;
use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Contracts\RetentionPolicy;
use Platform\Contracts\TenantContext;

final class RegistryImpl implements DataLifecycleRegistry
{
    /** @var array<class-string<Model>, class-string<RetentionPolicy>> */
    private array $policies = [];

    /** @var array<string, class-string<ErasureHandler>> */
    private array $erasure = [];

    /** @var array<class-string<Model>, string> */
    private array $erasureModels = [];

    /** @var array<class-string<Model>, RetentionPolicy> */
    private array $retained = [];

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
        if (isset($this->retained[$model])) {
            return $this->retained[$model];
        }
        /** @var RetentionPolicy $policy */
        $policy = $this->container->make($this->policies[$model] ?? throw new LogicException("Missing retention policy: {$model}"));

        return $policy;
    }

    public function policies(): array
    {
        return array_map(fn (string $model): RetentionPolicy => $this->policyFor(model: $model), array_combine(array_keys($this->policies + $this->retained), array_keys($this->policies + $this->retained)));
    }

    /** @param class-string<ErasureHandler> $handler
     * @param list<class-string<Model>> $models */
    public function registerErasure(string $contour, string $handler, array $models, ?string $retentionBasis = null): void
    {
        if (isset($this->erasure[$contour])) {
            throw new LogicException("Erasure contour already registered: {$contour}");
        }
        foreach ($models as $model) {
            if (isset($this->erasureModels[$model])) {
                throw new LogicException("Erasure model already registered: {$model}");
            }
            $this->erasureModels[$model] = $contour;
            if ($retentionBasis !== null && ! isset($this->policies[$model])) {
                $this->retained[$model] = new RetainPersonalDataPolicy(modelClass: $model, basis: $retentionBasis);
            }
        }
        $this->erasure[$contour] = $handler;
    }

    public function erasureHandlers(): array
    {
        $handlers = [];
        foreach ($this->erasure as $contour => $class) {
            /** @var ErasureHandler $handler */
            $handler = $this->container->make($class);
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
        $contour = $this->erasureModels[$model] ?? throw new LogicException("Missing erasure handler: {$model}");

        /** @var ErasureHandler $handler */
        $handler = $this->container->make($this->erasure[$contour]);

        return $handler;
    }

    public function forEachContext(callable $operation): void
    {
        $tenant = $this->container->make(TenantContext::class);
        $tenant->runPlatform(operation: $operation);
        // Проекция каталога возвращает только ID школ через контракт владельца.
        /** @var LifecycleSchoolDirectory $directory */
        $directory = $this->container->make(LifecycleSchoolDirectory::class);
        foreach ($directory->schoolIds() as $schoolId) {
            $tenant->runForSchool(schoolId: $schoolId, operation: $operation);
        }
    }
}

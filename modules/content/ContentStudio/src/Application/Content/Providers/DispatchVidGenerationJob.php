<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Providers;

use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Contracts\ProviderDispatchDenyReason;
use ContentStudio\Contracts\ProviderDispatchJobRef;
use ContentStudio\Contracts\ProviderDispatchOutcome;
use ContentStudio\Contracts\ProviderGateDecision;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use LogicException;

final readonly class DispatchVidGenerationJob
{
    public function __construct(
        private ResolveProvider|false|null $resolveProvider = null,
        private CrossBorderTransferGate|false|null $crossBorderGate = null,
    ) {}

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function authorize(VidJobType $jobType, array $scopeIds): ProviderGateDecision
    {
        if (in_array($jobType, [VidJobType::ConsistencyCheck, VidJobType::Assembly], true)) {
            return ProviderGateDecision::allow();
        }

        $resolved = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->resolveProvider, \ContentStudio\Application\Content\Providers\ResolveProvider::class)->resolveDescriptor(jobType: $jobType, scopeIds: $scopeIds);
        if ($resolved instanceof ProviderGateDecision) {
            return $resolved;
        }

        return \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->crossBorderGate, \ContentStudio\Application\Content\Providers\CrossBorderTransferGate::class)->authorize(descriptor: $resolved, scopeIds: $scopeIds);
    }

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function execute(
        VidJobType $jobType,
        string $moduleId,
        ?string $sceneId,
        string $aiTaskId,
        GenerationRequest $request,
        array $scopeIds,
        int $attempt = 1,
    ): ProviderDispatchOutcome {
        $gate = $this->authorize(jobType: $jobType, scopeIds: $scopeIds);
        if (! $gate->allowed) {
            return ProviderDispatchOutcome::denied(
                reason: $gate->denyReason ?? ProviderDispatchDenyReason::ProviderNotConfigured,
                message: $gate->message ?? 'Провайдер недоступен.',
            );
        }

        $adapterName = in_array($jobType, [VidJobType::ConsistencyCheck, VidJobType::Assembly], true)
            ? 'aicore_agent'
            : $this->resolvedAdapterName(jobType: $jobType, scopeIds: $scopeIds);

        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.providers.dispatchvidgenerationjob.execute');
        $job = VidGenerationJob::query()->create([
            'module_id' => $moduleId,
            'scene_id' => $sceneId,
            'job_type' => $jobType,
            'provider_adapter' => $adapterName,
            'status' => VidJobStatus::Queued,
            'attempt' => $attempt,
            'ai_task_id' => $aiTaskId,
        ]);

        return ProviderDispatchOutcome::dispatched(job: new ProviderDispatchJobRef(
            jobId: (string) $job->id,
            aiTaskId: (string) $job->ai_task_id,
            providerAdapter: (string) $job->provider_adapter,
            jobType: $job->job_type->value,
        ));
    }

    /**
     * @param  array<string, string>  $scopeIds
     */
    private function resolvedAdapterName(VidJobType $jobType, array $scopeIds): string
    {
        $resolved = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->resolveProvider, \ContentStudio\Application\Content\Providers\ResolveProvider::class)->resolveDescriptor(jobType: $jobType, scopeIds: $scopeIds);
        if ($resolved instanceof ProviderGateDecision) {
            throw new LogicException($resolved->message ?? 'Провайдер недоступен.');
        }

        return $resolved->adapterName;
    }
}

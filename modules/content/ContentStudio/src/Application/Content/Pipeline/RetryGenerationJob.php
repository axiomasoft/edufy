<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Events\JobFailed;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use LogicException;

final readonly class RetryGenerationJob
{
    public function __construct(
        private AgentRunnerGateway|false|null $agentRunner = null,
        private ContentEvents|false|null $events = null,
        private SettingsPort|false|null $settings = null,
    ) {}

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function execute(string $jobId, string $schoolId, array $scopeIds, ?string $actorId = null): VidGenerationJob
    {
        OwnerAdmission::require('content.application.content.pipeline.retrygenerationjob.execute');
        $previous = VidGenerationJob::query()->whereKey($jobId)->firstOrFail();
        $maxAttemptsValue = OwnerAdmission::resolve($this->settings, SettingsPort::class)->resolve(key: 'content.max_job_attempts', scopeIds: $scopeIds);
        if (! is_int($maxAttemptsValue) && (! is_string($maxAttemptsValue) || ! ctype_digit($maxAttemptsValue))) {
            throw new LogicException('Maximum job attempts must be an integer.');
        }
        $maxAttempts = (int) $maxAttemptsValue;
        $nextAttempt = $previous->attempt + 1;

        if ($nextAttempt > $maxAttempts) {
            $previous->update(['status' => VidJobStatus::Failed->value]);
            OwnerAdmission::resolve($this->events, ContentEvents::class)->publish(
                class: JobFailed::class,
                payload: ['job_id' => (string) $previous->id, 'module_id' => (string) $previous->module_id, 'attempt' => (int) $previous->attempt],
                actorId: $actorId,
            );

            return $previous->fresh() ?? $previous;
        }

        $gate = OwnerAdmission::resolve($this->agentRunner, AgentRunnerGateway::class)->authorizeVidJob(
            jobType: $previous->job_type,
            moduleId: $previous->module_id,
            scopeIds: $scopeIds,
        );
        if (! $gate->allowed) {
            throw new LogicException($gate->message ?? 'Провайдер недоступен.');
        }

        $previous->update(['status' => VidJobStatus::Retrying->value]);

        $request = new GenerationRequest(
            moduleId: $previous->module_id,
            sceneId: $previous->scene_id,
            promptPayload: ['retry' => (string) $previous->id],
        );

        $outcome = OwnerAdmission::resolve($this->agentRunner, AgentRunnerGateway::class)->dispatchVidJob(
            jobType: $previous->job_type,
            moduleId: $previous->module_id,
            sceneId: $previous->scene_id,
            schoolId: $schoolId,
            request: $request,
            scopeIds: $scopeIds,
            actorId: $actorId,
            attempt: $nextAttempt,
        );

        if (! $outcome->accepted() || $outcome->job === null) {
            throw new LogicException($outcome->message ?? 'Повтор генерации отклонён.');
        }

        return VidGenerationJob::query()->whereKey($outcome->job->jobId)->firstOrFail();
    }
}

<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Events\JobFailed;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use LogicException;
use Platform\Contracts\SettingsPort;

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
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.retrygenerationjob.execute');
        $previous = VidGenerationJob::query()->whereKey($jobId)->firstOrFail();
        $maxAttemptsValue = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Platform\Contracts\SettingsPort::class)->resolve(key: 'content.max_job_attempts', scopeIds: $scopeIds);
        if (! is_int($maxAttemptsValue) && (! is_string($maxAttemptsValue) || ! ctype_digit($maxAttemptsValue))) {
            throw new LogicException('Maximum job attempts must be an integer.');
        }
        $maxAttempts = (int) $maxAttemptsValue;
        $nextAttempt = $previous->attempt + 1;

        if ($nextAttempt > $maxAttempts) {
            $previous->update(['status' => VidJobStatus::Failed->value]);
            \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \ContentStudio\Application\Content\Pipeline\ContentEvents::class)->publish(
                class: JobFailed::class,
                payload: ['job_id' => (string) $previous->id, 'module_id' => (string) $previous->module_id, 'attempt' => (int) $previous->attempt],
                actorId: $actorId,
            );

            return $previous->fresh() ?? $previous;
        }

        $gate = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->agentRunner, \ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway::class)->authorizeVidJob(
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

        $outcome = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->agentRunner, \ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway::class)->dispatchVidJob(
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

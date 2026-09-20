<?php

declare(strict_types=1);

namespace Moderation\Application\Crisis;

use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Contracts\CrisisDetectionParser;
use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;
use AiCore\Domain\Enums\AgentCode;
use Illuminate\Support\Facades\Log;
use LogicException;
use Moderation\Domain\Events\ModerationCrisisForkFailed;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\TenantContext;
use Throwable;

final readonly class CrisisFork
{
    public function __construct(
        private AgentRunner $runner,
        private AgentTaskReader $tasks,
        private CrisisDetectionParser $crisisParser,
        private CrisisReporter $reporter,
        private CrisisSourceResolver $sources,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $prescreenOutput
     */
    public function maybeForkFromPrescreen(array $request, array $prescreenOutput, string $prescreenTaskId): void
    {
        if (! $this->hasCrisisRisk(output: $prescreenOutput)) {
            return;
        }

        try {
            $this->forkFromPrescreen(request: $request, prescreenOutput: $prescreenOutput, prescreenTaskId: $prescreenTaskId);
        } catch (Throwable $exception) {
            Log::warning('moderation.crisis_fork_failed', [
                'school_id' => $request['school_id'] ?? null,
                'prescreen_task_id' => $prescreenTaskId,
                'message' => $exception->getMessage(),
            ]);
            $surface = $request['surface'] ?? 'unknown';

            $this->events->publish(new ModerationCrisisForkFailed(
                tenant: $this->tenant,
                registry: $this->registry,
                payload: [
                    'school_id' => $request['school_id'] ?? null,
                    'prescreen_task_id' => $prescreenTaskId,
                    'surface' => is_string($surface) && $surface !== '' ? $surface : 'unknown',
                ],
            ));
        }
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $prescreenOutput
     */
    private function forkFromPrescreen(array $request, array $prescreenOutput, string $prescreenTaskId): void
    {
        $schoolId = $request['school_id'] ?? null;
        $studentId = $request['student_id'] ?? $request['actor_id'] ?? null;
        if (! is_string($schoolId) || ! is_string($studentId) || $studentId === '') {
            throw new LogicException('Crisis fork requires school_id and student_id.');
        }

        $body = is_string($request['body'] ?? null) ? $request['body'] : '';
        $subjectId = is_string($request['subject_id'] ?? null) && $request['subject_id'] !== ''
            ? $request['subject_id']
            : (is_string($request['request_id'] ?? null) && $request['request_id'] !== ''
                ? $request['request_id']
                : $prescreenTaskId);
        $subjectType = is_string($request['subject_type'] ?? null) && $request['subject_type'] !== ''
            ? $request['subject_type']
            : 'mod_prescreen_fork';
        $initiatedBy = $request['initiated_by'] ?? null;

        $handle = $this->runner->run(request: new AgentRunRequest(
            agentCode: AgentCode::Crisis->value,
            schoolId: $schoolId,
            input: [
                'body' => $body,
                'age_band' => $request['age_band'] ?? 'child',
                'surface' => $request['surface'] ?? null,
                'prescreen_task_id' => $prescreenTaskId,
            ],
            subjectType: $subjectType,
            subjectId: $subjectId,
            studentId: $studentId,
            initiatedBy: is_string($initiatedBy) ? $initiatedBy : null,
        ));

        $detection = $this->crisisParser->parse(output: $this->tasks->output(taskId: $handle->taskId) ?? []);
        if (! $detection->detected) {
            return;
        }

        $sourceType = $this->sources->resolve(request: $request);
        $this->reporter->report(data: new CrisisReportData(
            studentId: $studentId,
            schoolId: $schoolId,
            triggerSource: 'prescreen_fork',
            category: $detection->category,
            actionTaken: 'notify_staff',
            transcriptFragment: $detection->excerpt ?? $body,
            confidence: $detection->confidence,
            sourceType: $sourceType->value,
            sourceRef: $this->sources->resolveRef(request: $request),
            aiTaskId: $handle->taskId,
        ));
    }

    /** @param array<string, mixed> $output */
    private function hasCrisisRisk(array $output): bool
    {
        $labels = $output['labels'] ?? null;
        if (is_array($labels) && in_array('crisis_risk', $labels, true)) {
            return true;
        }

        $riskTag = $output['risk_tag'] ?? $output['risk_label'] ?? null;

        return is_string($riskTag) && str_contains(strtolower($riskTag), 'crisis');
    }
}

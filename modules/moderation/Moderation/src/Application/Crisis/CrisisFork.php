<?php

declare(strict_types=1);

namespace Moderation\Application\Crisis;

use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentRunRequest;
use Moderation\Application\Ports\Ai\AgentTaskReader;
use Moderation\Application\Ports\Ai\CrisisDetectionParser;
use Moderation\Application\Ports\Ai\CrisisReportData;
use Moderation\Application\Ports\Ai\CrisisReporter;
use Moderation\Application\Ports\Ai\AgentCode;
use Illuminate\Support\Facades\Log;
use LogicException;
use Moderation\Domain\Events\ModerationCrisisForkFailed;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Throwable;

final readonly class CrisisFork
{
    public function __construct(
        private AgentRunner|false|null $runner = null,
        private AgentTaskReader|false|null $tasks = null,
        private CrisisDetectionParser|false|null $crisisParser = null,
        private CrisisReporter|false|null $reporter = null,
        private CrisisSourceResolver|false|null $sources = null,
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $prescreenOutput
     */
    public function maybeForkFromPrescreen(array $request, array $prescreenOutput, string $prescreenTaskId): void
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.crisis.crisisfork.maybeForkFromPrescreen');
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

            \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish(new ModerationCrisisForkFailed(
                tenant: \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
                registry: \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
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
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.crisis.crisisfork.forkFromPrescreen');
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

        $handle = \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->runner, \Moderation\Application\Ports\Ai\AgentRunner::class)->run(request: new AgentRunRequest(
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

        $detection = \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->crisisParser, \Moderation\Application\Ports\Ai\CrisisDetectionParser::class)->parse(output: \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->tasks, \Moderation\Application\Ports\Ai\AgentTaskReader::class)->output(taskId: $handle->taskId) ?? []);
        if (! $detection->detected) {
            return;
        }

        $sourceType = \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->sources, \Moderation\Application\Crisis\CrisisSourceResolver::class)->resolve(request: $request);
        \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->reporter, \Moderation\Application\Ports\Ai\CrisisReporter::class)->report(data: new CrisisReportData(
            studentId: $studentId,
            schoolId: $schoolId,
            triggerSource: 'prescreen_fork',
            category: $detection->category,
            actionTaken: 'notify_staff',
            transcriptFragment: $detection->excerpt ?? $body,
            confidence: $detection->confidence,
            sourceType: $sourceType->value,
            sourceRef: \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->sources, \Moderation\Application\Crisis\CrisisSourceResolver::class)->resolveRef(request: $request),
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

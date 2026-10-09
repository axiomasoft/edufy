<?php

declare(strict_types=1);

namespace Moderation\Application\Prescreen;

use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentRunRequest;
use Moderation\Application\Ports\Ai\AgentCode;
use Moderation\Application\Ports\Commerce\EntitlementPort;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Moderation\Application\Crisis\CrisisFork;
use Moderation\Contracts\PrescreenGate;
use Throwable;

final readonly class PrescreenAdapter implements PrescreenGate
{
    /** @var list<string> */
    private const AGE_BANDS = ['child', 'teen', 'adult', 'unknown'];

    public function __construct(
        private VerdictMapper|false|null $mapper = null,
        private HeldWithoutCase|false|null $heldWithoutCase = null,
        private AgentRunner|false|null $runner = null,
        private EntitlementPort|false|null $entitlements = null,
        private PrescreenVerdictExtractor|false|null $extractor = null,
        private CrisisFork|false|null $crisisFork = null,
    ) {}

    public function screen(array $request): array
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.prescreen.prescreenadapter.screen');
        if (! isset($request['age_band']) || ! is_string($request['age_band']) || ! in_array($request['age_band'], self::AGE_BANDS, true)) {
            throw ValidationException::withMessages(['age_band' => ['age_band must be child, teen, adult, or unknown.']]);
        }

        $originalBody = is_string($request['body'] ?? null) ? $request['body'] : '';
        $schoolId = $request['school_id'] ?? null;
        if (! is_string($schoolId) || ! Str::isUuid($schoolId)) {
            throw ValidationException::withMessages(['school_id' => ['school_id uuid is required.']]);
        }

        if (! \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->entitlements, \Moderation\Application\Ports\Commerce\EntitlementPort::class)->isAgentEnabled(schoolId: $schoolId, agentCode: AgentCode::Moderation->value)) {
            return \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->heldWithoutCase, \Moderation\Application\Prescreen\HeldWithoutCase::class)->enqueue(request: [
                ...$request,
                'original_body' => $originalBody,
                'request_id' => $request['request_id'] ?? (string) Str::uuid7(),
            ]);
        }

        try {
            $input = [
                'version' => '1.2',
                'body' => $originalBody,
                'age_band' => $request['age_band'],
                'surface' => $request['surface'] ?? null,
                'actor_id' => $request['actor_id'] ?? null,
            ];
            $subjectType = $request['subject_type'] ?? null;
            $subjectId = $request['subject_id'] ?? null;
            $initiatedBy = $request['initiated_by'] ?? null;
            $handle = \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->runner, \Moderation\Application\Ports\Ai\AgentRunner::class)->run(request: new AgentRunRequest(
                agentCode: AgentCode::Moderation->value,
                schoolId: $schoolId,
                input: $input,
                subjectType: is_string($subjectType) ? $subjectType : null,
                subjectId: is_string($subjectId) ? $subjectId : null,
                initiatedBy: is_string($initiatedBy) ? $initiatedBy : null,
            ));
            $output = \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->extractor, \Moderation\Application\Prescreen\PrescreenVerdictExtractor::class)->extract(taskId: $handle->taskId, input: $input);
            $verdict = $output['verdict'] ?? null;
            \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->mapper, \Moderation\Application\Prescreen\VerdictMapper::class)->assertKnownVerdict(verdict: is_string($verdict) ? $verdict : null);
            \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->crisisFork, \Moderation\Application\Crisis\CrisisFork::class)->maybeForkFromPrescreen(
                request: $request,
                prescreenOutput: $output,
                prescreenTaskId: $handle->taskId,
            );

            $mapped = \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->mapper, \Moderation\Application\Prescreen\VerdictMapper::class)->mapSync(response: [
                'verdict' => $verdict ?? 'hold',
                'content_out' => $output['content_out'] ?? null,
                'case_id' => $output['case_id'] ?? null,
                'reasons' => $output['reasons'] ?? null,
            ], originalBody: $originalBody);

            $requestId = $output['request_id'] ?? ($request['request_id'] ?? null);

            return is_string($requestId) ? [...$mapped, 'request_id' => $requestId] : $mapped;
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            return \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->heldWithoutCase, \Moderation\Application\Prescreen\HeldWithoutCase::class)->enqueue(request: [
                ...$request,
                'original_body' => $originalBody,
                'request_id' => $request['request_id'] ?? (string) Str::uuid7(),
            ]);
        }
    }

    public function resolveHeld(array $resolution): array
    {
        $originalBody = is_string($resolution['original_body'] ?? null) ? $resolution['original_body'] : '';

        return \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->mapper, \Moderation\Application\Prescreen\VerdictMapper::class)->mapResolution(resolution: $resolution, originalBody: $originalBody);
    }
}

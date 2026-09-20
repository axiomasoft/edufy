<?php

declare(strict_types=1);

namespace Moderation\Application\Prescreen;

use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Domain\Enums\AgentCode;
use Billing\Contracts\EntitlementPort;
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
        private VerdictMapper $mapper,
        private HeldWithoutCase $heldWithoutCase,
        private AgentRunner $runner,
        private EntitlementPort $entitlements,
        private PrescreenVerdictExtractor $extractor,
        private CrisisFork $crisisFork,
    ) {}

    public function screen(array $request): array
    {
        if (! isset($request['age_band']) || ! is_string($request['age_band']) || ! in_array($request['age_band'], self::AGE_BANDS, true)) {
            throw ValidationException::withMessages(['age_band' => ['age_band must be child, teen, adult, or unknown.']]);
        }

        $originalBody = is_string($request['body'] ?? null) ? $request['body'] : '';
        $schoolId = $request['school_id'] ?? null;
        if (! is_string($schoolId) || ! Str::isUuid($schoolId)) {
            throw ValidationException::withMessages(['school_id' => ['school_id uuid is required.']]);
        }

        if (! $this->entitlements->isAgentEnabled(schoolId: $schoolId, agentCode: AgentCode::Moderation->value)) {
            return $this->heldWithoutCase->enqueue(request: [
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
            $handle = $this->runner->run(request: new AgentRunRequest(
                agentCode: AgentCode::Moderation->value,
                schoolId: $schoolId,
                input: $input,
                subjectType: is_string($subjectType) ? $subjectType : null,
                subjectId: is_string($subjectId) ? $subjectId : null,
                initiatedBy: is_string($initiatedBy) ? $initiatedBy : null,
            ));
            $output = $this->extractor->extract(taskId: $handle->taskId, input: $input);
            $verdict = $output['verdict'] ?? null;
            $this->mapper->assertKnownVerdict(verdict: is_string($verdict) ? $verdict : null);
            $this->crisisFork->maybeForkFromPrescreen(
                request: $request,
                prescreenOutput: $output,
                prescreenTaskId: $handle->taskId,
            );

            $mapped = $this->mapper->mapSync(response: [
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
            return $this->heldWithoutCase->enqueue(request: [
                ...$request,
                'original_body' => $originalBody,
                'request_id' => $request['request_id'] ?? (string) Str::uuid7(),
            ]);
        }
    }

    public function resolveHeld(array $resolution): array
    {
        $originalBody = is_string($resolution['original_body'] ?? null) ? $resolution['original_body'] : '';

        return $this->mapper->mapResolution(resolution: $resolution, originalBody: $originalBody);
    }
}

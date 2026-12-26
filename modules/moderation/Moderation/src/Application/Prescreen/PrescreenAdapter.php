<?php

declare(strict_types=1);

namespace Moderation\Application\Prescreen;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Moderation\Application\Crisis\CrisisFork;
use Moderation\Application\Ports\Ai\AgentCode;
use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentRunRequest;
use Moderation\Application\Ports\Commerce\EntitlementPort;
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
        RuntimeOwnerAdmission::requireFor('moderation.application.prescreen.prescreenadapter.screen', 'moderation');
        if (! isset($request['age_band']) || ! is_string($request['age_band']) || ! in_array($request['age_band'], self::AGE_BANDS, true)) {
            throw ValidationException::withMessages(['age_band' => ['age_band must be child, teen, adult, or unknown.']]);
        }

        $originalBody = is_string($request['body'] ?? null) ? $request['body'] : '';
        $schoolId = $request['school_id'] ?? null;
        if (! is_string($schoolId) || ! Str::isUuid($schoolId)) {
            throw ValidationException::withMessages(['school_id' => ['school_id uuid is required.']]);
        }

        if (DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('Prescreen collaborators require no caller transaction.');
        }
        // Unknown age is a minor contour even when the caller omitted/misclassified
        // the surface. Preserve the human alert when the optional provider is absent.
        $request['minor_surface'] = ($request['minor_surface'] ?? true) === true || $request['age_band'] !== 'adult';

        if (! $this->agentEnabled(schoolId: $schoolId)) {
            return $this->hold($request, $originalBody);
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
            $handle = RuntimeOwnerAdmission::resolveCollaborator($this->runner, AgentRunner::class)->run(request: new AgentRunRequest(
                agentCode: AgentCode::Moderation->value,
                schoolId: $schoolId,
                input: $input,
                subjectType: is_string($subjectType) ? $subjectType : null,
                subjectId: is_string($subjectId) ? $subjectId : ($request['request_id'] ?? null),
                initiatedBy: is_string($initiatedBy) ? $initiatedBy : null,
            ));
            $output = RuntimeOwnerAdmission::resolveCollaborator($this->extractor, PrescreenVerdictExtractor::class)->extract(taskId: $handle->taskId, input: $input);
            $verdict = $output['verdict'] ?? null;
            RuntimeOwnerAdmission::resolveCollaborator($this->mapper, VerdictMapper::class)->assertKnownVerdict(verdict: is_string($verdict) ? $verdict : null);
            RuntimeOwnerAdmission::resolveCollaborator($this->crisisFork, CrisisFork::class)->maybeForkFromPrescreen(
                request: $request,
                prescreenOutput: $output,
                prescreenTaskId: $handle->taskId,
            );

            $mapped = RuntimeOwnerAdmission::resolveCollaborator($this->mapper, VerdictMapper::class)->mapSync(response: [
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
            return $this->hold($request, $originalBody);
        }
    }

    /** @param array<string, mixed> $request */
    private function hold(array $request, string $originalBody): array
    {
        if (($request['defer_local_hold'] ?? false) === true) {
            return ['state' => 'held', 'unconfigured' => true];
        }

        return RuntimeOwnerAdmission::resolveCollaborator($this->heldWithoutCase, HeldWithoutCase::class)->enqueue(request: [
            ...$request,
            'original_body' => $originalBody,
            'request_id' => $request['request_id'] ?? (string) Str::uuid7(),
        ]);
    }

    /**
     * the AI agent is optional (commerce entitlement). An unavailable commerce owner is "not enabled", so the
     * mandatory gate still answers: the content is held for the human queue instead of failing the request.
     */
    private function agentEnabled(string $schoolId): bool
    {
        try {
            return RuntimeOwnerAdmission::resolveCollaborator($this->entitlements, EntitlementPort::class)->isAgentEnabled(schoolId: $schoolId, agentCode: AgentCode::Moderation->value);
        } catch (CapabilityUnavailable) {
            return false;
        }
    }

    public function resolveHeld(array $resolution): array
    {
        $originalBody = is_string($resolution['original_body'] ?? null) ? $resolution['original_body'] : '';

        return RuntimeOwnerAdmission::resolveCollaborator($this->mapper, VerdictMapper::class)->mapResolution(resolution: $resolution, originalBody: $originalBody);
    }
}

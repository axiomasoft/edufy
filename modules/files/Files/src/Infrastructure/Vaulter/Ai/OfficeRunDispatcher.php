<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Ai;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Data\CallContext as AiCallContext;
use Vaulter\Ai\Core\Data\OfficeRun;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Protocol\WireErrorMapper;

final readonly class OfficeRunDispatcher
{
    public function __construct(
        private HostPolicy $policy,
        private FilesRunDelegationCredentialProvider $delegationProvider,
        private VaulterAiTurnAttemptStore $turnAttempts,
        private OfficeRunQueueDispatcher $queueDispatcher,
    ) {}

    /**
     * @return array{delegation_id: string, turn_seq: int, queued: true}
     */
    public function dispatch(
        AiCallContext $context,
        OfficeRun $run,
        #[SensitiveParameter] string $liveSchoolSourceCredential,
        int $ttlSeconds = FilesRunDelegationCredentialProvider::MAX_TTL_SECONDS,
    ): array {
        $profile = $this->policy->profile($context);
        if (EdufyResumableOfficeExecutor::isRevokedEntitlement($profile)) {
            throw OfficeException::preconditionFailed('vaulter_ai.entitlement_revoked');
        }

        if ($run->effectiveSubject !== $context->effectiveSubject || $run->projectScope !== $context->projectScope
            || $run->tenantId !== $context->tenantId || $run->runId === '' || $run->sourceEventId === '') {
            throw OfficeException::invalidInput('vaulter_ai.invalid_run_for_dispatch');
        }

        $schoolId = is_string($context->attributes['school_id'] ?? null) && $context->attributes['school_id'] !== ''
            ? $context->attributes['school_id']
            : $context->tenantId;
        $actorId = self::extractActorUuid($context->effectiveSubject);

        $record = $this->delegationProvider->mintForHttpDispatch(
            tenantId: $context->tenantId,
            runId: $run->runId,
            schoolId: $schoolId,
            actorId: $actorId,
            liveSchoolSourceCredential: $liveSchoolSourceCredential,
            ttlSeconds: $ttlSeconds,
        );

        $this->turnAttempts->rememberContext($context, $run->runId);
        $turnSeq = $this->turnAttempts->allocateOrGetTurnSeq($context->tenantId, $run->runId, $run->sourceEventId);
        // A broker acknowledgement can be lost after publication. A retry reuses the grant and turn.
        $this->queueDispatcher->enqueueResume($context->tenantId, $run->runId);

        return [
            'delegation_id' => $record->delegationId,
            'turn_seq' => $turnSeq,
            'queued' => true,
        ];
    }

    public static function extractActorUuid(string $effectiveSubject): string
    {
        $trimmed = trim($effectiveSubject);

        return str_starts_with(strtolower($trimmed), 'user:')
            ? substr($trimmed, 5)
            : $trimmed;
    }
}

/** The API creates a durable run. The workspace resume action reuses its original source identity. */
final readonly class OfficeRunHttpController
{
    public function __construct(
        private CallContextResolver $contexts,
        private Runs $runs,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $input = $request->validate(['source_event_id' => 'required|uuid', 'prompt' => 'required|string|max:16384']);

        return $this->enqueue($this->contexts->resolve($request), $input);
    }

    public function handle(Request $request, \Closure $next): Response
    {
        $context = $this->contexts->resolve($request);
        $run = $context === null ? null : $this->runs->findInScope($context, (string) $request->route('id'));
        if ($run?->channel !== EdufyResumableOfficeExecutor::KEY) {
            return $next($request);
        }
        abort_unless($run->effectiveSubject === $context->effectiveSubject, 403);
        abort_unless($context->profile === ($run->input['profile'] ?? $context->profile), 403);

        return $this->enqueue($context, ['run_id' => $run->runId, 'source_event_id' => $run->sourceEventId]);
    }

    private function enqueue(?AiCallContext $context, array $payload): JsonResponse
    {
        try {
            $run = app(EdufyResumableOfficeExecutor::class)->dispatchHttp($context ?? throw OfficeException::authenticationRequired(), $payload);
        } catch (OfficeException $failure) {
            $mapper = app(WireErrorMapper::class);
            $response = $mapper->toResponse(OfficeOperation::Status, $failure->errorCode, 1);

            return response()->json(['error' => $failure->errorCode->value], $mapper->httpStatus($response));
        }

        return response()->json(['data' => ['run_id' => $run->runId, 'state' => $run->state]], 202);
    }
}

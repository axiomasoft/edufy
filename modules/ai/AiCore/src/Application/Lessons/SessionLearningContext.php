<?php

declare(strict_types=1);

namespace AiCore\Application\Lessons;

use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Domain\Lessons\LearningContext;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\SessionControl;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Outcome;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** School self-study context only. No actor-id authentication, technical session or model work. */
final readonly class SessionLearningContext
{
    private const array BINDING = ['student_id', 'school_id', 'initiated_by', 'class_id',
        'discipline_id', 'kb_topic_id', 'cnt_module_id'];

    public function __construct(private TenantContext $tenant, private SchoolMembershipReader $memberships,
        private ConsentService $consents, private ?PrincipalClient $principals) {}

    /** @return array{revision:int,context:?LearningContext} */
    public function read(string $sessionId, ?string $credential): array
    {
        [$scope, $binding, $expires] = $this->authorize($sessionId, $credential);
        $session = AiSession::query()->whereKey($sessionId)->firstOrFail();
        $this->assertCurrent($scope, $binding, $expires, $session);

        return $this->value($session);
    }

    /** @return array{revision:int,context:?LearningContext} */
    public function update(string $sessionId, ?string $credential, int $expectedRevision, LearningContext $context): array
    {
        if ($expectedRevision < 0) {
            throw new InvalidArgumentException('Learning context revision must be nonnegative.');
        }
        [$scope, $binding, $expires] = $this->authorize($sessionId, $credential);

        try {
            return DB::transaction(function () use ($scope, $binding, $expires, $sessionId, $expectedRevision, $context): array {
                $session = AiSession::query()->whereKey($sessionId)->lockForUpdate()->firstOrFail();
                $this->assertCurrent($scope, $binding, $expires, $session);
                if ($session->status !== AiSessionStatus::Active || $session->closure_operation_id !== null) {
                    throw new LogicException('Learning context requires an active session.');
                }
                if ($session->learning_context_revision !== $expectedRevision) {
                    throw new LogicException('Learning context revision conflict.');
                }
                if ($session->learning_context != $context->toArray()) {
                    $session->forceFill(['learning_context' => $context->toArray(),
                        'learning_context_revision' => $expectedRevision + 1])->save();
                }

                return $this->value($session);
            });
        } catch (QueryException) {
            // QueryException includes SQL bindings, including the private goal/checkpoint text.
            // The caller must read the current revision; a failed reply is not permission to overwrite it.
            throw new CapabilityUnavailable('ai.learning_context', 'ai', 'persistence_outcome_unavailable');
        }
    }

    /** @return array{TenantKey,array<string,mixed>,DateTimeImmutable} */
    private function authorize(string $sessionId, ?string $credential): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Learning context requires owner observations outside a database transaction.');
        }
        $scope = $this->tenant->key();
        if ($scope->type !== 'school' || $scope->id === null || ! Str::isUuid($sessionId)
            || $credential === null || $credential === '') {
            throw new AuthorizationException('AI_LEARNING_CONTEXT_PRINCIPAL_REQUIRED');
        }
        if ($this->principals === null) {
            throw new CapabilityUnavailable('ai.learning_context', 'identity', 'identity_unavailable');
        }
        $call = $this->principals->validate('ai', new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'],
            actorCredential: $credential));
        if ($call->unreachable || $call->outcome === Outcome::Unknown) {
            throw new CapabilityUnavailable('ai.learning_context', 'identity', 'identity_unavailable');
        }
        $facts = $call->facts;
        $expires = is_string($facts['expires_at'] ?? null)
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $facts['expires_at'], new \DateTimeZone('UTC')) : false;
        if ($call->denied() || ! is_array($facts) || ! is_string($facts['account_id'] ?? null)
            || ! Str::isUuid($facts['account_id']) || ! is_int($facts['session_revision'] ?? null)
            || ! is_int($facts['principal_revision'] ?? null) || $facts['session_revision'] < 0 || $facts['principal_revision'] < 0
            || ! $expires || $expires->format('Y-m-d\TH:i:s\Z') !== $facts['expires_at']
            || $expires <= new DateTimeImmutable || array_key_exists('school_id', $facts) || array_key_exists('operation', $facts)) {
            throw new AuthorizationException('AI_LEARNING_CONTEXT_PRINCIPAL_REQUIRED');
        }
        $this->tenant->assertKey($scope);
        // Authorization may inspect binding refs, never the saved private learning text.
        $session = AiSession::query()->select(['id', ...self::BINDING])->whereKey($sessionId)->firstOrFail();
        if (! SessionControl::allows($facts['account_id'], $session->toArray()) || $session->student_id !== $facts['account_id']
            || $session->school_id !== $scope->id) {
            throw new AuthorizationException('AI_LEARNING_CONTEXT_SELF_SESSION_REQUIRED');
        }
        $binding = $session->only(self::BINDING);
        if (! $this->memberships->inSchool($session->student_id, $scope->id)->student) {
            throw new AuthorizationException('AI_LEARNING_CONTEXT_CURRENT_STUDENT_REQUIRED');
        }
        $consent = $this->consents->current($session->student_id, 'personal_data', ConsentScope::School, $scope->id);
        if ($consent === null || ! $consent->granted || $consent->studentId !== $session->student_id
            || $consent->schoolId !== $scope->id || $consent->type !== 'personal_data') {
            throw new AuthorizationException('AI_LEARNING_CONTEXT_CURRENT_CONSENT_REQUIRED');
        }

        return [$scope, $binding, $expires];
    }

    /** @param array<string,mixed> $binding */
    private function assertCurrent(TenantKey $scope, array $binding, DateTimeImmutable $expires, AiSession $session): void
    {
        $this->tenant->assertKey($scope);
        if ($expires <= new DateTimeImmutable || $session->only(self::BINDING) !== $binding) {
            throw new AuthorizationException('AI_LEARNING_CONTEXT_STALE_AUTHORITY');
        }
    }

    /** @return array{revision:int,context:?LearningContext} */
    private function value(AiSession $session): array
    {
        return ['revision' => $session->learning_context_revision,
            'context' => $session->learning_context === null ? null : LearningContext::fromArray($session->learning_context)];
    }
}

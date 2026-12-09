<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use Billing\Contracts\Segments\VerifiedAuthorPort;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Closure;
use DateTimeImmutable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use LogicException;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ExplainAccess;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\EvidenceOutcome;
use Throwable;

final class EdufyAuthorityVerifier implements AuthorityVerifier
{
    private ?CommandIdentity $command = null;

    /** @var array<string, AuthorityProof> */
    private array $explanationProofs = [];

    private const string SCHOOL_AI_LESSON_PERMISSION = 'app.ai.lesson.use';

    /** @param Closure(string): WireClient $ownerClient */
    public function __construct(
        private readonly Closure $ownerClient,
        private readonly VerifiedAuthorPort $tutors,
        private readonly EdufyCoverageEvidence $coverage,
    ) {}

    /** The pinned verifier SPI supplies an operation key, while Quotas also requires its input digest. */
    public function forCommand(CommandIdentity $identity, callable $prepare): mixed
    {
        if ($this->command !== null) {
            throw new LogicException('Authority preparation must bind a single command identity.');
        }
        $this->command = $identity;
        try {
            return $prepare();
        } finally {
            $this->command = null;
        }
    }

    public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
    {
        $prepared = $this->explanationProofs[$action] ?? null;
        if ($prepared !== null && AuthorityHeads::binds($prepared, $query, $action, $operationKey)) {
            return $prepared;
        }
        EdufyDispatchEgress::assertTx0();
        try {
            $evidence = match ($query->serviceContext) {
                'school_lesson' => $this->schoolLesson($query, $action),
                'home_homework' => $this->homeHomework($query, $action),
                'tutor_workspace' => $this->tutorWorkspace($query, $action),
                default => [$this->deny($query, $action)],
            };
        } catch (Throwable $error) {
            $outcome = $error instanceof WireException && $error->error === ErrorCode::Forbidden
                ? EvidenceOutcome::Deny : EvidenceOutcome::Unavailable;
            $evidence = [$this->deny($query, $action, $outcome)];
        }

        $command = $this->command;
        if ($command !== null && $operationKey === $command->operationKey && $action === $command->kind
            && $query->space->key() === $command->space->key()) {
            $evidence = array_map(static fn (AuthorityEvidence $item): AuthorityEvidence => new AuthorityEvidence(
                $item->authorityRef, $item->streamScopeRef, $item->subjectScopeRef, $item->expectedEpoch,
                $item->minimumSourceSeq, $item->checkedAt, $item->validUntil, $item->scope, $item->outcome, $command->inputDigest,
            ), $evidence);
        }

        return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, $evidence);
    }

    /** Read the ministry view with live authority acquired before ExplainAccess opens its snapshot. */
    public function explainForMinistry(AccessQuery $query, Ref $viewer, Ref $ministry): CoverageDecision
    {
        EdufyDispatchEgress::assertTx0();
        $school = $query->beneficiary->type === 'school' ? $query->beneficiary : $query->seller;
        $grants = config('commerce.wire.billing_profile_grants.'.$viewer->externalId, []);
        if ($query->serviceContext !== 'school_lesson' || $school?->type !== 'school' || $ministry->type !== 'ministry'
            || ! array_any($grants, static fn (array $grant): bool =>
                ($grant['scope'] ?? null) === 'ministry' && ($grant['id'] ?? null) === $ministry->externalId
                && in_array($grant['role'] ?? null, ['ministry_official', 'ministry_finance_officer'], true))) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $this->activeAccount($viewer->externalId);
        $profile = $this->schoolProfile($school->externalId);
        if ($profile['billing_mode'] === 'self_pay' || $profile['ministry_id'] !== $ministry->externalId) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $jurisdiction = $this->verifyMinistryDelegation($school->externalId, $ministry->externalId);
        $viewerQuery = new AccessQuery($query->space, $viewer, $query->beneficiary, $query->featureKey, $query->serviceContext);
        $proofs = [DecideAccess::ACTION => $this->verify($query, DecideAccess::ACTION)];
        foreach ([ExplainAccess::ACTION, ExplainAccess::DETAILS, ExplainAccess::FUNDING, ExplainAccess::EVIDENCE] as $action) {
            $evidence = $action === ExplainAccess::ACTION
                ? $this->coverage->attest($viewerQuery, $action, 'jurisdiction', $school, $school, $jurisdiction['revision'], true)
                : $this->deny($viewerQuery, $action);
            $proofs[$action] = new AuthorityProof($action, $viewer, $query->beneficiary, $query->serviceContext, null, [$evidence]);
        }

        $this->explanationProofs = $proofs;
        try {
            return app(ExplainAccess::class)->explain(new AccessQuery(
                $query->space, $query->actor, $query->beneficiary, $query->featureKey, $query->serviceContext,
                $query->effectiveAt, $query->knownAt, $query->knownEpoch, viewer: $viewer, environment: $query->environment,
                coveragePath: $query->coveragePath,
            ));
        } finally {
            $this->explanationProofs = [];
        }
    }

    public function schoolProfile(string $schoolId): array
    {
        $profile = $this->ownerResult('school', 'billing_profile.read', ['school_id' => $schoolId], $schoolId);
        $allowedModes = match ($profile['ownership_kind'] ?? null) {
            'public_municipal', 'public_regional', 'public_federal' => ['ministry_delegated', 'delegated_plus_topup'],
            'autonomous' => ['ministry_delegated', 'delegated_plus_topup', 'self_pay'],
            'private' => ['self_pay'],
            default => [],
        };
        if (($profile['school_id'] ?? null) !== $schoolId
            || ($profile['billing_classification_status'] ?? null) !== 'classified'
            || ($profile['is_active'] ?? null) !== true
            || ! self::revision($profile['billing_profile_revision'] ?? null, 1)
            || ! in_array($profile['billing_mode'] ?? null, $allowedModes, true)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $profile;
    }

    private function schoolLesson(AccessQuery $query, string $action): array
    {
        $school = $query->beneficiary->type === 'school' ? $query->beneficiary : $query->seller;
        if ($school?->type !== 'school' || ! Str::isUuid($school->externalId)
            || ! in_array($query->beneficiary->type, ['school', 'student'], true)) {
            return [$this->deny($query, $action)];
        }
        $schoolId = $school->externalId;
        if ($query->actor->type === 'service') {
            $feature = match ($query->actor->externalId) {
                'public' => 'platform.school_portal',
                'school' => 'platform.school_crm',
                default => null,
            };

            return $query->beneficiary->type === 'school' && $query->featureKey === $feature && $action === DecideAccess::ACTION
                ? $this->schoolBillingEvidence($query, $action, $school)
                : [$this->deny($query, $action)];
        }
        $actorId = $query->actor->externalId;
        if (! $this->verifySchoolRole($actorId, $schoolId)) {
            return [$this->deny($query, $action)];
        }

        $proofs = [$this->coverage->attest($query, $action, 'school_role', $school, $query->actor, 0, true)];
        if ($query->beneficiary->type === 'student') {
            $student = $query->beneficiary;
            // Capture the observation before calling the owner so an in-flight close wins.
            $revision = EnrollmentRevision::at(now(), closed: false);
            $enrollment = $this->ownerResult('school', 'enrollment.verify', [
                'school_id' => $schoolId,
                'student_ids' => [$student->externalId],
                'class_id' => null,
                'on_date' => null,
                'period' => null,
            ], $schoolId);
            $enrolled = array_any($enrollment['students'], static fn (array $row): bool =>
                $row['student_id'] === $student->externalId && $row['enrolled'] === true);
            $proofs[] = $this->coverage->attest($query, $action, 'enrollment', $school, $student, $revision, $enrolled);
        }

        return [...$proofs, ...$this->schoolBillingEvidence($query, $action, $school)];
    }

    private function schoolBillingEvidence(AccessQuery $query, string $action, Ref $school): array
    {
        $profile = $this->schoolProfile($school->externalId);
        $proofs = [$this->coverage->attest($query, $action, 'billing_profile', $school, $school,
            $profile['billing_profile_revision'], true)];
        if ($profile['billing_mode'] !== 'self_pay') {
            $jurisdiction = $this->verifyMinistryDelegation($school->externalId, $profile['ministry_id']);
            $proofs[] = $this->coverage->attest($query, $action, 'jurisdiction', $school, $school,
                $jurisdiction['revision'], true);
            $ministry = new Ref('edufy', 'ministry', $jurisdiction['authority_id']);
            $proofs[] = $this->coverage->attest($query, $action, 'ministry_delegation', $school, $ministry,
                $jurisdiction['revision'], true);
        }

        return $proofs;
    }

    private function verifySchoolRole(string $actorId, string $schoolId): bool
    {
        $result = $this->ownerResult('school', 'actor_context.resolve', [
            'actor_id' => $actorId,
            'school_id' => $schoolId,
            'permissions' => [self::SCHOOL_AI_LESSON_PERMISSION],
            'purpose' => 'authorization',
        ], $schoolId);

        $roles = array_column($result['roles'], 'role', 'permission');
        $role = $roles[self::SCHOOL_AI_LESSON_PERMISSION] ?? null;
        // The producer encodes the permission decision as a nullable role.
        $permissions = array_map(static fn (mixed $value): bool => is_string($value) && trim($value) !== '', $roles);

        return $result['actor_id'] === $actorId && is_string($result['decision_version']) && $result['decision_version'] !== ''
            && array_any($result['memberships'], static fn (array $row): bool => $row['school_id'] === $schoolId
                && ($row['student'] === true || ($row['staff'] === true && $row['staff_verified'] === true)))
            && ($permissions[self::SCHOOL_AI_LESSON_PERMISSION] ?? false) === true && is_string($role) && trim($role) !== '';
    }

    public function verifyMinistryDelegation(string $schoolId, ?string $expectedMinistryId): array
    {
        $jurisdiction = $this->ownerResult('government', 'jurisdictions.read', ['school_id' => $schoolId], $schoolId);
        if ($expectedMinistryId === null || $expectedMinistryId === ''
            || ($jurisdiction['authority_id'] ?? null) !== $expectedMinistryId
            || ! self::revision($jurisdiction['revision'] ?? null)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $jurisdiction;
    }

    private function homeHomework(AccessQuery $query, string $action): array
    {
        $student = $query->beneficiary;
        if ($student->type !== 'student') {
            return [$this->deny($query, $action)];
        }
        $actorId = $query->actor->externalId;
        $self = $student->externalId === $actorId;
        $payload = ['student_ids' => [$student->externalId]];
        if (! $self) {
            $payload['parent_id'] = $actorId;
        }
        $links = $this->ownerResult('identity', 'guardianship.read', $payload)['links'];
        $parents = [];
        foreach ($links as $link) {
            if ($link['student_id'] === $student->externalId && ($self || $link['parent_id'] === $actorId)) {
                $parents[$link['parent_id']] = true;
            }
        }
        if (count($parents) !== 1) {
            return [$this->deny($query, $action)];
        }

        return [$this->coverage->attest($query, $action, 'guardianship',
            new Ref('edufy', 'parent', array_key_first($parents)), $student, 0, true)];
    }

    private function tutorWorkspace(AccessQuery $query, string $action): array
    {
        $actorId = $query->actor->externalId;
        $account = $this->activeAccount($actorId);
        $age = $account['age'] ?? [];
        $allowed = $query->beneficiary->type === 'tutor' && $query->beneficiary->externalId === $actorId
            && ($age['minor'] ?? null) === false && is_int($age['years'] ?? null) && $age['years'] >= 18
            && is_string($age['band'] ?? null) && $age['band'] !== ''
            && $this->tutors->isVerifiedAuthorForUser($actorId);

        return [$this->coverage->attest($query, $action, 'tutor', $query->beneficiary, $query->actor, 0, $allowed)];
    }

    public function activeAccount(string $actorId): array
    {
        $result = $this->ownerResult('identity', 'principal.resolve', ['account_ids' => [$actorId]]);
        foreach ($result['accounts'] as $account) {
            if ($account['account_id'] === $actorId && $account['exists'] === true
                && $account['status'] === 'active' && $account['writable'] === true) {
                return $account;
            }
        }

        throw new WireException(ErrorCode::Forbidden);
    }

    public function actor(OperationRequest $request, ?string $schoolId = null): string
    {
        EdufyDispatchEgress::assertTx0();
        if ($request->actorCredential === null) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $principal = (new PrincipalClient(($this->ownerClient)('identity')))->validate('commerce', new CallContext(
            CallContext::uuid(), $request->correlationId,
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'],
            actorCredential: $request->actorCredential,
        ));
        $actor = $principal->facts['account_id'] ?? null;
        if ($principal->denied() || ! is_string($actor) || ! Str::isUuid($actor)
            || ($schoolId !== null && isset($principal->facts['school_id']) && $principal->facts['school_id'] !== $schoolId)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return strtolower($actor);
    }

    /** Scope authorization and actor binding run in the Wire command's Tx0 phase. */
    public function authorizeManagement(OperationRequest $request, ?Ref $resource, bool $read = false): string
    {
        if ($request->scope['owner'] !== 'commerce' || $request->scope['purpose'] !== substr($request->operation->id, 9)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $scope = $request->scope;
        $actor = $this->actor($request, $scope['type'] === 'school' ? $scope['id'] : null);
        if ($request->caller->service === 'admin' && $request->operation->id === 'commerce.payments.reconcile') {
            $grant = $this->ownerResult('identity', 'global_grants.evaluate', [
                'actor_id' => $actor, 'permission' => 'platform.administer', 'context' => ['platform_only' => true],
            ]);
            if (! in_array($scope['type'], ['school', 'ministry'], true) || ! Str::isUuid($scope['id'])
                || ($grant['allowed'] ?? null) !== true || ($grant['basis'] ?? null) !== 'platform_admin') {
                throw new WireException(ErrorCode::Forbidden);
            }
        }
        if ($scope['type'] === 'platform' && $scope['id'] === null && $this->activeAccount($actor)['platform_administrator'] === true) {
            return $actor;
        }

        if ($scope['id'] === null || ! in_array($scope['type'], ['school', 'ministry'], true)
            || ($resource !== null && ($resource->type !== $scope['type'] || $resource->externalId !== $scope['id']))) {
            throw new WireException(ErrorCode::Forbidden);
        }
        foreach (config('commerce.wire.billing_profile_grants.'.$actor, []) as $grant) {
            $roles = $scope['type'] === 'school' ? ['school_director', 'school_finance_admin'] : ['ministry_official', 'ministry_finance_officer'];
            if (($grant['scope'] ?? null) === $scope['type'] && ($grant['id'] ?? null) === $scope['id']
                && in_array($grant['role'] ?? null, $roles, true)
                && ($read || ! in_array($grant['role'], ['ministry_official'], true))) {
                return $actor;
            }
        }

        throw new WireException(ErrorCode::Forbidden);
    }

    private function ownerResult(string $owner, string $operation, array $payload, ?string $schoolId = null): array
    {
        EdufyDispatchEgress::assertTx0();
        $id = CallContext::uuid();
        $reply = ($this->ownerClient)($owner)->call(
            operationId: $owner.'.'.$operation,
            payload: $payload,
            context: new CallContext($id, $id, [
                'type' => $schoolId === null ? 'platform' : 'school',
                'owner' => $owner,
                'id' => $schoolId,
                'purpose' => $operation,
            ]),
        );
        $result = $reply->data['result'] ?? null;
        if (! $reply->ok() || $reply->pending() || ! is_array($result)) {
            throw new WireException(ErrorCode::Unavailable);
        }

        return $result;
    }

    private function deny(AccessQuery $query, string $action, EvidenceOutcome $outcome = EvidenceOutcome::Deny): AuthorityEvidence
    {
        $now = new DateTimeImmutable;

        return new AuthorityEvidence(new Ref('edufy', 'authority', 'context'), $query->beneficiary,
            $query->actor, 0, 0, $now, $now->modify('+60 seconds'), $action, $outcome);
    }

    private static function revision(mixed $revision, int $minimum = 0): bool
    {
        return is_int($revision) && $revision >= $minimum && $revision < intdiv(PHP_INT_MAX, 2);
    }
}

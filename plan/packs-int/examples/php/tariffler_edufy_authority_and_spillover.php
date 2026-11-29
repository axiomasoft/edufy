<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Server\AtomicIdempotencyRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\StoredOutcome;
use Edufy\Wire\Server\WireResponse;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use PDOException;
use RuntimeException;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Funding\MinorUnits;
use Throwable;
use WeakMap;

/**
 * Локальный read-порт профиля репетитора (`mkt_author_profiles`), проверяемого при `tutor_workspace` (B2 #18).
 */
interface TutorProfileStatusReader
{
    public function hasActiveVerifiedTutorProfile(string $actorUserId): bool;
}

/**
 * Проверка свежести локального `AuthorityHeads` на момент списания (B2 #19):
 * даже если outbox relay для `contingent.school_enrollment.closed` остановлен,
 * превышение `maxStalenessSeconds` (<= 60s) приводит к fail-closed отказу или прямому owner-чтению.
 */
interface AuthorityHeadFreshnessReader
{
    public function isFresh(string $authorityKind, string $scopeId, DateTimeImmutable $now, int $maxStalenessSeconds): bool;
}

/**
 * Эталон P6.1–P6.2 (v5.0; Audit A2 #7; Audit A3 #3; Audit A4 #2; Audit B2 #1, #18–#20; Audit B3 #3, #11; Audit B4 #4, #7, #8):
 * - `AiCreditsMeterDefinition` поставляется пакетом `axiomasoft/controllm-tariffler` (`packages/tariffler`, P4.6)
 *   и регистрируется через `$registrar->contributeSlot(MeterDefinition::class, 'controllm.ai_credits', AiCreditsMeterDefinition::class, priority: 0, key: 'ai.credits')`.
 * - `EdufyAuthorityVerifier`:
 *   1. `verifySchoolRole()`: ВСЕГДА передаёт явный не-null `$schoolId` (из `$query->beneficiary` типа `school` или
 *      `$query->seller` типа `school`; НИКОГДА `null`, даже для `beneficiary.type === 'student'` — т.к.
 *      `ActorContextHandlers.php:76` возвращает `role: null` при `school_id === null`!) в `school.actor_context.resolve`
 *      с `scope: ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => 'actor_context.resolve']`
 *      и `permissions: ['app.ai.lesson.use']` (НИКОГДА `'ai.use'`, т.к. `MembershipPermissionReader.php:21` требует префикс `'app.'`!);
 *      проверяет `actor_id === $actorId`, активное членство в школе И `$permissions['app.ai.lesson.use'] === true && is_string($role) && $role !== ''`!
 *   2. Вызывает `school.billing_profile.read` (НЕ `school.structure.read`!), читает реальное поле
 *      **`billing_classification_status === 'classified'`** (НЕ `classification_status`!), `billing_profile_revision >= 1`
 *      и явный `billing_mode` (`self_pay` | `ministry_delegated` | `delegated_plus_topup`), БЕЗ fallback на `self_pay`!
 *   3. `verifyMinistryDelegation()`: для делегированного режима вызывает реальный `government.jurisdictions.read`
 *      со строгим школьным scope **`scope: ['type' => 'school', 'owner' => 'government', 'id' => $schoolId, 'purpose' => 'jurisdictions.read']`**
 *      (1:1 с `ReferenceWireHandlers.php:49`!), читая **`authority_id`** и **`revision`** (`int >= 0`).
 *   4. Для `home_homework` вызывает реальный `identity.guardianship.read`, для `tutor_workspace` —
 *      `identity.principal.resolve` + активный верифицированный профиль репетитора.
 *   5. Для неизвестного `serviceContext`, отсутствующего `$schoolId` или неполных/протухших доказательств возвращает fail-closed `Deny` / `Unavailable`.
 */
final class EdufyAuthorityVerifier implements AuthorityVerifier
{
    public const string SCHOOL_AI_LESSON_PERMISSION = 'app.ai.lesson.use';

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    /** @var list<string> */
    private const array ALLOWED_BILLING_MODES = ['self_pay', 'ministry_delegated', 'delegated_plus_topup'];

    /** @var \Closure(): int */
    private readonly \Closure $transactionLevel;

    /**
     * @param  (\Closure(): int)|null  $transactionLevel
     */
    public function __construct(
        private readonly WireClient $governmentWire,
        private readonly WireClient $schoolWire,
        private readonly WireClient $identityWire,
        private readonly TutorProfileStatusReader $tutorProfiles,
        private readonly AuthorityHeadFreshnessReader $headFreshness,
        private readonly int $maxStalenessSeconds = 60,
        ?\Closure $transactionLevel = null,
    ) {
        $this->transactionLevel = $transactionLevel ?? static fn (): int => DB::connection()->transactionLevel();
    }

    /**
     * ВСЕГДА вызывается ДО открытия SQL-транзакции (Фаза 0 / prepare() из P4.2, P-3 guard).
     */
    public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
    {
        if (($this->transactionLevel)() > 0) {
            throw new LogicException('EdufyAuthorityVerifier::verify() must execute outside any SQL transaction (P-3).');
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $validUntil = $now->modify('+'.$this->maxStalenessSeconds.' seconds');
        $evidences = [];

        if ($query->serviceContext === 'school_lesson') {
            $evidences = $this->verifySchoolLesson($query, $action, $now, $validUntil);
        } elseif ($query->serviceContext === 'home_homework') {
            $evidences = $this->verifyHomeHomework($query, $action, $now, $validUntil);
        } elseif ($query->serviceContext === 'tutor_workspace') {
            $evidences = $this->verifyTutorWorkspace($query, $action, $now, $validUntil);
        } else {
            // Неизвестный service_context всегда отклоняется fail-closed (S22).
            $evidences[] = new AuthorityEvidence(
                authorityRef: new Ref('edufy', 'authority', 'context_guard'),
                streamScopeRef: $query->beneficiary,
                subjectScopeRef: $query->actor,
                expectedEpoch: 0,
                minimumSourceSeq: 0,
                checkedAt: $now,
                validUntil: $validUntil,
                scope: $action,
                outcome: EvidenceOutcome::Deny,
                digest: null,
            );
        }

        return new AuthorityProof(
            action: $action,
            actor: $query->actor,
            beneficiary: $query->beneficiary,
            context: $query->serviceContext,
            operationKey: $operationKey,
            evidences: $evidences,
        );
    }

    /** @return list<AuthorityEvidence> */
    private function verifySchoolLesson(
        AccessQuery $query,
        string $action,
        DateTimeImmutable $now,
        DateTimeImmutable $validUntil,
    ): array {
        $evidences = [];
        $actorId = strtolower($query->actor->externalId);

        // Audit A4 #2: для school_lesson ВСЕГДА требуется явный не-null UUID школы (из beneficiary или seller,
        // проброшенный из account_ref = "school:<uuid>"). НИКОГДА не отправлять school_id = null!
        $schoolId = $this->resolveExplicitSchoolId($query);
        if ($schoolId === null) {
            return [
                $this->failEvidence('school_actor_context', $query->beneficiary, $query->actor, $action, $now, $validUntil, EvidenceOutcome::Deny),
            ];
        }

        // 1a. verifySchoolRole(): явный не-null $schoolId + ['app.ai.lesson.use'] (Audit A4 #2, B4 #7).
        $roleEvidence = $this->verifySchoolRole($actorId, $schoolId, $query->actor, $action, $now, $validUntil);
        $evidences[] = $roleEvidence;
        if ($roleEvidence->outcome !== EvidenceOutcome::Allow) {
            return $evidences;
        }

        // 1b. Для beneficiary=student проверяем живое зачисление через school.enrollment.verify
        // (доказывает активность даже если outbox-доставка `contingent.school_enrollment.closed` задержана, B2 #19!).
        if ($query->beneficiary->type === 'student') {
            $studentId = strtolower($query->beneficiary->externalId);
            $enrollResult = $this->schoolWire->call(
                'school.enrollment.verify',
                [
                    'school_id' => $schoolId,
                    'student_ids' => [$studentId],
                ],
                new CallContext(
                    operationId: CallContext::uuid(),
                    correlationId: CallContext::uuid(),
                    scope: ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => 'enrollment.verify'],
                ),
            );

            $enrollOk = $enrollResult->ok() && is_array($enrollResult->data) && is_array($enrollResult->data['result']['students'] ?? null);
            $enrolled = false;
            if ($enrollOk) {
                foreach ($enrollResult->data['result']['students'] as $row) {
                    if (is_array($row) && strtolower((string) ($row['student_id'] ?? '')) === $studentId && ($row['enrolled'] ?? false) === true) {
                        $enrolled = true;
                        break;
                    }
                }
            }

            $headFresh = $this->headFreshness->isFresh('school_enrollment', $schoolId, $now, $this->maxStalenessSeconds);
            $enrollOutcome = ! $enrollOk
                ? EvidenceOutcome::Unavailable
                : (($enrolled && $headFresh) ? EvidenceOutcome::Allow : EvidenceOutcome::Deny);

            $evidences[] = new AuthorityEvidence(
                authorityRef: new Ref('edufy', 'authority', 'school_enrollment'),
                streamScopeRef: new Ref('edufy', 'school', $schoolId),
                subjectScopeRef: $query->beneficiary,
                expectedEpoch: 1,
                minimumSourceSeq: 0,
                checkedAt: $now,
                validUntil: $validUntil,
                scope: $action,
                outcome: $enrollOutcome,
                digest: $enrollOk ? hash('sha256', json_encode($enrollResult->data['result'], JSON_THROW_ON_ERROR)) : null,
            );
            if ($enrollOutcome !== EvidenceOutcome::Allow) {
                return $evidences;
            }
        }

        // 1c. Чтение биллингового профиля школы СТРОГО через `school.billing_profile.read` (A2 #7, B2 #18, B3 #11 — НЕ school.structure.read!).
        // Требуются `billing_classification_status === 'classified'`, `billing_profile_revision >= 1` и явный `billing_mode`
        // БЕЗ какого-либо разрешающего fallback на `self_pay`!
        $bpResult = $this->schoolWire->call(
            'school.billing_profile.read',
            ['school_id' => $schoolId],
            new CallContext(
                operationId: CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => 'billing_profile.read'],
            ),
        );

        $bpOk = $bpResult->ok() && is_array($bpResult->data) && is_array($bpResult->data['result'] ?? null);
        if (! $bpOk) {
            $evidences[] = $this->failEvidence('school_billing_profile', new Ref('edufy', 'school', $schoolId), $query->beneficiary, $action, $now, $validUntil, EvidenceOutcome::Unavailable);

            return $evidences;
        }

        $bpData = $bpResult->data['result'];
        // Audit B3 #11: реальный producer P1.2 публикует `billing_classification_status` (НЕ `classification_status`!).
        $classificationStatus = $bpData['billing_classification_status'] ?? null;
        $revision = $bpData['billing_profile_revision'] ?? null;
        $billingMode = $bpData['billing_mode'] ?? null;

        $profileValid = $classificationStatus === 'classified'
            && is_int($revision) && $revision >= 1
            && is_string($billingMode) && in_array($billingMode, self::ALLOWED_BILLING_MODES, true);

        $evidences[] = new AuthorityEvidence(
            authorityRef: new Ref('edufy', 'authority', 'school_billing_profile'),
            streamScopeRef: new Ref('edufy', 'school', $schoolId),
            subjectScopeRef: $query->beneficiary,
            expectedEpoch: $profileValid ? $revision : 0,
            minimumSourceSeq: (int) ($bpData['source_seq'] ?? 0),
            checkedAt: $now,
            validUntil: $validUntil,
            scope: $action,
            outcome: $profileValid ? EvidenceOutcome::Allow : EvidenceOutcome::Deny,
            digest: hash('sha256', json_encode($bpData, JSON_THROW_ON_ERROR)),
        );

        if (! $profileValid) {
            return $evidences;
        }

        // 1d. verifyMinistryDelegation(): для делегированных режимов (`ministry_delegated` | `delegated_plus_topup`)
        // проверяем юрисдикцию Министерства с обязательным school-scope (Audit B4 #8 -> ReferenceWireHandlers.php:49).
        if ($billingMode !== 'self_pay') {
            $expectedAuthorityRaw = $bpData['authority_id'] ?? $bpData['ministry_id'] ?? null;
            $expectedAuthorityId = is_string($expectedAuthorityRaw) && trim($expectedAuthorityRaw) !== ''
                ? strtolower(trim($expectedAuthorityRaw))
                : null;
            $evidences[] = $this->verifyMinistryDelegation($schoolId, $expectedAuthorityId, $action, $now, $validUntil);
        }

        return $evidences;
    }

    /**
     * Извлекает явный не-null UUID школы для `school_lesson`:
     * - если `beneficiary.type === 'school'` -> `beneficiary.externalId`;
     * - если `beneficiary.type === 'student'` (или иного участника школы) -> `query->seller` (тип `'school'`,
     *   заполняется из `account_ref = "school:<uuid>"` в `reserve_v2` / `budget_preview`).
     * При отсутствии валидного UUID школы возвращает `null` (fail-closed `Deny`, НИКОГДА `school_id: null`!).
     */
    private function resolveExplicitSchoolId(AccessQuery $query): ?string
    {
        $candidate = null;
        if ($query->beneficiary->type === 'school') {
            $candidate = $query->beneficiary->externalId;
        } elseif ($query->seller !== null && $query->seller->type === 'school') {
            $candidate = $query->seller->externalId;
        }

        if (! is_string($candidate) || preg_match(self::UUID_PATTERN, $candidate) !== 1) {
            return null;
        }

        return strtolower($candidate);
    }

    /**
     * Audit A4 #2 + B4 #7:
     * ВСЕГДА передаёт явный не-null `$schoolId` и `permissions: ['app.ai.lesson.use']` (НИКОГДА `'ai.use'` и
     * НИКОГДА `school_id: null`!), проверяет `actor_id`, активное членство в `$schoolId` И
     * `$permissions['app.ai.lesson.use'] === true && is_string($role) && $role !== ''`.
     */
    private function verifySchoolRole(
        string $actorId,
        string $schoolId,
        Ref $actorRef,
        string $action,
        DateTimeImmutable $now,
        DateTimeImmutable $validUntil,
    ): AuthorityEvidence {
        $actorCtxResult = $this->schoolWire->call(
            'school.actor_context.resolve',
            [
                'actor_id' => $actorId,
                'school_id' => $schoolId,
                'permissions' => [self::SCHOOL_AI_LESSON_PERMISSION],
                'purpose' => 'tariffler.authority',
            ],
            new CallContext(
                operationId: CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: [
                    'type' => 'school',
                    'owner' => 'school',
                    'id' => $schoolId,
                    'purpose' => 'actor_context.resolve',
                ],
            ),
        );

        if (! $actorCtxResult->ok() || ! is_array($actorCtxResult->data) || ! is_array($actorCtxResult->data['result'] ?? null)) {
            return $this->failEvidence('school_actor_context', new Ref('edufy', 'school', $schoolId), $actorRef, $action, $now, $validUntil, EvidenceOutcome::Unavailable);
        }

        /** @var array{actor_id?: mixed, memberships?: list<array{school_id: string, student: bool, parent: bool, staff: bool, staff_verified: bool}>, roles?: list<array{permission?: mixed, role?: mixed}>, decision_version?: mixed} $actorCtx */
        $actorCtx = $actorCtxResult->data['result'];

        $actorMatches = is_string($actorCtx['actor_id'] ?? null)
            && strtolower($actorCtx['actor_id']) === strtolower($actorId);
        $matchedMembership = $actorMatches
            ? $this->findActiveSchoolMembership($actorCtx['memberships'] ?? [], $schoolId)
            : null;
        $role = $this->resolveGrantedPermissionRole($actorCtx['roles'] ?? [], self::SCHOOL_AI_LESSON_PERMISSION);
        $permissions = [self::SCHOOL_AI_LESSON_PERMISSION => $role !== null];
        $hasGrantedRole = $permissions[self::SCHOOL_AI_LESSON_PERMISSION] === true && is_string($role) && $role !== '';

        if ($matchedMembership === null || ! $hasGrantedRole) {
            return $this->failEvidence('school_actor_context', new Ref('edufy', 'school', $schoolId), $actorRef, $action, $now, $validUntil, EvidenceOutcome::Deny);
        }

        return new AuthorityEvidence(
            authorityRef: new Ref('edufy', 'authority', 'school_actor_context'),
            streamScopeRef: new Ref('edufy', 'school', $schoolId),
            subjectScopeRef: $actorRef,
            expectedEpoch: 1,
            minimumSourceSeq: 0,
            checkedAt: $now,
            validUntil: $validUntil,
            scope: $action,
            outcome: EvidenceOutcome::Allow,
            digest: hash('sha256', json_encode($actorCtx, JSON_THROW_ON_ERROR)),
        );
    }

    /**
     * Audit B4 #8:
     * Вызывает `government.jurisdictions.read` строго с `scope: ['type' => 'school', 'owner' => 'government', 'id' => $schoolId, 'purpose' => 'jurisdictions.read']`
     * (1:1 с `modules/government/Government/src/Presentation/Internal/ReferenceWireHandlers.php:49`!).
     */
    private function verifyMinistryDelegation(
        string $schoolId,
        ?string $expectedAuthorityId,
        string $action,
        DateTimeImmutable $now,
        DateTimeImmutable $validUntil,
    ): AuthorityEvidence {
        $govResult = $this->governmentWire->call(
            'government.jurisdictions.read',
            ['school_id' => $schoolId],
            new CallContext(
                operationId: CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: [
                    'type' => 'school',
                    'owner' => 'government',
                    'id' => $schoolId,
                    'purpose' => 'jurisdictions.read',
                ],
            ),
        );
        $govOk = $govResult->ok() && is_array($govResult->data) && is_array($govResult->data['result'] ?? null);
        $govData = $govOk ? $govResult->data['result'] : [];
        $govAuthorityId = is_string($govData['authority_id'] ?? null) && trim($govData['authority_id']) !== ''
            ? strtolower(trim($govData['authority_id']))
            : null;
        $govRevision = is_int($govData['revision'] ?? null) ? $govData['revision'] : -1;

        $jurisdictionValid = $govOk
            && $govAuthorityId !== null
            && $govRevision >= 0
            && ($expectedAuthorityId === null || $govAuthorityId === $expectedAuthorityId);

        return new AuthorityEvidence(
            authorityRef: new Ref('edufy', 'authority', 'government'),
            streamScopeRef: new Ref('edufy', 'school', $schoolId),
            subjectScopeRef: new Ref('edufy', 'ministry', $govAuthorityId ?? 'unknown'),
            expectedEpoch: max(0, $govRevision),
            minimumSourceSeq: max(0, $govRevision),
            checkedAt: $now,
            validUntil: $validUntil,
            scope: $action,
            outcome: ! $govOk ? EvidenceOutcome::Unavailable : ($jurisdictionValid ? EvidenceOutcome::Allow : EvidenceOutcome::Deny),
            digest: $govOk ? hash('sha256', json_encode($govData, JSON_THROW_ON_ERROR)) : null,
        );
    }

    /** @return list<AuthorityEvidence> */
    private function verifyHomeHomework(
        AccessQuery $query,
        string $action,
        DateTimeImmutable $now,
        DateTimeImmutable $validUntil,
    ): array {
        // Реальный контракт identity.guardianship.read: payload {parent_id?, student_ids[]} -> data.result.links[{parent_id, student_id}].
        $actorId = strtolower($query->actor->externalId);
        $beneficiaryId = strtolower($query->beneficiary->externalId);
        $isSelfActingStudent = $query->beneficiary->type === 'student' && $actorId === $beneficiaryId;

        $payload = $isSelfActingStudent
            ? ['student_ids' => [$beneficiaryId]]
            : ['parent_id' => $actorId, 'student_ids' => [$beneficiaryId]];

        $guardianResult = $this->identityWire->call(
            'identity.guardianship.read',
            $payload,
            new CallContext(
                operationId: CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'guardianship.read'],
            ),
        );

        $gOk = $guardianResult->ok() && is_array($guardianResult->data) && is_array($guardianResult->data['result']['links'] ?? null);
        if (! $gOk) {
            return [
                $this->failEvidence('identity_guardianship', new Ref('edufy', 'guardianship', $beneficiaryId), $query->beneficiary, $action, $now, $validUntil, EvidenceOutcome::Unavailable),
            ];
        }

        /** @var list<array{parent_id: string, student_id: string}> $links */
        $links = $guardianResult->data['result']['links'];
        $verifiedParentId = null;
        foreach ($links as $link) {
            $linkStudent = strtolower((string) ($link['student_id'] ?? ''));
            $linkParent = strtolower((string) ($link['parent_id'] ?? ''));
            if ($linkStudent !== $beneficiaryId || $linkParent === '') {
                continue;
            }
            if ($isSelfActingStudent || $linkParent === $actorId) {
                $verifiedParentId = $linkParent;
                break;
            }
        }

        $headFresh = $this->headFreshness->isFresh('identity_guardianship', $beneficiaryId, $now, $this->maxStalenessSeconds);
        $allowed = $verifiedParentId !== null && $headFresh;

        return [
            new AuthorityEvidence(
                authorityRef: new Ref('edufy', 'authority', 'identity_guardianship'),
                streamScopeRef: new Ref('edufy', 'guardianship', $beneficiaryId),
                subjectScopeRef: $query->beneficiary,
                expectedEpoch: 1,
                minimumSourceSeq: 0,
                checkedAt: $now,
                validUntil: $validUntil,
                scope: $action,
                outcome: $allowed ? EvidenceOutcome::Allow : EvidenceOutcome::Deny,
                digest: hash('sha256', json_encode(['links' => $links, 'verified_parent_id' => $verifiedParentId], JSON_THROW_ON_ERROR)),
            ),
        ];
    }

    /** @return list<AuthorityEvidence> */
    private function verifyTutorWorkspace(
        AccessQuery $query,
        string $action,
        DateTimeImmutable $now,
        DateTimeImmutable $validUntil,
    ): array {
        // Реальный контракт identity.principal.resolve: payload {account_ids: [uuid]} -> data.result.accounts[].
        $actorId = strtolower($query->actor->externalId);
        $principalResult = $this->identityWire->call(
            'identity.principal.resolve',
            ['account_ids' => [$actorId]],
            new CallContext(
                operationId: CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principal.resolve'],
            ),
        );

        $pOk = $principalResult->ok() && is_array($principalResult->data) && is_array($principalResult->data['result']['accounts'] ?? null);
        if (! $pOk) {
            return [
                $this->failEvidence('identity_principal', new Ref('edufy', 'user', $actorId), $query->actor, $action, $now, $validUntil, EvidenceOutcome::Unavailable),
            ];
        }

        /** @var list<array<string, mixed>> $accounts */
        $accounts = $principalResult->data['result']['accounts'];
        $matchedAccount = null;
        foreach ($accounts as $account) {
            if (is_array($account) && strtolower((string) ($account['account_id'] ?? '')) === $actorId) {
                $matchedAccount = $account;
                break;
            }
        }

        $isActiveWritableAdult = $matchedAccount !== null
            && ($matchedAccount['exists'] ?? false) === true
            && ($matchedAccount['status'] ?? null) === 'active'
            && ($matchedAccount['writable'] ?? false) === true
            && (($matchedAccount['age']['minor'] ?? true) === false);

        $hasActiveTutorProfile = $isActiveWritableAdult
            && $this->tutorProfiles->hasActiveVerifiedTutorProfile($actorId);

        return [
            new AuthorityEvidence(
                authorityRef: new Ref('edufy', 'authority', 'identity_principal'),
                streamScopeRef: new Ref('edufy', 'user', $actorId),
                subjectScopeRef: $query->actor,
                expectedEpoch: 1,
                minimumSourceSeq: 0,
                checkedAt: $now,
                validUntil: $validUntil,
                scope: $action,
                outcome: ($isActiveWritableAdult && $hasActiveTutorProfile) ? EvidenceOutcome::Allow : EvidenceOutcome::Deny,
                digest: hash('sha256', json_encode(['account' => $matchedAccount, 'tutor_active' => $hasActiveTutorProfile], JSON_THROW_ON_ERROR)),
            ),
        ];
    }

    /**
     * @param  list<array{school_id: string, student: bool, parent: bool, staff: bool, staff_verified: bool}>  $memberships
     * @return array{school_id: string, student: bool, parent: bool, staff: bool, staff_verified: bool}|null
     */
    private function findActiveSchoolMembership(array $memberships, ?string $requestedSchoolId): ?array
    {
        foreach ($memberships as $m) {
            if (! is_string($m['school_id'] ?? null) || preg_match(self::UUID_PATTERN, $m['school_id']) !== 1) {
                continue;
            }
            $isSchoolParticipant = ($m['student'] ?? false) === true
                || (($m['staff'] ?? false) === true && ($m['staff_verified'] ?? false) === true);
            if (! $isSchoolParticipant) {
                continue;
            }
            if ($requestedSchoolId === null || strtolower($m['school_id']) === strtolower($requestedSchoolId)) {
                return $m;
            }
        }

        return null;
    }

    /**
     * Audit A3 #3 + A4 #2 + B4 #7: извлекает непустую не-null строку `role` из `roles[]`
     * для запрошенного `$permission` (`'app.ai.lesson.use'`).
     *
     * @param  list<array{permission?: mixed, role?: mixed}>  $roles
     */
    private function resolveGrantedPermissionRole(array $roles, string $permission): ?string
    {
        foreach ($roles as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            if (($entry['permission'] ?? null) !== $permission) {
                continue;
            }
            if (is_string($entry['role'] ?? null) && trim($entry['role']) !== '') {
                return trim($entry['role']);
            }
        }

        return null;
    }

    private function failEvidence(
        string $authorityName,
        Ref $streamScope,
        Ref $subjectScope,
        string $action,
        DateTimeImmutable $now,
        DateTimeImmutable $validUntil,
        EvidenceOutcome $outcome,
    ): AuthorityEvidence {
        return new AuthorityEvidence(
            authorityRef: new Ref('edufy', 'authority', $authorityName),
            streamScopeRef: $streamScope,
            subjectScopeRef: $subjectScope,
            expectedEpoch: 0,
            minimumSourceSeq: 0,
            checkedAt: $now,
            validUntil: $validUntil,
            scope: $action,
            outcome: $outcome,
            digest: null,
        );
    }
}

/**
 * Реестр стабильного отображения бизнес-ссылок пулов (`pool:school:<uuid>:ai_topup`)
 * во внутренние UUID пулов Tariffler (`trf_pools.id`, Audit B #27; B2 #20).
 * Таблица `bil_tariffler_pool_refs (space_id UUID, business_ref UNIQUE, pool_uuid UUID NOT NULL)`.
 */
final class TarifflerPoolRefRegistry
{
    public function resolvePoolUuid(string $spaceIdUuid, string $businessRef): string
    {
        /** @var string|null $poolUuid */
        $poolUuid = DB::connection('commerce')
            ->table('bil_tariffler_pool_refs')
            ->where('space_id', $spaceIdUuid)
            ->where('business_ref', $businessRef)
            ->value('pool_uuid');

        if ($poolUuid === null) {
            throw new RuntimeException("Unknown Tariffler pool business ref [{$businessRef}] in space [{$spaceIdUuid}].");
        }

        return strtolower($poolUuid);
    }
}

/**
 * Исключение-маркер для ретраибельных PostgreSQL SQLSTATE (`40001` serialization_failure, `40P01` deadlock_detected,
 * `55P03` lock_not_available), пробрасываемое через `WireKernel::dispatch()` ДО общего `catch (Throwable)`
 * (`WireKernel.php:133`, Audit B3 #3; Audit B5 #5)!
 *
 * В production-реализации (см. Write Set `P6.2`) этот класс живёт в
 * `packages/wire/src/Server/RetryableTransactionException.php`, а декоратор
 * `packages/wire/src/Server/RetryableAtomicIdempotencyRegistry.php` оборачивает
 * `PostgresIdempotencyRegistry::runCommand()` на границе владельца всей транзакции и перехватывает
 * КАК `RetryableTransactionException`, ТАК И сырые `PDOException` / `QueryException` с SQLSTATE из
 * `['40001', '40P01', '55P03']` (включая дедлоки на шаге `pg_advisory_xact_lock` в `PostgresIdempotencyRegistry.php:46`!).
 */
final class RetryableTransactionException extends RuntimeException
{
    /** @var list<string> */
    public const array RETRYABLE_SQLSTATES = ['40001', '40P01', '55P03'];

    public function __construct(
        public readonly string $sqlState,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function extractRetryableSqlState(Throwable $e): ?string
    {
        for ($cursor = $e; $cursor !== null; $cursor = $cursor->getPrevious()) {
            if ($cursor instanceof self) {
                return in_array($cursor->sqlState, self::RETRYABLE_SQLSTATES, true)
                    ? $cursor->sqlState
                    : null;
            }
            if ($cursor instanceof QueryException || $cursor instanceof PDOException) {
                $sqlState = (string) ($cursor->errorInfo[0] ?? $cursor->getCode());
                if (in_array($sqlState, self::RETRYABLE_SQLSTATES, true)) {
                    return $sqlState;
                }
            }
        }

        return null;
    }

    public static function fromQueryException(QueryException $e): ?self
    {
        return self::fromThrowable($e);
    }

    public static function fromThrowable(Throwable $e): ?self
    {
        if ($e instanceof self) {
            return $e;
        }
        $sqlState = self::extractRetryableSqlState($e);
        if ($sqlState === null) {
            return null;
        }

        return new self($sqlState, 'Retryable PostgreSQL transaction conflict: SQLSTATE '.$sqlState, $e);
    }
}

/**
 * Декоратор `AtomicIdempotencyRegistry` (эталон `packages/wire/src/Server/RetryableAtomicIdempotencyRegistry.php`, Audit B3 #3; Audit B5 #5):
 * - Точная сигнатура `runCommand(string $caller, string $operationId, callable $operation): WireResponse`,
 *   где `$operation` — 0-аргументный callback `callable(): WireResponse` (1:1 с реальным `PostgresIdempotencyRegistry::runCommand()`!).
 * - `WireKernel::dispatch()` перебрасывает `RetryableTransactionException` ДО общего `catch (Throwable)`,
 *   позволяя `PostgresIdempotencyRegistry::runCommand()` чисто откатить TX (очистив `$this->activeKey` в `finally`),
 *   после чего этот декоратор повторяет ВЕСЬ `runCommand()` (включая `find()`/`StoredOutcome` replay path!) до 3 раз с jitter.
 * - **Audit B5 #5:** ловит КАК `RetryableTransactionException`, ТАК И сырые `PDOException` / `QueryException` с SQLSTATE
 *   в `['40001', '40P01', '55P03']`, чтобы ретраить даже дедлоки/таймауты блокировки, возникающие ДО входа в handler
 *   (например, прямо на `SELECT pg_advisory_xact_lock(...)` в `PostgresIdempotencyRegistry.php:46` или на `COMMIT`)!
 * - При исчерпании попыток `RetryableTransactionException` всплывает во внешний `catch (Throwable)` в `WireKernel::handle()`
 *   (L93), возвращая `503 Unavailable` с `outcome: unknown`.
 */
final class RetryableAtomicIdempotencyRegistry implements AtomicIdempotencyRegistry
{
    public function __construct(
        private readonly AtomicIdempotencyRegistry $inner,
        private readonly int $maxAttempts = 3,
        private readonly int $baseBackoffMicros = 25_000,
    ) {}

    public function find(string $caller, string $operationId): ?StoredOutcome
    {
        return $this->inner->find($caller, $operationId);
    }

    public function remember(string $caller, string $operationId, StoredOutcome $outcome, int $retentionDays): void
    {
        $this->inner->remember($caller, $operationId, $outcome, $retentionDays);
    }

    public function runCommand(string $caller, string $operationId, callable $operation): WireResponse
    {
        for ($attempt = 1; $attempt <= $this->maxAttempts; $attempt++) {
            try {
                return $this->inner->runCommand($caller, $operationId, $operation);
            } catch (Throwable $e) {
                $retryable = RetryableTransactionException::fromThrowable($e);
                if ($retryable === null) {
                    throw $e;
                }
                if ($attempt === $this->maxAttempts) {
                    throw $retryable;
                }
                usleep($this->baseBackoffMicros * $attempt);
            }
        }

        throw new LogicException('Unreachable retryable transaction state.');
    }
}

/**
 * Замороженная команда `ReserveUsage::prepareReserve(...)` из upstream split-phase SPI `P4.2 PR-7` (Audit A5 #20):
 * переносит полные канонические аргументы `ReserveUsage::reserve(CommandIdentity, AccessQuery, string $meter, string $maximum)`
 * вместе с замороженным в Tx0 `AuthorityProof` и квалификацией billing route.
 */
final readonly class PreparedReserveCommand
{
    public function __construct(
        public CommandIdentity $identity,
        public AccessQuery $query,
        public string $meter,
        public string $maximum,
        public AuthorityProof $authorityProof,
        public ?string $consentId = null,
        public ?object $billingRouteProof = null,
    ) {}
}

/**
 * Канонический split-phase порт `Tariffler\Quotas\Usage\ReserveUsage` (1:1 с `P4.2 PR-7` и `ReserveUsage::reserve()`, Audit A5 #20):
 * - `prepareReserve(CommandIdentity $identity, AccessQuery $query, string $meter, string $maximum): PreparedReserveCommand` (Tx0)
 * - `executePreparedReserve(PostgresConnection $db, PreparedReserveCommand $prepared): ReservationReceipt` (внутри Wire TX,
 *   возвращает реальный `Tariffler\Quotas\Data\ReservationReceipt`, НИКОГДА голый `CommandReceipt`!)
 */
interface PreparedTarifflerReservePort
{
    public function prepareReserve(
        CommandIdentity $identity,
        AccessQuery $query,
        string $meter,
        string $maximum,
    ): PreparedReserveCommand;

    public function executePreparedReserve(
        PostgresConnection $db,
        PreparedReserveCommand $prepared,
    ): ReservationReceipt;
}

/**
 * Замороженный план резервирования, кэшируемый между `prepare()` (Tx0) и `handle()` (TX)
 * через `WeakMap<OperationRequest, PreparedReservePlan>` (Audit B4 #4; Audit A5 #20).
 */
final readonly class PreparedReservePlan
{
    public function __construct(
        public string $inputHash,
        public string $authorizationBinding,
        public PreparedReserveCommand $preparedCommand,
    ) {}
}

/**
 * Канонический обработчик Wire-команд Tariffler `commerce.reservations.reserve_v2`, разнесённый строго по реальным
 * lifecycle-хукам `WireKernel` (`HandlerRegistry::bind(operationId:, handler: $h->handle(...), authorize: ..., prepare: $h->prepare(...))`,
 * Audit B4 #4; Audit A5 #20; Audit B5 #5):
 *
 * 1. `prepare(OperationRequest $request, string $hash, string $binding): void`:
 *    - Вызывается `WireKernel::handle()` (L84, `HandlerRegistry::prepareCommand()`) СТРОГО при `transactionLevel() === 0`
 *      ДО входа в `registry->runCommand()`.
 *    - При уже сохранённом результате (`$this->registry->find(...) !== null`) пропускает внешнее I/O (сохраняя быстрый replay!).
 *    - Валидирует `$maximum` через `Tariffler\Quotas\Funding\MinorUnits::validate()`, вызывает
 *      `$this->reservePort->prepareReserve($identity, $query, $meter, $maximum): PreparedReserveCommand` (внешние Wire-вызовы
 *      `EdufyAuthorityVerifier` вне TX с полными входами!) и кэширует `PreparedReservePlan` в `WeakMap<OperationRequest, PreparedReservePlan>`!
 * 2. `handle(OperationRequest $request): HandlerResult`:
 *    - Вызывается ВНУТРИ ЕДИНСТВЕННОЙ транзакции `WireKernel` (`registry->runCommand()`, обёрнутого в
 *      `RetryableAtomicIdempotencyRegistry` на границе `WireKernel` — **ZERO nested `runCommand()`!**).
 *    - Берёт замороженный план из `WeakMap` (который также переживает повторные попытки `RetryableAtomicIdempotencyRegistry`
 *      при `40001`/`40P01`/`55P03` БЕЗ повторных внешних Wire-запросов!), вызывает
 *      `$this->reservePort->executePreparedReserve($db, $plan->preparedCommand): ReservationReceipt`, передаёт реальный
 *      `Tariffler\Quotas\Data\ReservationReceipt` в `$toHandlerResult`, и переводит `QueryException`/`PDOException`
 *      (`40001`/`40P01`/`55P03`) в `RetryableTransactionException`!
 */
final class CommerceWireReserveHandler
{
    /** @var WeakMap<OperationRequest, PreparedReservePlan> */
    private WeakMap $preparedPlans;

    /** @var \Closure(): PostgresConnection */
    private readonly \Closure $activeConnection;

    /** @var \Closure(OperationRequest): AccessQuery */
    private readonly \Closure $queryFactory;

    /** @var \Closure(OperationRequest): CommandIdentity */
    private readonly \Closure $identityFactory;

    /** @var \Closure(OperationRequest): string */
    private readonly \Closure $meterFactory;

    /** @var \Closure(OperationRequest): string */
    private readonly \Closure $maximumFactory;

    /** @var \Closure(ReservationReceipt): HandlerResult */
    private readonly \Closure $toHandlerResult;

    /**
     * @param  callable(): PostgresConnection  $activeConnection
     * @param  callable(OperationRequest): AccessQuery  $queryFactory
     * @param  callable(OperationRequest): CommandIdentity  $identityFactory
     * @param  callable(OperationRequest): string  $meterFactory
     * @param  callable(OperationRequest): string  $maximumFactory
     * @param  callable(ReservationReceipt): HandlerResult  $toHandlerResult
     */
    public function __construct(
        private readonly PreparedTarifflerReservePort $reservePort,
        private readonly AtomicIdempotencyRegistry $registry,
        callable $activeConnection,
        callable $queryFactory,
        callable $identityFactory,
        callable $meterFactory,
        callable $maximumFactory,
        callable $toHandlerResult,
    ) {
        $this->preparedPlans = new WeakMap();
        $this->activeConnection = $activeConnection(...);
        $this->queryFactory = $queryFactory(...);
        $this->identityFactory = $identityFactory(...);
        $this->meterFactory = $meterFactory(...);
        $this->maximumFactory = $maximumFactory(...);
        $this->toHandlerResult = $toHandlerResult(...);
    }

    public function prepare(OperationRequest $request, string $hash, string $binding): void
    {
        if (($this->activeConnection)()->transactionLevel() !== 0) {
            throw new LogicException('CommerceWireReserveHandler::prepare() MUST start at transactionLevel() === 0 (P-3 / B4 #4).');
        }

        // Fast-path replay: если операция уже зафиксирована, не выполняем внешнее I/O (WireKernel::dispatch перепроверит под блокировкой).
        if ($this->registry->find($request->caller->service, $request->operationId) !== null) {
            return;
        }

        $identity = ($this->identityFactory)($request);
        $query = ($this->queryFactory)($request);
        $meter = ($this->meterFactory)($request);
        $maximum = MinorUnits::validate(($this->maximumFactory)($request));

        $preparedCommand = $this->reservePort->prepareReserve($identity, $query, $meter, $maximum);

        $this->preparedPlans[$request] = new PreparedReservePlan(
            inputHash: $hash,
            authorizationBinding: $binding,
            preparedCommand: $preparedCommand,
        );
    }

    public function handle(OperationRequest $request): HandlerResult
    {
        $plan = $this->preparedPlans[$request] ?? null;
        if (! $plan instanceof PreparedReservePlan) {
            throw new LogicException('CommerceWireReserveHandler::handle() requires prepare() to have populated the WeakMap plan in Tx0.');
        }

        try {
            $receipt = $this->reservePort->executePreparedReserve(
                ($this->activeConnection)(),
                $plan->preparedCommand,
            );

            return ($this->toHandlerResult)($receipt);
        } catch (QueryException|PDOException $e) {
            $retryable = RetryableTransactionException::fromThrowable($e);
            if ($retryable !== null) {
                throw $retryable;
            }
            throw $e;
        }
    }
}

/**
 * Эталон вызова `GrantLedger::issueGrant()` и `voidGrant()` с реальными `AdminProof` / `issueInput` / `voidInput`
 * (Audit B #9, #27; B2 #20).
 *
 * КРИТИЧНО (B2 #20): `$spaceId` ВСЕГДА канонический UUID (`trf_spaces.id UUID`, дефолт
 * `'01920000-0000-7000-8000-000000000001'`), НИКОГДА строковый slug `'edufy_prod'`!
 */
final class EdufyTarifflerGrantService
{
    public const string DEFAULT_SPACE_UUID = '01920000-0000-7000-8000-000000000001';

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    private readonly string $spaceId;

    public function __construct(
        private readonly GrantLedger $grantLedger,
        private readonly TarifflerPoolRefRegistry $poolRefs,
        string $spaceId = self::DEFAULT_SPACE_UUID,
    ) {
        if (preg_match(self::UUID_PATTERN, $spaceId) !== 1) {
            throw new InvalidArgumentException('Tariffler spaceId must be a canonical UUID matching trf_spaces.id: '.$spaceId);
        }
        $this->spaceId = strtolower($spaceId);
    }

    /**
     * Выдача гранта (например, после оплаты `edufy.ai_pack` в Commerz или при миграции legacy-баланса ×10000).
     * Срок `expiresAt` вычисляется строго от замороженного `$paidAt` из `cmz_order_events`, НИКОГДА от `now()`!
     */
    public function issuePackGrant(
        string $operationKey,
        string $poolBusinessRef,
        Ref $beneficiary,
        string $quantityMinor,
        DateTimeImmutable $paidAt,
        ?int $expiresAfterDays,
        string $orderRef,
        int $priority = 200,
    ): CommandReceipt {
        $poolUuid = $this->poolRefs->resolvePoolUuid($this->spaceId, $poolBusinessRef);
        $expiresAt = $expiresAfterDays !== null ? $paidAt->modify('+'.$expiresAfterDays.' days') : null;
        $actor = new Ref('edufy', 'service', 'commerce');
        $source = new Ref('edufy', 'source', 'commerz_fulfillment');
        $evidence = new Ref('edufy', 'order', $orderRef);
        $occurrence = 'order:'.$orderRef.':'.$operationKey;
        $agreementRevision = 'commerz-pack-v1';

        $input = GrantLedger::issueInput(
            occurrence: $occurrence,
            beneficiary: $beneficiary,
            agreementRevision: $agreementRevision,
            quantity: $quantityMinor,
            startsAt: $paidAt,
            expiresAt: $expiresAt,
            evidence: $evidence,
            schedule: null,
            priority: $priority,
        );

        $digest = AdminProof::digest(
            actor: $actor,
            source: $source,
            spaceId: $this->spaceId,
            action: GrantLedger::ISSUE_GRANT,
            resource: $poolUuid,
            operationKey: $operationKey,
            expectedRevision: 0,
            input: $input,
        );

        $proof = new AdminProof(
            actor: $actor,
            source: $source,
            spaceId: $this->spaceId,
            action: GrantLedger::ISSUE_GRANT,
            resource: $poolUuid,
            operationKey: $operationKey,
            inputDigest: $digest,
            validUntil: (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+5 minutes'),
        );

        return $this->runWithDeadlockRetry(fn (): CommandReceipt => $this->grantLedger->issueGrant(
            proof: $proof,
            occurrence: $occurrence,
            beneficiary: $beneficiary,
            agreementRevision: $agreementRevision,
            quantity: $quantityMinor,
            startsAt: $paidAt,
            expiresAt: $expiresAt,
            evidence: $evidence,
            schedule: null,
            priority: $priority,
        ));
    }

    /**
     * Отзыв гранта при финализации возврата (`sales.refund_succeeded`, Audit B #27, #38; B2 #4, #26).
     * `$grantUuid` — сохранённый UUID выданного гранта из `mkt_order_line_fulfillments`.
     */
    public function voidPackGrant(
        string $operationKey,
        string $grantUuid,
        string $poolBusinessRef,
        DateTimeImmutable $refundedAt,
        string $reason,
        string $refundRef,
    ): CommandReceipt {
        $poolUuid = $this->poolRefs->resolvePoolUuid($this->spaceId, $poolBusinessRef);
        $actor = new Ref('edufy', 'service', 'commerce');
        $source = new Ref('edufy', 'source', 'commerz_refund');
        $evidence = new Ref('edufy', 'refund', $refundRef);

        $input = GrantLedger::voidInput(
            poolId: $poolUuid,
            effectiveAt: $refundedAt,
            reason: $reason,
            evidence: $evidence,
        );

        $digest = AdminProof::digest(
            actor: $actor,
            source: $source,
            spaceId: $this->spaceId,
            action: GrantLedger::VOID_GRANT,
            resource: strtolower($grantUuid),
            operationKey: $operationKey,
            expectedRevision: 0,
            input: $input,
        );

        $proof = new AdminProof(
            actor: $actor,
            source: $source,
            spaceId: $this->spaceId,
            action: GrantLedger::VOID_GRANT,
            resource: strtolower($grantUuid),
            operationKey: $operationKey,
            inputDigest: $digest,
            validUntil: (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+5 minutes'),
        );

        return $this->runWithDeadlockRetry(fn (): CommandReceipt => $this->grantLedger->voidGrant(
            proof: $proof,
            poolId: $poolUuid,
            effectiveAt: $refundedAt,
            reason: $reason,
            evidence: $evidence,
        ));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function runWithDeadlockRetry(callable $work): mixed
    {
        $maxAttempts = 3;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return $work();
            } catch (QueryException|PDOException $e) {
                $sqlState = RetryableTransactionException::extractRetryableSqlState($e);
                if ($sqlState === null || $attempt === $maxAttempts) {
                    throw $e;
                }
                usleep(25_000 * $attempt);
            }
        }

        throw new LogicException('Unreachable retry state.');
    }
}

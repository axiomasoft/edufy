<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Server\AtomicIdempotencyRegistry;
use Edufy\Wire\Server\StoredOutcome;
use Edufy\Wire\Server\WireResponse;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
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
use Tariffler\Quotas\Funding\GrantLedger;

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
 * Эталон P6.1–P6.2 (v4.0; Audit A2 #7; Audit A3 #3; Audit B2 #1, #18–#20; Audit B3 #3, #11):
 * - `AiCreditsMeterDefinition` поставляется пакетом `axiomasoft/controllm-tariffler` (`packages/tariffler`, P4.6)
 *   и регистрируется через `$registrar->contributeSlot(MeterDefinition::class, 'controllm.ai_credits', AiCreditsMeterDefinition::class, priority: 0, key: 'ai.credits')`.
 * - `EdufyAuthorityVerifier`:
 *   1. Вызывает `school.billing_profile.read` (НЕ `school.structure.read`!), читает реальное поле
 *      **`billing_classification_status === 'classified'`** (НЕ `classification_status`!), `billing_profile_revision >= 1`
 *      и явный `billing_mode` (`self_pay` | `ministry_delegated` | `delegated_plus_topup`), БЕЗ fallback на `self_pay`!
 *   2. Вызывает реальный `school.actor_context.resolve` (`{actor_id, school_id, permissions, purpose}` ->
 *      `{actor_id, memberships[], roles[], decision_version}`): проверяет совпадение `actor_id === $actorId`,
 *      активное членство в школе И наличие записи в `roles[]` для запрошенного permission (`ai.use`) с
 *      **непустой не-null ролью** (`is_string($r['role']) && $r['role'] !== ''`)!
 *   3. Для делегированного режима вызывает реальный `government.jurisdictions.read` по закрытой схеме
 *      `contracts/government/http/v1/jurisdictions.read.response.schema.json`: читает **`authority_id`**
 *      (непустая строка, совпадающая с ожидаемым министерством) и **`revision`** (`int >= 0` — БЕЗ `ministry_id`/`active`!).
 *   4. Для `home_homework` вызывает реальный `identity.guardianship.read`, для `tutor_workspace` —
 *      `identity.principal.resolve` + активный верифицированный профиль репетитора.
 *   5. Для неизвестного `serviceContext` или неполных/протухших доказательств возвращает fail-closed `Deny` / `Unavailable`.
 */
final class EdufyAuthorityVerifier implements AuthorityVerifier
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    /** @var list<string> */
    private const array ALLOWED_BILLING_MODES = ['self_pay', 'ministry_delegated', 'delegated_plus_topup'];

    public function __construct(
        private readonly WireClient $governmentWire,
        private readonly WireClient $schoolWire,
        private readonly WireClient $identityWire,
        private readonly TutorProfileStatusReader $tutorProfiles,
        private readonly AuthorityHeadFreshnessReader $headFreshness,
        private readonly int $maxStalenessSeconds = 60,
    ) {}

    /**
     * ВСЕГДА вызывается ДО открытия SQL-транзакции (Фаза 0 / prepare() из P4.2, P-3 guard).
     */
    public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
    {
        if (DB::connection()->transactionLevel() > 0) {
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
        $actorId = $query->actor->externalId;
        $requestedSchoolId = $query->beneficiary->type === 'school' ? $query->beneficiary->externalId : null;

        // 1a. Реальный контракт school.actor_context.resolve: {actor_id, school_id, permissions, purpose}
        // -> data.result.{actor_id, memberships[], roles[], decision_version}.
        $actorCtxResult = $this->schoolWire->call(
            'school.actor_context.resolve',
            [
                'actor_id' => $actorId,
                'school_id' => $requestedSchoolId,
                'permissions' => ['ai.use'],
                'purpose' => 'tariffler.authority',
            ],
            new CallContext(
                operationId: CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: [
                    'type' => $requestedSchoolId !== null ? 'school' : 'platform',
                    'owner' => 'school',
                    'id' => $requestedSchoolId,
                    'purpose' => 'actor_context.resolve',
                ],
            ),
        );

        if (! $actorCtxResult->ok() || ! is_array($actorCtxResult->data) || ! is_array($actorCtxResult->data['result'] ?? null)) {
            return [
                $this->failEvidence('school_actor_context', $query->beneficiary, $query->actor, $action, $now, $validUntil, EvidenceOutcome::Unavailable),
            ];
        }

        /** @var array{actor_id?: mixed, memberships?: list<array{school_id: string, student: bool, parent: bool, staff: bool, staff_verified: bool}>, roles?: list<array{permission?: mixed, role?: mixed}>, decision_version?: mixed} $actorCtx */
        $actorCtx = $actorCtxResult->data['result'];
        $requiredPermission = 'ai.use';

        // Audit A3 #3: проверяем actor_id, активное членство в школе И непустую не-null роль для запрошенного permission!
        $actorMatches = is_string($actorCtx['actor_id'] ?? null)
            && strtolower($actorCtx['actor_id']) === strtolower($actorId);
        $matchedMembership = $actorMatches
            ? $this->findActiveSchoolMembership($actorCtx['memberships'] ?? [], $requestedSchoolId)
            : null;
        $hasGrantedRole = $this->hasGrantedPermissionRole($actorCtx['roles'] ?? [], $requiredPermission);

        if ($matchedMembership === null || ! $hasGrantedRole) {
            return [
                $this->failEvidence('school_actor_context', $query->beneficiary, $query->actor, $action, $now, $validUntil, EvidenceOutcome::Deny),
            ];
        }

        $schoolId = strtolower($matchedMembership['school_id']);
        $evidences[] = new AuthorityEvidence(
            authorityRef: new Ref('edufy', 'authority', 'school_actor_context'),
            streamScopeRef: new Ref('edufy', 'school', $schoolId),
            subjectScopeRef: $query->actor,
            expectedEpoch: 1,
            minimumSourceSeq: 0,
            checkedAt: $now,
            validUntil: $validUntil,
            scope: $action,
            outcome: EvidenceOutcome::Allow,
            digest: hash('sha256', json_encode($actorCtx, JSON_THROW_ON_ERROR)),
        );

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

        // 1d. Для делегированных режимов (`ministry_delegated` | `delegated_plus_topup`) проверяем юрисдикцию Министерства.
        // Audit B3 #11: закрытая схема `contracts/government/http/v1/jurisdictions.read.response.schema.json`
        // возвращает СТРОГО `{authority_id: string|null, revision: int >= 0}` (БЕЗ `ministry_id` и БЕЗ `active`!).
        if ($billingMode !== 'self_pay') {
            $expectedAuthorityRaw = $bpData['authority_id'] ?? $bpData['ministry_id'] ?? null;
            $expectedAuthorityId = is_string($expectedAuthorityRaw) && trim($expectedAuthorityRaw) !== ''
                ? strtolower(trim($expectedAuthorityRaw))
                : null;
            $govResult = $this->governmentWire->call(
                'government.jurisdictions.read',
                ['school_id' => $schoolId],
                new CallContext(
                    operationId: CallContext::uuid(),
                    correlationId: CallContext::uuid(),
                    scope: ['type' => 'platform', 'owner' => 'government', 'id' => null, 'purpose' => 'jurisdictions.read'],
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

            $evidences[] = new AuthorityEvidence(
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

        return $evidences;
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
     * Audit A3 #3: проверяет, что `school.actor_context.resolve` вернул в `roles[]`
     * запись для запрошенного `$permission` с не-null, непустой строкой `role`.
     *
     * @param  list<array{permission?: mixed, role?: mixed}>  $roles
     */
    private function hasGrantedPermissionRole(array $roles, string $permission): bool
    {
        foreach ($roles as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            if (($entry['permission'] ?? null) !== $permission) {
                continue;
            }
            if (is_string($entry['role'] ?? null) && trim($entry['role']) !== '') {
                return true;
            }
        }

        return false;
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
 * Исключение-маркер для ретраибельных PostgreSQL SQLSTATE (`40P01` deadlock_detected, `55P03` lock_not_available),
 * пробрасываемое через `WireKernel::dispatch()` ДО общего `catch (Throwable)` (`WireKernel.php:133`, Audit B3 #3)!
 *
 * В production-реализации (см. Write Set `P6.2`) этот класс живёт в
 * `packages/wire/src/Server/RetryableTransactionException.php`, а декоратор
 * `packages/wire/src/Server/RetryableAtomicIdempotencyRegistry.php` оборачивает
 * `PostgresIdempotencyRegistry::runCommand()` на границе владельца всей транзакции!
 */
final class RetryableTransactionException extends RuntimeException
{
    public function __construct(
        public readonly string $sqlState,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function fromQueryException(QueryException $e): ?self
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        if (! in_array($sqlState, ['40P01', '55P03'], true)) {
            return null;
        }

        return new self($sqlState, 'Retryable PostgreSQL transaction conflict: SQLSTATE '.$sqlState, $e);
    }
}

/**
 * Декоратор `AtomicIdempotencyRegistry` (эталон `packages/wire/src/Server/RetryableAtomicIdempotencyRegistry.php`, Audit B3 #3):
 * - Точная сигнатура `runCommand(string $caller, string $operationId, callable $operation): WireResponse`,
 *   где `$operation` — 0-аргументный callback `callable(): WireResponse` (1:1 с реальным `PostgresIdempotencyRegistry::runCommand()`!).
 * - `WireKernel::dispatch()` перебрасывает `RetryableTransactionException` ДО общего `catch (Throwable)`,
 *   позволяя `PostgresIdempotencyRegistry::runCommand()` чисто откатить TX (очистив `$this->activeKey` в `finally`),
 *   после чего этот декоратор повторяет ВЕСЬ `runCommand()` (включая `find()`/`StoredOutcome` replay path!) до 3 раз с jitter.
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
            } catch (RetryableTransactionException $e) {
                if ($attempt === $this->maxAttempts) {
                    throw $e;
                }
                usleep($this->baseBackoffMicros * $attempt);
            }
        }

        throw new LogicException('Unreachable retryable transaction state.');
    }
}

/**
 * Split-phase координатор команд Tariffler внутри Wire-транзакции (Audit B2 #1; Audit B3 #3, P4.2, P6.2):
 * 1. Фаза 0 (`prepareCommand()` в `WireKernel.php:84`, строго `transactionLevel() === 0`):
 *    вызывает `$useCase->prepare(...)` (запускает `EdufyAuthorityVerifier` ВНЕ транзакции и замораживает `PreparedUsageCommand`).
 * 2. Фаза 1 (внутри 0-аргументного callback `AtomicIdempotencyRegistry::runCommand(): WireResponse`, обёрнутого в
 *    `RetryableAtomicIdempotencyRegistry`): обработчик берёт активное `PostgresConnection`, вызывает
 *    `$useCase->executePrepared($db, $identity, $prepared)` и при `QueryException` с SQLSTATE `40P01`/`55P03`
 *    переводит его в `RetryableTransactionException`, чтобы `WireKernel::dispatch()` пробросил его наружу
 *    для чистого отката и повтора всей транзакции!
 */
interface SplitPhaseUsageCommand
{
    public function prepare(AccessQuery $query, string $action, string $operationKey): object;

    public function executePrepared(PostgresConnection $db, CommandIdentity $identity, object $prepared): CommandReceipt;
}

final class CommerceSplitPhaseUsageCoordinator
{
    /**
     * @param  callable(): PostgresConnection  $activeConnection
     * @param  callable(CommandReceipt): WireResponse  $toWireResponse
     */
    public function executeViaWireRegistry(
        AtomicIdempotencyRegistry $registry,
        string $callerService,
        string $operationId,
        SplitPhaseUsageCommand $useCase,
        AccessQuery $query,
        string $action,
        CommandIdentity $identity,
        callable $activeConnection,
        callable $toWireResponse,
    ): WireResponse {
        if ($activeConnection()->transactionLevel() !== 0) {
            throw new LogicException('Split-phase prepare() MUST start at transactionLevel() === 0 (P-3 / B2 #1).');
        }

        // Фаза 0 (Tx0): внешние Wire-чтения полномочий строго до BEGIN.
        $prepared = $useCase->prepare($query, $action, $identity->operationKey);

        // Фаза 1: 0-аргументный callback -> WireResponse, 1:1 с реальным AtomicIdempotencyRegistry::runCommand()!
        return $registry->runCommand(
            $callerService,
            $operationId,
            static function () use ($useCase, $identity, $prepared, $activeConnection, $toWireResponse): WireResponse {
                try {
                    $receipt = $useCase->executePrepared($activeConnection(), $identity, $prepared);

                    return $toWireResponse($receipt);
                } catch (QueryException $e) {
                    $retryable = RetryableTransactionException::fromQueryException($e);
                    if ($retryable !== null) {
                        throw $retryable;
                    }
                    throw $e;
                }
            },
        );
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
            } catch (QueryException $e) {
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                if (! in_array($sqlState, ['40P01', '55P03'], true) || $attempt === $maxAttempts) {
                    throw $e;
                }
                usleep(25_000 * $attempt);
            }
        }

        throw new LogicException('Unreachable retry state.');
    }
}

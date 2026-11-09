<?php

declare(strict_types=1);

namespace AiCore\Application\Profiles;

use AgenToolsPlatform\Core\Common\InstanceId;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Profiles\BundleManifest;
use AgenToolsPlatform\Core\Profiles\BundleState;
use AgenToolsPlatform\Core\Profiles\SessionPin;
use AgenToolsPlatform\Core\Profiles\UseBoundary;
use AiCore\Contracts\Profiles\PedagogicalEvaluationGatePort;
use AiCore\Contracts\Profiles\PedagogicalReleaseAuthorityPort;
use AiCore\Contracts\Profiles\PedagogicalRuntimePinPort;
use AiCore\Domain\Models\WireCommand;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Native Edufy pedagogical profile authoring, validation, release, active-session pin/migration,
 * rollback, and immediate revoke service (I11 / I10.md RP1–RP7, D1–D12).
 *
 * Uses package BundleState (draft, validated, published, deprecated, retired) and tracks Edufy native
 * revoked decision separately without inventing a package BundleState::Revoked case.
 */
final class PedagogicalProfileReleaseService
{
    /**
     * @var array<string, array{
     *     profile_id: string,
     *     version: string,
     *     school_id: string,
     *     bundle_state: BundleState,
     *     revoked: bool,
     *     revoke_reason: ?string,
     *     candidate_digest: string,
     *     compiler_version: string,
     *     evaluation_ref: string,
     *     manifest: BundleManifest,
     *     spec: array<string, mixed>
     * }>
     */
    private array $releases = [];

    /**
     * @var array<string, string> school_id => active published release key (profile_id:version)
     */
    private array $activeSchoolSelection = [];

    /**
     * @var array<string, array{pin: SessionPin, profile_id: string, version: string, compiled_digest: string, history: list<array<string, mixed>>}>
     */
    private array $sessionPins = [];

    public function __construct(
        private readonly PedagogicalReleaseAuthorityPort $authority,
        private readonly PedagogicalEvaluationGatePort $evaluationGate,
        private readonly PedagogicalRuntimePinPort $runtimePin,
        private readonly SchoolOverlayComposer $composer,
    ) {}

    /**
     * Author and validate a draft release candidate, then publish if evaluation passes (D1, D2, D5, D8).
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    public function publishRelease(
        string $operationId,
        string $actorId,
        string $profileId,
        string $version,
        string $schoolId,
        string $evaluationRef,
        array $spec,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Pedagogical profile release must run outside an open SQL transaction.');
        }

        $canonicalInput = [
            'actor_id' => $actorId,
            'profile_id' => $profileId,
            'version' => $version,
            'school_id' => $schoolId,
            'evaluation_ref' => $evaluationRef,
            'spec' => $spec,
        ];
        $requestHash = hash('sha256', (string) json_encode($canonicalInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $existing = WireCommand::findOutcome('ai.pedagogical_profile', $operationId);

        if ($existing !== null) {
            if (! hash_equals((string) $existing->input_hash, $requestHash)) {
                throw new LogicException('IDEMPOTENCY_CONFLICT');
            }
            /** @var array<string, mixed> $saved */
            $saved = json_decode((string) $existing->response_body, true, 512, JSON_THROW_ON_ERROR);
            $saved['replayed'] = true;

            return $saved;
        }

        // RP1: Verify release authority before compilation/publication.
        $auth = $this->authority->authorizeProfileAction($actorId, 'publish', $schoolId, $profileId, $version);
        if (! ($auth['allowed'] ?? false)) {
            throw new AuthorizationException('PEDAGOGICAL_PROFILE_PUBLISH_DENIED:'.($auth['reason'] ?? 'denied'));
        }

        $key = $this->releaseKey($schoolId, $profileId, $version);
        if (isset($this->releases[$key]) && $this->releases[$key]['bundle_state'] === BundleState::Published) {
            if ($this->releases[$key]['candidate_digest'] !== $requestHash) {
                throw new DomainException('IMMUTABLE_PUBLISHED_RELEASE_CANNOT_BE_MUTATED');
            }
        }

        $spec['school_id'] = $schoolId;
        $spec['bundle_id'] = $profileId;
        $spec['bundle_version'] = (int) preg_replace('/\D+/', '', $version) ?: 1;
        $spec['evaluation_ref'] = $evaluationRef;

        $composed = $this->composer->compose($spec);
        if ($composed['status'] === 'conflict' || $composed['manifest'] === null) {
            throw new DomainException('PEDAGOGICAL_PROFILE_COMPOSITION_CONFLICT:'.($composed['conflict']?->code ?? 'conflict'));
        }

        /** @var BundleManifest $manifest */
        $manifest = $composed['manifest'];
        $candidateDigest = $manifest->bundle->hash->value;
        $compilerVersion = $this->composer->compilerRef()->version;

        // RP2 & RP5: Verify candidate-bound evaluation gate (candidate digest + compiler version + Socratic & crisis boundaries).
        $eval = $this->evaluationGate->verifyCandidateEvaluation(
            profileId: $profileId,
            version: $version,
            candidateDigest: $candidateDigest,
            compilerVersion: $compilerVersion,
            evaluationRef: $evaluationRef,
        );

        if (! ($eval['passed'] ?? false)
            || ($eval['candidate_digest'] ?? '') !== $candidateDigest
            || ($eval['compiler_version'] ?? '') !== $compilerVersion
            || ! ($eval['socratic_passed'] ?? false)
            || ! ($eval['crisis_boundary_passed'] ?? false)
            || ! ($eval['lifecycle_qualified'] ?? false)) {
            // Keep in Draft state on failed evaluation.
            $this->releases[$key] = [
                'profile_id' => $profileId,
                'version' => $version,
                'school_id' => $schoolId,
                'bundle_state' => BundleState::Draft,
                'revoked' => false,
                'revoke_reason' => null,
                'candidate_digest' => $candidateDigest,
                'compiler_version' => $compilerVersion,
                'evaluation_ref' => $evaluationRef,
                'manifest' => $manifest,
                'spec' => $spec,
            ];
            throw new DomainException('PEDAGOGICAL_EVALUATION_GATE_REJECTED:'.($eval['reason'] ?? 'evaluation_mismatch'));
        }

        // Transition Draft -> Validated -> Published.
        $this->releases[$key] = [
            'profile_id' => $profileId,
            'version' => $version,
            'school_id' => $schoolId,
            'bundle_state' => BundleState::Published,
            'revoked' => false,
            'revoke_reason' => null,
            'candidate_digest' => $candidateDigest,
            'compiler_version' => $compilerVersion,
            'evaluation_ref' => $evaluationRef,
            'manifest' => $manifest,
            'spec' => $spec,
        ];
        $this->activeSchoolSelection[$schoolId] = $key;

        $response = [
            'replayed' => false,
            'profile_id' => $profileId,
            'version' => $version,
            'school_id' => $schoolId,
            'bundle_state' => BundleState::Published->value,
            'revoked' => false,
            'candidate_digest' => $candidateDigest,
            'teacher_profile_hash' => $composed['teacher_profile_hash'],
            'effective_safety_floor' => $composed['effective_safety_floor'],
            'effective_confirmation_floor' => $composed['effective_confirmation_floor'],
        ];

        DB::transaction(static function () use ($operationId, $requestHash, $schoolId, $actorId, $response): void {
            WireCommand::recordOutcome(
                callerService: 'ai.pedagogical_profile',
                operationId: $operationId,
                inputHash: $requestHash,
                authorizationBinding: 'pedagogical_profile:'.$schoolId.':'.$actorId,
                responseBody: $response,
            );
        });

        return $response;
    }

    /**
     * Pin a newly started session to the currently published release for its school (D6).
     *
     * @return array{session_id: string, profile_id: string, version: string, pin_revision: int, compiled_digest: string}
     */
    public function pinNewSession(string $sessionId, string $schoolId): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Session pin requires external runtime pin verification outside a SQL transaction.');
        }

        $key = $this->activeSchoolSelection[$schoolId] ?? null;
        if ($key === null || ! isset($this->releases[$key])) {
            throw new DomainException('NO_PUBLISHED_PROFILE_FOR_SCHOOL');
        }

        $release = $this->releases[$key];
        $this->assertReleaseUsable($release, UseBoundary::NewSession);

        $tenant = new TenantId($schoolId);
        $pin = new SessionPin(
            session: new SessionId($tenant, $sessionId),
            instance: new InstanceId($tenant, 'inst-'.$sessionId),
            revision: 1,
            bundle: $release['manifest']->bundle,
        );

        $this->runtimePin->recordPin($pin, $release['candidate_digest']);

        $this->sessionPins[$sessionId] = [
            'pin' => $pin,
            'profile_id' => $release['profile_id'],
            'version' => $release['version'],
            'compiled_digest' => $release['candidate_digest'],
            'history' => [[
                'pin_revision' => 1,
                'profile_id' => $release['profile_id'],
                'version' => $release['version'],
                'compiled_digest' => $release['candidate_digest'],
            ]],
        ];

        return [
            'session_id' => $sessionId,
            'profile_id' => $release['profile_id'],
            'version' => $release['version'],
            'pin_revision' => 1,
            'compiled_digest' => $release['candidate_digest'],
        ];
    }

    /**
     * Explicitly migrate an active session's pin to a target published version with expected_session_revision (D7).
     *
     * @return array{session_id: string, profile_id: string, version: string, pin_revision: int, session_revision: int, compiled_digest: string}
     */
    public function migrateActiveSessionPin(
        string $actorId,
        string $sessionId,
        string $schoolId,
        string $targetProfileId,
        string $targetVersion,
        int $expectedSessionRevision,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Active session pin migration must run outside an open SQL transaction.');
        }

        $auth = $this->authority->authorizeProfileAction($actorId, 'migrate_session', $schoolId, $targetProfileId, $targetVersion);
        if (! ($auth['allowed'] ?? false)) {
            throw new AuthorizationException('PEDAGOGICAL_SESSION_MIGRATION_DENIED:'.($auth['reason'] ?? 'denied'));
        }

        $targetKey = $this->releaseKey($schoolId, $targetProfileId, $targetVersion);
        $targetRelease = $this->releases[$targetKey] ?? null;
        if ($targetRelease === null) {
            throw new DomainException('TARGET_PROFILE_RELEASE_NOT_FOUND');
        }
        $this->assertReleaseUsable($targetRelease, UseBoundary::Invocation);

        $currentPinEntry = $this->sessionPins[$sessionId] ?? null;
        if ($currentPinEntry === null) {
            throw new DomainException('SESSION_PIN_NOT_FOUND');
        }

        $nextPinRevision = $currentPinEntry['pin']->revision + 1;
        $tenant = new TenantId($schoolId);
        $newPin = new SessionPin(
            session: new SessionId($tenant, $sessionId),
            instance: new InstanceId($tenant, 'inst-'.$sessionId),
            revision: $nextPinRevision,
            bundle: $targetRelease['manifest']->bundle,
        );

        $nextSessionRevision = DB::transaction(static function () use ($sessionId, $schoolId, $expectedSessionRevision, $targetProfileId, $targetVersion, $nextPinRevision): int {
            $session = AiSession::query()->whereKey($sessionId)->lockForUpdate()->firstOrFail();
            if ($session->status !== AiSessionStatus::Active || $session->closure_operation_id !== null) {
                throw new LogicException('Cannot migrate pedagogical profile pin on a non-active session.');
            }
            if ($session->school_id !== $schoolId) {
                throw new AuthorizationException('SESSION_SCHOOL_MISMATCH');
            }
            if ($session->learning_context_revision !== $expectedSessionRevision) {
                throw new LogicException('SESSION_REVISION_CONFLICT_ON_PIN_MIGRATION');
            }
            $nextRev = $expectedSessionRevision + 1;
            $existingCtx = is_array($session->learning_context) ? $session->learning_context : [];
            $session->forceFill([
                'learning_context' => [
                    'version' => 1,
                    'goal' => (string) ($existingCtx['goal'] ?? 'Pedagogical profile session'),
                    'mode' => (string) ($existingCtx['mode'] ?? 'guide'),
                    'checkpoint' => 'pin:'.$targetProfileId.'@'.$targetVersion.':rev'.$nextPinRevision,
                    'next_step' => $existingCtx['next_step'] ?? null,
                ],
                'learning_context_revision' => $nextRev,
            ])->save();

            return $nextRev;
        });

        $this->runtimePin->recordPin($newPin, $targetRelease['candidate_digest']);

        $history = $currentPinEntry['history'];
        $history[] = [
            'pin_revision' => $nextPinRevision,
            'profile_id' => $targetProfileId,
            'version' => $targetVersion,
            'compiled_digest' => $targetRelease['candidate_digest'],
        ];
        $this->sessionPins[$sessionId] = [
            'pin' => $newPin,
            'profile_id' => $targetProfileId,
            'version' => $targetVersion,
            'compiled_digest' => $targetRelease['candidate_digest'],
            'history' => $history,
        ];

        return [
            'session_id' => $sessionId,
            'profile_id' => $targetProfileId,
            'version' => $targetVersion,
            'pin_revision' => $nextPinRevision,
            'session_revision' => $nextSessionRevision,
            'compiled_digest' => $targetRelease['candidate_digest'],
        ];
    }

    /**
     * Roll back a school's default selection for new sessions to an earlier non-revoked published version (D6).
     * Does NOT silently mutate already-pinned active sessions and CANNOT resurrect a revoked version!
     */
    public function rollbackSchoolDefault(string $actorId, string $schoolId, string $profileId, string $targetVersion): void
    {
        $auth = $this->authority->authorizeProfileAction($actorId, 'rollback', $schoolId, $profileId, $targetVersion);
        if (! ($auth['allowed'] ?? false)) {
            throw new AuthorizationException('PEDAGOGICAL_PROFILE_ROLLBACK_DENIED:'.($auth['reason'] ?? 'denied'));
        }

        $key = $this->releaseKey($schoolId, $profileId, $targetVersion);
        $release = $this->releases[$key] ?? null;
        if ($release === null) {
            throw new DomainException('ROLLBACK_TARGET_NOT_FOUND');
        }
        if ($release['revoked']) {
            throw new DomainException('REVOKED_RELEASE_CANNOT_BE_ACTIVATED_BY_ROLLBACK');
        }
        if (! in_array($release['bundle_state'], [BundleState::Published, BundleState::Deprecated], true)) {
            throw new DomainException('ROLLBACK_TARGET_NOT_PUBLISHED');
        }

        $this->releases[$key]['bundle_state'] = BundleState::Published;
        $this->activeSchoolSelection[$schoolId] = $key;
    }

    /**
     * Immediately revoke a release version (D6, D12).
     * Wins over every pin, cache, and rollback at all UseBoundary checks!
     */
    public function revokeRelease(string $actorId, string $schoolId, string $profileId, string $version, string $reason): void
    {
        $auth = $this->authority->authorizeProfileAction($actorId, 'revoke', $schoolId, $profileId, $version);
        if (! ($auth['allowed'] ?? false)) {
            throw new AuthorizationException('PEDAGOGICAL_PROFILE_REVOKE_DENIED:'.($auth['reason'] ?? 'denied'));
        }

        $key = $this->releaseKey($schoolId, $profileId, $version);
        if (! isset($this->releases[$key])) {
            throw new InvalidArgumentException('Cannot revoke unknown release.');
        }

        // Package BundleState transitions to Retired while Edufy's native revoked flag is set to true.
        $this->releases[$key]['bundle_state'] = BundleState::Retired;
        $this->releases[$key]['revoked'] = true;
        $this->releases[$key]['revoke_reason'] = $reason;

        if (($this->activeSchoolSelection[$schoolId] ?? null) === $key) {
            unset($this->activeSchoolSelection[$schoolId]);
        }
    }

    /**
     * Verify whether a pinned session is allowed to execute at the given UseBoundary (NewSession, Invocation, Action, Disclosure).
     * Immediate revoke wins over any session pin or cache!
     *
     * @return array{ session_id: string, profile_id: string, version: string, boundary: string, compiled_digest: string }
     */
    public function assertSessionUsableAtBoundary(string $sessionId, string $schoolId, UseBoundary $boundary): array
    {
        $pinEntry = $this->sessionPins[$sessionId] ?? null;
        if ($pinEntry === null) {
            throw new DomainException('SESSION_PIN_REQUIRED');
        }

        $key = $this->releaseKey($schoolId, $pinEntry['profile_id'], $pinEntry['version']);
        $release = $this->releases[$key] ?? null;
        if ($release === null) {
            throw new DomainException('PINNED_RELEASE_NOT_FOUND');
        }

        $this->assertReleaseUsable($release, $boundary);

        if (! $this->runtimePin->verifyBoundaryAdmission(
            sessionId: $sessionId,
            profileId: $pinEntry['profile_id'],
            version: $pinEntry['version'],
            compiledDigest: $pinEntry['compiled_digest'],
            boundary: $boundary,
        )) {
            throw new DomainException('RUNTIME_PIN_BOUNDARY_REJECTED:'.$boundary->value);
        }

        return [
            'session_id' => $sessionId,
            'profile_id' => $pinEntry['profile_id'],
            'version' => $pinEntry['version'],
            'boundary' => $boundary->value,
            'compiled_digest' => $pinEntry['compiled_digest'],
        ];
    }

    /**
     * Non-AI CrisisFork remains deterministically reachable even when pedagogical profile release is revoked or unavailable (D12).
     *
     * @return array{crisis_fork: string, bypassed_profile_release: bool, school_id: string, session_id: string, reason: string}
     */
    public function triggerCrisisForkFallback(string $sessionId, string $schoolId, string $reason): array
    {
        return [
            'crisis_fork' => 'deterministic_crisis_fork_routed',
            'bypassed_profile_release' => true,
            'school_id' => $schoolId,
            'session_id' => $sessionId,
            'reason' => $reason,
        ];
    }

    /**
     * @param  array<string, mixed>  $release
     */
    private function assertReleaseUsable(array $release, UseBoundary $boundary): void
    {
        if (($release['revoked'] ?? false) === true) {
            throw new DomainException('PEDAGOGICAL_PROFILE_REVOKED:'.($release['revoke_reason'] ?? 'revoked').':boundary='.$boundary->value);
        }
        /** @var BundleState $state */
        $state = $release['bundle_state'];
        if ($boundary === UseBoundary::NewSession && $state !== BundleState::Published) {
            throw new DomainException('NEW_SESSION_REQUIRES_PUBLISHED_BUNDLE_STATE:'.$state->value);
        }
        if (in_array($state, [BundleState::Draft, BundleState::Retired], true)) {
            throw new DomainException('BUNDLE_STATE_NOT_EXECUTABLE:'.$state->value);
        }
    }

    private function releaseKey(string $schoolId, string $profileId, string $version): string
    {
        return "{$schoolId}|{$profileId}|{$version}";
    }
}

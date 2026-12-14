<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Journey;

use AiCore\Contracts\Journey\TextPilotAdmissionDecision;
use AiCore\Contracts\Journey\TextPilotAdmissionPort;
use AiCore\Contracts\Observations\ObservationDecisionAuthorityPort;
use AiCore\Contracts\Profiles\PedagogicalEvaluationGatePort;
use AiCore\Contracts\Profiles\PedagogicalReleaseAuthorityPort;
use DomainException;

final readonly class DatabaseTextPilotAdmission implements TextPilotAdmissionPort, ObservationDecisionAuthorityPort,
    PedagogicalReleaseAuthorityPort, PedagogicalEvaluationGatePort
{
    public function __construct(private DatabaseTextJourneyRecovery $journal) {}

    /** @return array<string,mixed> */
    public function profile(string $school, string $session): array
    {
        $profile = config('aicore.text_sessions', [])[$school][$session] ?? null;
        if ($this->journal->school() !== $school || ! is_array($profile) || ($profile['enabled'] ?? null) !== true) {
            throw new DomainException('TEXT_DEPLOYMENT_NOT_ADMITTED');
        }

        return $profile;
    }

    public function evaluatePilotAdmission(string $schoolId, string $learnerId, string $sessionId,
        string $environment, string $cohortRef, array $telemetrySnapshot): TextPilotAdmissionDecision
    {
        $profile = $this->profile($schoolId, $sessionId);
        $rollback = $this->journal->latest($schoolId, ['rollback', $cohortRef]);
        $epoch = $rollback['epoch'] ?? 0;
        $t = $telemetrySnapshot;
        $goal = ($t['goal_telemetry_ready'] ?? null) === true;
        $latency = $this->within($t['p95_latency_ms'] ?? null, $profile['max_latency_ms'] ?? null);
        $cost = $this->within($t['session_cost_minor'] ?? null, $profile['budget_limit_minor'] ?? null);
        $safety = ($t['safety_gate_ready'] ?? null) === true;
        $ready = ($t['rollback_ready'] ?? null) === true;
        $generation = $profile['generation'] ?? null;
        $allow = $goal && $latency && $cost && $safety && $ready && in_array($cohortRef, ['A', 'B'], true)
            && ($profile['environment'] ?? null) === $environment && ($profile['cohort'] ?? null) === $cohortRef
            && ($profile['learner_id'] ?? null) === $learnerId && is_int($generation) && $generation > $epoch
            && ($t['generation'] ?? null) === $generation;
        if ($allow) {
            $key = ['admit', $sessionId, $generation];
            $previous = $this->journal->latest($schoolId, $key);
            if ($previous === null) {
                $this->journal->append($schoolId, $key, compact('learnerId', 'environment', 'cohortRef'));
            } else {
                $allow = $previous['learnerId'] === $learnerId && $previous['cohortRef'] === $cohortRef
                    && $previous['environment'] === $environment;
            }
        }

        return new TextPilotAdmissionDecision($schoolId, $learnerId, $sessionId, $cohortRef,
            $allow ? 'pilot_admitted' : 'pilot_denied', $goal, $latency, $cost, $safety, $ready, $epoch,
            $allow ? null : ($rollback['reason'] ?? 'pilot_gate_failed'));
    }

    private function within(mixed $actual, mixed $limit): bool
    {
        return is_int($actual) && is_int($limit) && $actual >= 0 && $actual <= $limit;
    }

    /** @return array<string,mixed> */
    public function current(string $school, string $session, string $learner): array
    {
        $p = $this->profile($school, $session);
        if (config('aicore.real_adapters.text_pilot_admission') !== true
            || ! is_int($p['generation'] ?? null) || ! in_array($p['cohort'] ?? null, ['A', 'B'], true)) {
            throw new DomainException('TEXT_PILOT_GENERATION_FENCED');
        }
        $admission = $this->journal->latest($school, ['admit', $session, $p['generation']]);
        $rollback = $this->journal->latest($school, ['rollback', $p['cohort']]);
        if ($admission === null || $admission['learnerId'] !== $learner || $p['learner_id'] !== $learner
            || $admission['cohortRef'] !== $p['cohort'] || $admission['environment'] !== $p['environment']
            || $p['generation'] <= ($rollback['epoch'] ?? 0)) {
            throw new DomainException('TEXT_PILOT_GENERATION_FENCED');
        }

        return $p;
    }

    public function triggerPilotRollback(string $schoolId, string $cohortRef, string $reason,
        int $rollbackEpoch): TextPilotAdmissionDecision
    {
        $key = ['rollback', $cohortRef];
        $last = $this->journal->latest($schoolId, $key);
        if (! in_array($cohortRef, ['A', 'B'], true) || trim($reason) === '' || $rollbackEpoch <= ($last['epoch'] ?? 0)) {
            throw new DomainException('TEXT_PILOT_ROLLBACK_INVALID_INPUT');
        }
        $this->journal->append($schoolId, $key, ['epoch' => $rollbackEpoch, 'reason' => $reason], ($last['sequence'] ?? 0) + 1);

        return new TextPilotAdmissionDecision($schoolId, '', '', $cohortRef, 'rolled_back',
            false, false, false, false, true, $rollbackEpoch, $reason);
    }

    /** @return array<string,mixed> */
    private function grant(?string $school, string $actor, string $action, string $subject): array
    {
        if ($school === null || $school === '' || $school !== $this->journal->school()) {
            return [];
        }

        $grant = config('aicore.text_grants', [])[$school][$actor][$action][$subject] ?? [];
        if (! is_int($grant['revision'] ?? null) || $grant['revision'] < 1
            || ! is_int($grant['expires_at'] ?? null) || $grant['expires_at'] <= time()) {
            return [];
        }

        return $grant;
    }

    public function authorizeObservationDecision(string $actorId, string $learnerId, string $contextKind,
        ?string $schoolId, string $action): array
    {
        $grant = $this->grant($schoolId, $actorId, 'observation.'.$action, $learnerId);
        $allowed = $contextKind === 'school' && $grant !== [] && is_bool($grant['legal_hold'] ?? null);

        return ['allowed' => $allowed, 'reason' => $allowed ? null : 'authority_required', 'actor_id' => $actorId,
            'context_kind' => $contextKind === 'school' ? 'school' : 'private', 'school_id' => $schoolId,
            'under_legal_hold' => ($grant['legal_hold'] ?? null) !== false, 'authority_revision' => $grant['revision'] ?? 0];
    }

    public function authorizeProfileAction(string $actorId, string $action, ?string $schoolId,
        string $profileId, string $version): array
    {
        $grant = $this->grant($schoolId, $actorId, 'profile.'.$action, $profileId);
        $allowed = ($grant['version'] ?? null) === $version && is_string($grant['role'] ?? null);

        return ['allowed' => $allowed, 'reason' => $allowed ? null : 'authority_required', 'actor_id' => $actorId,
            'role' => $allowed ? $grant['role'] : '', 'school_id' => $schoolId, 'authority_revision' => $grant['revision'] ?? 0];
    }

    public function verifyCandidateEvaluation(string $profileId, string $version, string $candidateDigest,
        string $compilerVersion, string $evaluationRef): array
    {
        $e = config('aicore.text_evaluations', [])[$this->journal->school()][$profileId][$version][$evaluationRef] ?? [];
        $passed = ($e['candidate_digest'] ?? null) === $candidateDigest && ($e['compiler_version'] ?? null) === $compilerVersion
            && ($e['socratic_passed'] ?? null) === true && ($e['crisis_boundary_passed'] ?? null) === true
            && ($e['lifecycle_qualified'] ?? null) === true;

        return ['passed' => $passed, 'reason' => $passed ? null : 'evaluation_required', 'evaluation_ref' => $evaluationRef,
            'candidate_digest' => $candidateDigest, 'compiler_version' => $compilerVersion, 'socratic_passed' => $passed,
            'crisis_boundary_passed' => $passed, 'lifecycle_qualified' => $passed];
    }
}

<?php

declare(strict_types=1);

use AgenToolsPlatform\Core\Profiles\UseBoundary;
use AiCore\Application\Profiles\PedagogicalProfileReleaseService;
use AiCore\Contracts\Profiles\PedagogicalEvaluationGatePort;
use AiCore\Contracts\Profiles\PedagogicalReleaseAuthorityPort;
use AiCore\Contracts\Profiles\PedagogicalRuntimePinPort;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('binds fail-closed Unavailable pedagogical release adapters by default in AiCoreServiceProvider', function (): void {
    expect(fn () => app(PedagogicalProfileReleaseService::class)->publishRelease(
        (string) Str::uuid7(),
        'actor-1',
        'profile.socratic',
        '1.0.0',
        (string) Str::uuid7(),
        'eval-v1',
        [],
    ))->toThrow(CapabilityUnavailable::class);
});

it('publishes immutable pedagogical profile releases, pins active sessions, migrates only on explicit expected_session_revision, and enforces immediate revoke winning over pins and rollback while keeping CrisisFork reachable', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    app()->instance(PedagogicalReleaseAuthorityPort::class, $witness);
    app()->instance(PedagogicalEvaluationGatePort::class, $witness);
    app()->instance(PedagogicalRuntimePinPort::class, $witness);

    $service = app(PedagogicalProfileReleaseService::class);
    $schoolId = (string) Str::uuid7();
    $studentId = (string) Str::uuid7();

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($service, $schoolId, $studentId): void {
        $opV1 = (string) Str::uuid7();
        $v1 = $service->publishRelease($opV1, 'author-1', 'profile.socratic', '1.0.0', $schoolId, 'eval:v1', [
            'methodology_packs' => [['id' => 'pack.question-led', 'version' => '1.0.0', 'compatibility' => 'edufy.socratic.v1']],
        ]);
        $v1Replay = $service->publishRelease($opV1, 'author-1', 'profile.socratic', '1.0.0', $schoolId, 'eval:v1', [
            'methodology_packs' => [['id' => 'pack.question-led', 'version' => '1.0.0', 'compatibility' => 'edufy.socratic.v1']],
        ]);

        expect($v1['bundle_state'])->toBe('published')
            ->and($v1Replay['replayed'])->toBeTrue();

        $session = AiSession::query()->create([
            'student_id' => $studentId,
            'school_id' => $schoolId,
            'initiated_by' => $studentId,
            'status' => AiSessionStatus::Active,
            'learning_context_revision' => 0,
            'tasks_total' => 0,
            'tasks_completed' => 0,
            'hint_requests' => 0,
            'self_corrections' => 0,
            'closure_attempts' => 0,
        ]);

        $pinned = $service->pinNewSession($session->id, $schoolId);
        expect($pinned['version'])->toBe('1.0.0')
            ->and($pinned['pin_revision'])->toBe(1);

        // Publish v2: active session stays pinned to 1.0.0 until explicitly migrated!
        $service->publishRelease((string) Str::uuid7(), 'author-1', 'profile.socratic', '2.0.0', $schoolId, 'eval:v2', [
            'methodology_packs' => [['id' => 'pack.practice-led', 'version' => '1.0.0', 'compatibility' => 'edufy.socratic.v1']],
        ]);
        $stillV1 = $service->assertSessionUsableAtBoundary($session->id, $schoolId, UseBoundary::Invocation);
        expect($stillV1['version'])->toBe('1.0.0');

        // Explicit migration with wrong expected_session_revision fails closed; with matching revision succeeds.
        expect(fn () => $service->migrateActiveSessionPin('author-1', $session->id, $schoolId, 'profile.socratic', '2.0.0', 99))
            ->toThrow(LogicException::class, 'SESSION_REVISION_CONFLICT_ON_PIN_MIGRATION');

        $migrated = $service->migrateActiveSessionPin('author-1', $session->id, $schoolId, 'profile.socratic', '2.0.0', 0);
        expect($migrated['version'])->toBe('2.0.0')
            ->and($migrated['pin_revision'])->toBe(2)
            ->and($migrated['session_revision'])->toBe(1);

        // Immediate revoke of 2.0.0 blocks all UseBoundary checks on the pinned session and cannot be reactivated by rollback!
        $service->revokeRelease('author-1', $schoolId, 'profile.socratic', '2.0.0', 'safety_policy_violation');
        foreach ([UseBoundary::NewSession, UseBoundary::Invocation, UseBoundary::Action, UseBoundary::Disclosure] as $boundary) {
            expect(fn () => $service->assertSessionUsableAtBoundary($session->id, $schoolId, $boundary))
                ->toThrow(DomainException::class, 'PEDAGOGICAL_PROFILE_REVOKED:safety_policy_violation');
        }
        expect(fn () => $service->rollbackSchoolDefault('author-1', $schoolId, 'profile.socratic', '2.0.0'))
            ->toThrow(DomainException::class, 'REVOKED_RELEASE_CANNOT_BE_ACTIVATED_BY_ROLLBACK');

        // Non-AI CrisisFork remains deterministically reachable even when profile is revoked!
        $crisis = $service->triggerCrisisForkFallback($session->id, $schoolId, 'student_distress_signal');
        expect($crisis['crisis_fork'])->toBe('deterministic_crisis_fork_routed')
            ->and($crisis['bypassed_profile_release'])->toBeTrue();
    });
});

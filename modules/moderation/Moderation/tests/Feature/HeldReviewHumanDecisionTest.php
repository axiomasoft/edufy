<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Application\Boundary\BoundaryRejected;
use Moderation\Application\Boundary\PrescreenDecisions;
use Moderation\Application\HeldReview\HeldReviewDecisionService;
use Moderation\Application\Ports\Commerce\EntitlementPort;
use Moderation\Application\Ports\HeldReview\HeldReviewAuthorityPort;
use Moderation\Application\Ports\HeldReview\HeldReviewObjectObserverPort;
use Moderation\Domain\Enums\HeldContentStatus;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\HeldReviewAdmission;
use Moderation\Domain\Models\HeldReviewDecision;
use Moderation\Domain\Models\PrescreenVerdict;
use Moderation\Tests\Support\SyntheticAzguardHeldReviewAuthority;
use Moderation\Tests\Support\SyntheticOwnerHeldReviewObjectObserver;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

require_once __DIR__.'/../Support/SyntheticHeldReviewFixtures.php';

#[Group('k1-real')]
final class HeldReviewHumanDecisionTest extends ServiceTestCase
{
    use CommittedDatabase;

    private string $school;

    private string $reviewerA;

    private string $reviewerB;

    private string $reconciler;

    private SyntheticAzguardHeldReviewAuthority $azguardWitness;

    private SyntheticOwnerHeldReviewObjectObserver $observerWitness;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        $this->school = (string) Str::uuid7();

        /** @var list<string> $accounts */
        $accounts = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, 512, JSON_THROW_ON_ERROR);
        $this->reviewerA = $accounts[0];
        $this->reviewerB = $accounts[1] ?? $accounts[0];
        $this->reconciler = $accounts[2] ?? $accounts[0];

        $this->app->instance(EntitlementPort::class, new class implements EntitlementPort
        {
            public function isAgentEnabled(string $schoolId, string $agentCode): bool
            {
                \PHPUnit\Framework\Assert::assertSame(0, DB::transactionLevel());

                return false;
            }

            public function creditGrant(string $schoolId): ?string
            {
                \PHPUnit\Framework\Assert::assertSame(0, DB::transactionLevel());

                return null;
            }
        });

        $this->azguardWitness = new SyntheticAzguardHeldReviewAuthority;
        $this->observerWitness = new SyntheticOwnerHeldReviewObjectObserver;

        $this->scope(fn () => app(PolicySnapshot::class)->remember('school', $this->school, 1, [
            'mod.held_queue_sla_hours' => 24,
            'mod.teacher_appeal_window_days' => 14,
            'mod.pending_snapshot_ttl_hours' => 72,
        ], [], 3600));
        $this->scopePlatform(fn () => app(PolicySnapshot::class)->remember('platform', null, 1, [
            'mod.held_queue_sla_hours' => 24,
            'mod.teacher_appeal_window_days' => 14,
            'mod.pending_snapshot_ttl_hours' => 72,
        ], [], 3600));
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_default_unavailable_ports_fail_closed_before_mutating_held_state(): void
    {
        $this->scope(function (): void {
            [$tuple] = $this->createHeldTarget('msg-default-unavailable', 'held body 1');
            $service = app(HeldReviewDecisionService::class);

            try {
                $service->decide(
                    callerService: 'community',
                    commandId: (string) Str::uuid7(),
                    credential: 'cred-unavailable',
                    payload: [...$tuple, 'disposition' => 'allow'],
                );
                self::fail('Default AzguardHeldReviewAuthority must fail closed.');
            } catch (CapabilityUnavailable $e) {
                self::assertSame('moderation.azguard.held_review_authority', $e->operation);
            }

            self::assertSame(0, HeldReviewDecision::query()->count());
            self::assertSame('held', PrescreenVerdict::query()->findOrFail($tuple['prescreen_id'])->verdict);
        });
    }

    public function test_positive_human_allow_and_reject_decisions_commit_atomically_and_advance_verdict(): void
    {
        $this->bindSyntheticWitnesses();

        $this->scope(function (): void {
            [$tupleAllow] = $this->createHeldTarget('msg-allow-1', 'safe held message');
            [$tupleReject] = $this->createHeldTarget('msg-reject-1', 'unsafe held message');

            $cred = 'cred-sentinel-positive-001';
            $this->azguardWitness->issueCredential(
                credential: $cred,
                actorId: $this->reviewerA,
                actions: ['read', 'decide', 'decision-status'],
                owner: 'community',
                objectType: 'message',
                schoolId: $this->school,
            );

            $service = app(HeldReviewDecisionService::class);
            $cmdAllow = (string) Str::uuid7();
            $resAllow = $service->decide('community', $cmdAllow, $cred, [
                'target' => $tupleAllow,
                'disposition' => 'allow',
            ]);

            self::assertFalse($resAllow['replayed']);
            self::assertTrue($resAllow['current']);
            self::assertSame('human', $resAllow['decision_kind']);
            self::assertSame('allow', $resAllow['disposition']);
            self::assertSame('allowed', $resAllow['current_verdict']);
            self::assertSame(1, $resAllow['before_verdict_revision']);
            self::assertSame(2, $resAllow['after_verdict_revision']);

            $heldRow = HeldContent::query()->findOrFail($tupleAllow['held_id']);
            self::assertSame(HeldContentStatus::Resolved, $heldRow->status);
            self::assertSame($this->reviewerA, $heldRow->resolved_by);

            $prescreenStatus = app(PrescreenDecisions::class)->status($tupleAllow['prescreen_id']);
            self::assertSame(['allowed', 'active', true, true, 2], [
                $prescreenStatus['verdict'],
                $prescreenStatus['status'],
                $prescreenStatus['complete'],
                $prescreenStatus['current'],
                $prescreenStatus['revision'],
            ]);

            // Reject requires reason_code and reason_note
            $cmdReject = (string) Str::uuid7();
            $resReject = $service->decide('community', $cmdReject, $cred, [
                'target' => $tupleReject,
                'disposition' => 'reject',
                'reason_code' => 'harassment',
                'reason_note' => 'Confirmed harassment violation in held message.',
            ]);

            self::assertSame('reject', $resReject['disposition']);
            self::assertSame('rejected', $resReject['current_verdict']);
            self::assertTrue($resReject['current']);
            self::assertSame(2, $resReject['after_verdict_revision']);
            self::assertSame(
                2,
                DB::table('carrier_outbox')->where('name', 'moderation.held_review.decided')->count(),
            );
        });
    }

    public function test_government_ministry_staff_verification_platform_tuple_at_revision_zero_commits_and_rejects_school_authority(): void
    {
        $this->bindSyntheticWitnesses();

        $this->scopePlatform(function (): void {
            $verifAllowId = (string) Str::uuid7();
            $verifRejectId = (string) Str::uuid7();
            $bodyAllow = json_encode(['content' => ['full_name' => 'Ivanov I.I.'], 'media' => []], JSON_THROW_ON_ERROR);
            $bodyReject = json_encode(['content' => ['full_name' => 'Petrov P.P.'], 'media' => []], JSON_THROW_ON_ERROR);

            [$tupleAllow] = $this->createGovernmentHeldTarget($verifAllowId, $bodyAllow, objectRevision: 0);
            [$tupleReject] = $this->createGovernmentHeldTarget($verifRejectId, $bodyReject, objectRevision: 0);

            $cred = 'cred-gov-ministry-001';
            $this->azguardWitness->issueCredential(
                credential: $cred,
                actorId: $this->reviewerA,
                actions: ['read', 'decide', 'decision-status', 'correct', 'revoke'],
                owner: 'government',
                objectType: 'ministry_staff_verification',
                schoolId: null,
            );

            $service = app(HeldReviewDecisionService::class);

            // Platform-scoped government tuple acquires no school authority; non-null school_id is forbidden
            $this->assertRejected(
                fn () => $service->decide('government', (string) Str::uuid7(), $cred, [
                    'target' => [...$tupleAllow, 'school_id' => $this->school],
                    'disposition' => 'allow',
                ]),
                BoundaryRejected::FORBIDDEN,
            );

            // Authorized platform snapshot read for government ministry_staff_verification at revision 0
            $snapshot = $service->readHeldSnapshot($tupleAllow['held_id'], $cred, $tupleAllow);
            self::assertSame($bodyAllow, $snapshot);

            // Allow decision for government ministry_staff_verification (basis_revision = 0)
            $cmdAllow = (string) Str::uuid7();
            $resAllow = $service->decide('government', $cmdAllow, $cred, [
                'target' => $tupleAllow,
                'disposition' => 'allow',
            ]);

            self::assertFalse($resAllow['replayed']);
            self::assertTrue($resAllow['current']);
            self::assertSame('human', $resAllow['decision_kind']);
            self::assertSame('allow', $resAllow['disposition']);
            self::assertSame('allowed', $resAllow['current_verdict']);
            self::assertSame(1, $resAllow['before_verdict_revision']);
            self::assertSame(2, $resAllow['after_verdict_revision']);
            self::assertSame('government', $resAllow['receipt']['owner']);
            self::assertSame('ministry_staff_verification', $resAllow['receipt']['object_type']);
            self::assertSame(0, $resAllow['receipt']['object_revision']);
            self::assertNull($resAllow['receipt']['school_id']);

            $prescreenStatus = app(PrescreenDecisions::class)->status($tupleAllow['prescreen_id']);
            self::assertSame(['allowed', 'active', true, true, 0, 2], [
                $prescreenStatus['verdict'],
                $prescreenStatus['status'],
                $prescreenStatus['complete'],
                $prescreenStatus['current'],
                $prescreenStatus['object_revision'],
                $prescreenStatus['revision'],
            ]);

            // Reject decision for government ministry_staff_verification (basis_revision = 0)
            $cmdReject = (string) Str::uuid7();
            $resReject = $service->decide('government', $cmdReject, $cred, [
                'target' => $tupleReject,
                'disposition' => 'reject',
                'reason_code' => 'document_mismatch',
                'reason_note' => 'Submitted ministry verification basis is incomplete.',
            ]);

            self::assertSame('reject', $resReject['disposition']);
            self::assertSame('rejected', $resReject['current_verdict']);
            self::assertTrue($resReject['current']);
            self::assertSame(2, $resReject['after_verdict_revision']);
        });
    }

    public function test_credential_principal_and_substituted_grant_matrix_denies_without_mutation(): void
    {
        $this->bindSyntheticWitnesses();

        $this->scope(function (): void {
            [$tuple] = $this->createHeldTarget('msg-auth-matrix', 'held body auth');
            $service = app(HeldReviewDecisionService::class);
            $now = CarbonImmutable::now('UTC');

            // 1. Empty credential
            $this->assertRejected(
                fn () => $service->decide('community', (string) Str::uuid7(), '   ', [...$tuple, 'disposition' => 'allow'], $now),
                BoundaryRejected::UNAUTHENTICATED,
            );

            // 2. Wrong audience (`government` / `files`)
            $this->azguardWitness->issueCredential('cred-wrong-aud', $this->reviewerA, ['decide'], 'community', 'message', $this->school, audience: 'government');
            $this->assertRejected(
                fn () => $service->decide('community', (string) Str::uuid7(), 'cred-wrong-aud', [...$tuple, 'disposition' => 'allow'], $now),
                BoundaryRejected::FORBIDDEN,
            );

            // 3. Expired at exact `now`
            $this->azguardWitness->issueCredential('cred-expired', $this->reviewerA, ['decide'], 'community', 'message', $this->school, expiresAt: $now);
            $this->assertRejected(
                fn () => $service->decide('community', (string) Str::uuid7(), 'cred-expired', [...$tuple, 'disposition' => 'allow'], $now),
                BoundaryRejected::UNAUTHENTICATED,
            );

            // 4. Blocked / deleted / merged account
            $this->azguardWitness->issueCredential('cred-blocked', $this->reviewerA, ['decide'], 'community', 'message', $this->school, accountActive: false);
            $this->assertRejected(
                fn () => $service->decide('community', (string) Str::uuid7(), 'cred-blocked', [...$tuple, 'disposition' => 'allow'], $now),
                BoundaryRejected::UNAUTHENTICATED,
            );

            // 5. Substituted grants (`platform_admin`, `government_reviewer`, `school_teacher`, `club_vetting`, `privacy_review`)
            foreach (['platform_admin', 'government_reviewer', 'school_teacher', 'club_vetting', 'privacy_review'] as $role) {
                $credRole = "cred-role-{$role}";
                $this->azguardWitness->issueCredential(
                    $credRole,
                    $this->reviewerA,
                    ['decide'],
                    'community',
                    'message',
                    $this->school,
                    substitutedRole: $role,
                );
                $this->assertRejected(
                    fn () => $service->decide('community', (string) Str::uuid7(), $credRole, [...$tuple, 'disposition' => 'allow'], $now),
                    BoundaryRejected::FORBIDDEN,
                );
            }

            // 6. Missing H02 assignment
            $this->azguardWitness->issueCredential('cred-no-assign', $this->reviewerA, ['decide'], 'community', 'message', $this->school, assignmentRef: null);
            $this->assertRejected(
                fn () => $service->decide('community', (string) Str::uuid7(), 'cred-no-assign', [...$tuple, 'disposition' => 'allow'], $now),
                BoundaryRejected::FORBIDDEN,
            );

            // 7. Payload actor_id substitution
            $this->azguardWitness->issueCredential('cred-valid-a', $this->reviewerA, ['decide'], 'community', 'message', $this->school);
            $this->assertRejected(
                fn () => $service->decide('community', (string) Str::uuid7(), 'cred-valid-a', [
                    ...$tuple,
                    'disposition' => 'allow',
                    'actor_id' => '01920000-0000-7000-8000-0000000000ff',
                ], $now),
                BoundaryRejected::FORBIDDEN,
            );

            self::assertSame(0, HeldReviewDecision::query()->count());
        });
    }

    public function test_held_snapshot_read_requires_read_grant_rejects_q_as_c_enforces_ttl_and_never_leaks_secret_or_body(): void
    {
        $this->bindSyntheticWitnesses();

        $this->scope(function (): void {
            $sentinelBody = 'SENSITIVE_HELD_BODY_DO_NOT_LEAK_998877';
            $sentinelCred = 'EPHEMERAL_CREDENTIAL_SECRET_TOKEN_112233';
            [$tuple] = $this->createHeldTarget('msg-snapshot-1', $sentinelBody);
            $service = app(HeldReviewDecisionService::class);

            // Decide-only credential cannot read snapshot body
            $this->azguardWitness->issueCredential('cred-decide-only', $this->reviewerA, ['decide'], 'community', 'message', $this->school);
            $this->assertRejected(
                fn () => $service->readHeldSnapshot($tuple['held_id'], 'cred-decide-only', $tuple),
                BoundaryRejected::FORBIDDEN,
            );

            // Passing Q as C is rejected
            $this->azguardWitness->issueCredential(
                credential: $sentinelCred,
                actorId: $this->reviewerA,
                actions: ['read', 'decide'],
                owner: 'community',
                objectType: 'message',
                schoolId: $this->school,
                expiresAt: CarbonImmutable::now('UTC')->addHours(100),
            );
            $this->assertRejected(
                fn () => $service->readHeldSnapshot($tuple['held_id'], $sentinelCred, [...$tuple, 'case_id' => $tuple['held_id']]),
                BoundaryRejected::INVALID,
            );

            // Expired snapshot TTL (> 72h) is rejected
            $this->assertRejected(
                fn () => $service->readHeldSnapshot(
                    $tuple['held_id'],
                    $sentinelCred,
                    $tuple,
                    CarbonImmutable::now('UTC')->addHours(73),
                ),
                BoundaryRejected::FORBIDDEN,
            );

            // Missing settings snapshot fails closed with CapabilityUnavailable (no invented 72h fallback)
            DB::table('carrier_policy_snapshot')->delete();
            try {
                $service->readHeldSnapshot($tuple['held_id'], $sentinelCred, $tuple);
                self::fail('Expected CapabilityUnavailable when mod.pending_snapshot_ttl_hours is unavailable.');
            } catch (CapabilityUnavailable $e) {
                self::assertSame('settings', $e->operation);
            }
            app(PolicySnapshot::class)->remember('school', $this->school, 1, [
                'mod.held_queue_sla_hours' => 24,
                'mod.teacher_appeal_window_days' => 14,
                'mod.pending_snapshot_ttl_hours' => 72,
            ], [], 3600);

            // Authorized read returns exact held body
            $disclosed = $service->readHeldSnapshot($tuple['held_id'], $sentinelCred, $tuple);
            self::assertSame($sentinelBody, $disclosed);

            // Commit decision and verify neither sentinelCred nor sentinelBody appears in receipt or outbox
            $res = $service->decide('community', (string) Str::uuid7(), $sentinelCred, [
                'target' => $tuple,
                'disposition' => 'allow',
            ]);
            $receiptJson = json_encode($res['receipt'], JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString($sentinelCred, $receiptJson);
            self::assertStringNotContainsString($sentinelBody, $receiptJson);

            $outboxPayloads = DB::table('carrier_outbox')->pluck('payload')->implode(' ');
            self::assertStringNotContainsString($sentinelCred, $outboxPayloads);
            self::assertStringNotContainsString($sentinelBody, $outboxPayloads);
        });
    }

    public function test_target_tuple_fencing_and_owner_object_basis_advancement_reject_stale_or_mismatched_decisions(): void
    {
        $this->bindSyntheticWitnesses();

        $this->scope(function (): void {
            [$tuple] = $this->createHeldTarget('msg-tuple-fence', 'held body v1');
            $cred = 'cred-tuple-fence';
            $this->azguardWitness->issueCredential($cred, $this->reviewerA, ['decide'], 'community', 'message', $this->school);
            $service = app(HeldReviewDecisionService::class);

            // Mismatched expected verdict_revision E
            $this->assertRejected(
                fn () => $service->decide('community', (string) Str::uuid7(), $cred, [
                    'target' => [...$tuple, 'verdict_revision' => 2],
                    'disposition' => 'allow',
                ]),
                BoundaryRejected::STALE,
            );

            // Mismatched policy_version P
            $this->assertRejected(
                fn () => $service->decide('community', (string) Str::uuid7(), $cred, [
                    'target' => [...$tuple, 'policy_version' => PrescreenDecisions::POLICY_VERSION + 1],
                    'disposition' => 'allow',
                ]),
                BoundaryRejected::STALE,
            );

            // Mismatched case_id C (non-null when persisted is null)
            $this->assertRejected(
                fn () => $service->decide('community', (string) Str::uuid7(), $cred, [
                    'target' => [...$tuple, 'case_id' => (string) Str::uuid7()],
                    'disposition' => 'allow',
                ]),
                BoundaryRejected::CONFLICT,
            );

            // Owner object basis advances to revision 2 at owner before decision -> STALE (H02-T06)
            $this->observerWitness->registerObject(
                owner: 'community',
                objectType: 'message',
                objectId: 'msg-tuple-fence',
                objectRevision: 2,
                contentHash: hash('sha256', 'held body v2'),
                schoolId: $this->school,
                awaitingHeldResolution: true,
            );

            $this->assertRejected(
                fn () => $service->decide('community', (string) Str::uuid7(), $cred, [
                    'target' => $tuple,
                    'disposition' => 'allow',
                ]),
                BoundaryRejected::STALE,
            );

            // H02-T10: Automated RescreenHeldJob request_id rebinding before or during human decision
            // fences the stale human decision with CONFLICT without mutating the verdict
            [$tupleRescreen] = $this->createHeldTarget('msg-rescreen-rebind', 'held body rescreen');
            $cmdConcurrentRebind = (string) Str::uuid7();
            $this->assertRejected(
                fn () => $service->decide(
                    callerService: 'community',
                    commandId: $cmdConcurrentRebind,
                    credential: $cred,
                    payload: ['target' => $tupleRescreen, 'disposition' => 'allow'],
                    beforeCommitHook: static function () use ($tupleRescreen): void {
                        HeldContent::query()->whereKey($tupleRescreen['held_id'])->update([
                            'request_id' => (string) Str::uuid7(),
                        ]);
                    },
                ),
                BoundaryRejected::CONFLICT,
            );

            // Pre-commit admission was recorded before external observation and survives the aborted commit
            $rebindAdmission = HeldReviewAdmission::query()->where('command_id', $cmdConcurrentRebind)->firstOrFail();
            self::assertSame('admitted', $rebindAdmission->status);
            self::assertNull($rebindAdmission->decision_id);

            // Subsequent attempt when RescreenHeldJob committed request_id rebinding before decide() also fails closed with CONFLICT
            HeldContent::query()->whereKey($tupleRescreen['held_id'])->update([
                'request_id' => (string) Str::uuid7(),
            ]);
            $this->assertRejected(
                fn () => $service->decide('community', $cmdConcurrentRebind, $cred, [
                    'target' => $tupleRescreen,
                    'disposition' => 'allow',
                ]),
                BoundaryRejected::CONFLICT,
            );
            self::assertSame('held', PrescreenVerdict::query()->findOrFail($tupleRescreen['prescreen_id'])->verdict);
            self::assertSame(1, PrescreenVerdict::query()->findOrFail($tupleRescreen['prescreen_id'])->revision);

            self::assertSame(0, HeldReviewDecision::query()->count());
        });
    }

    public function test_fault_injection_rollback_authority_expiry_idempotent_replay_and_reconcile_inspection(): void
    {
        $this->bindSyntheticWitnesses();

        $this->scope(function (): void {
            [$tuple] = $this->createHeldTarget('msg-replay-atomic', 'held body atomic');
            $cred1 = 'cred-atomic-1';
            $this->azguardWitness->issueCredential($cred1, $this->reviewerA, ['decide', 'decision-status'], 'community', 'message', $this->school);
            $service = app(HeldReviewDecisionService::class);
            $commandId = (string) Str::uuid7();

            // H02-T11: Fault injection after each write step rolls back transaction while preserving pre-commit admission
            foreach (['decision', 'held', 'verdict', 'audit', 'outbox'] as $failStep) {
                try {
                    $service->decide(
                        callerService: 'community',
                        commandId: $commandId,
                        credential: $cred1,
                        payload: ['target' => $tuple, 'disposition' => 'allow'],
                        afterStepHook: static function (string $step) use ($failStep): void {
                            if ($step === $failStep) {
                                throw new RuntimeException("Simulated crash after {$step}");
                            }
                        },
                    );
                    self::fail("Expected simulated crash at step {$failStep}.");
                } catch (RuntimeException $e) {
                    self::assertStringContainsString($failStep, $e->getMessage());
                }

                self::assertSame(0, HeldReviewDecision::query()->count());
                self::assertSame('held', PrescreenVerdict::query()->findOrFail($tuple['prescreen_id'])->verdict);
                $admission = HeldReviewAdmission::query()->where('command_id', $commandId)->firstOrFail();
                self::assertSame('admitted', $admission->status);
            }

            // H02-T12: Lock delay expiring authority window before commit aborts commit
            $now = CarbonImmutable::now('UTC');
            $this->azguardWitness->issueCredential(
                'cred-short-ttl',
                $this->reviewerA,
                ['decide'],
                'community',
                'message',
                $this->school,
                expiresAt: $now->addSeconds(5),
            );
            $this->assertRejected(
                fn () => $service->decide(
                    callerService: 'community',
                    commandId: $commandId,
                    credential: 'cred-short-ttl',
                    payload: ['target' => $tuple, 'disposition' => 'allow'],
                    at: $now,
                    beforeCommitHook: function () use ($now): void {
                        $this->travelTo($now->addSeconds(10));
                    },
                ),
                BoundaryRejected::CONFLICT,
            );
            $this->travelBack();

            // Clean retry of same commandId with renewed credential commits exactly once (H02-T08)
            $credRenewed = 'cred-atomic-renewed';
            $this->azguardWitness->issueCredential($credRenewed, $this->reviewerA, ['decide', 'decision-status'], 'community', 'message', $this->school);
            $committed = $service->decide('community', $commandId, $credRenewed, [
                'target' => $tuple,
                'disposition' => 'allow',
            ]);
            self::assertFalse($committed['replayed']);
            self::assertSame(2, $committed['after_verdict_revision']);

            // Replay of same commandId returns identical receipt without advancing revision again
            $replayed = $service->decide('community', $commandId, $credRenewed, [
                'target' => $tuple,
                'disposition' => 'allow',
            ]);
            self::assertTrue($replayed['replayed']);
            self::assertSame($committed['decision_id'], $replayed['decision_id']);
            self::assertEquals($committed['receipt'], $replayed['receipt']);
            self::assertSame(1, HeldReviewDecision::query()->count());

            // H02-T09: Replay of same commandId with opposite disposition or another actor fails
            $this->assertRejected(
                fn () => $service->decide('community', $commandId, $credRenewed, [
                    'target' => $tuple,
                    'disposition' => 'reject',
                    'reason_code' => 'spam',
                    'reason_note' => 'changed mind',
                ]),
                BoundaryRejected::CONFLICT,
            );

            // Second distinct commandId D2 for same E=1 fails because verdict revision is now 2
            $this->assertRejected(
                fn () => $service->decide('community', (string) Str::uuid7(), $credRenewed, [
                    'target' => $tuple,
                    'disposition' => 'reject',
                    'reason_code' => 'spam',
                    'reason_note' => 'competing command',
                ]),
                BoundaryRejected::STALE,
            );

            // H02-T13: Revoking actor A's credential denies decisionStatus to A, while reconcile actor can inspect
            $this->azguardWitness->revokeCredential($credRenewed);
            $this->assertRejected(
                fn () => $service->decisionStatus('community', $commandId, $credRenewed, $tuple),
                BoundaryRejected::UNAUTHENTICATED,
            );

            $this->azguardWitness->issueCredential('cred-reconcile', $this->reconciler, ['reconcile'], 'community', 'message', $this->school);
            $reconciled = $service->decisionStatus('community', $commandId, 'cred-reconcile', $tuple, action: 'reconcile');
            self::assertSame($committed['decision_id'], $reconciled['decision_id']);
            self::assertSame($this->reviewerA, $reconciled['actor_id']);
            self::assertSame($committed['input_hash'], $reconciled['input_hash']);
        });
    }

    public function test_correction_revocation_post_approval_m7_gate_and_database_custody_triggers(): void
    {
        $this->bindSyntheticWitnesses();

        $this->scope(function (): void {
            [$tuple] = $this->createHeldTarget('msg-followup-1', 'held body followup');
            $cred = 'cred-followup-full';
            $this->azguardWitness->issueCredential(
                $cred,
                $this->reviewerA,
                ['decide', 'correct', 'revoke', 'decision-status'],
                'community',
                'message',
                $this->school,
            );
            $service = app(HeldReviewDecisionService::class);

            // 1. Initial reject (revision 1 -> 2)
            $cmd1 = (string) Str::uuid7();
            $dec1 = $service->decide('community', $cmd1, $cred, [
                'target' => $tuple,
                'disposition' => 'reject',
                'reason_code' => 'false_positive_initial',
                'reason_note' => 'Initial rejection before correction.',
            ]);
            self::assertSame(2, $dec1['after_verdict_revision']);

            // Revoking an already-rejected decision is rejected with CONFLICT
            $this->assertRejected(
                fn () => $service->revoke('community', (string) Str::uuid7(), $cred, [
                    'target' => [...$tuple, 'verdict_revision' => 2],
                    'predecessor_decision_id' => $dec1['decision_id'],
                    'reason_code' => 'invalid_revoke_of_reject',
                    'reason_note' => 'Cannot revoke a rejected decision.',
                ]),
                BoundaryRejected::CONFLICT,
            );

            // 2. Correct to allow (revision 2 -> 3), linking predecessor_decision_id
            $cmd2 = (string) Str::uuid7();
            $dec2 = $service->correct('community', $cmd2, $cred, [
                'target' => [...$tuple, 'verdict_revision' => 2],
                'predecessor_decision_id' => $dec1['decision_id'],
                'disposition' => 'allow',
                'reason_code' => 'false_positive_cleared',
                'reason_note' => 'Corrected to allow after secondary check.',
            ]);
            self::assertSame(3, $dec2['after_verdict_revision']);
            self::assertSame('allowed', $dec2['current_verdict']);
            self::assertTrue($dec2['current']);

            // Historical dec1 is now marked superseded and current=false
            $dec1Status = $service->decisionStatus('community', $cmd1, $cred, $tuple);
            self::assertFalse($dec1Status['current']);
            self::assertSame($dec2['decision_id'], $dec1Status['superseded_by_decision_id']);

            // 3. Pre-consumption revoke (revision 3 -> 4) while owner still awaits held resolution
            $cmd3 = (string) Str::uuid7();
            $dec3 = $service->revoke('community', $cmd3, $cred, [
                'target' => [...$tuple, 'verdict_revision' => 3],
                'predecessor_decision_id' => $dec2['decision_id'],
                'reason_code' => 'emergency_recall',
                'reason_note' => 'Revoked before owner consumption.',
            ]);
            self::assertSame(4, $dec3['after_verdict_revision']);
            self::assertSame('rejected', $dec3['current_verdict']);
            self::assertSame('revoked', $dec3['current_status']);
            self::assertFalse($dec3['current']);
            self::assertSame(1, DB::table('carrier_outbox')->where('name', 'moderation.verdict.revoked')->count());

            // Revoking an already-revoked decision is rejected with CONFLICT
            $this->assertRejected(
                fn () => $service->revoke('community', (string) Str::uuid7(), $cred, [
                    'target' => [...$tuple, 'verdict_revision' => 4],
                    'predecessor_decision_id' => $dec3['decision_id'],
                    'reason_code' => 'duplicate_revoke',
                    'reason_note' => 'Cannot revoke an already-revoked decision.',
                ]),
                BoundaryRejected::CONFLICT,
            );

            // 4. Post-approval revoke when owner already consumed approval (awaiting_held_resolution = false)
            // fails closed via default OwnerHeldReviewPostApprovalRevoke port (M7 gate, H02-T17)
            [$tupleConsumed] = $this->createHeldTarget('msg-consumed-1', 'held body consumed');
            $decAllowConsumed = $service->decide('community', (string) Str::uuid7(), $cred, [
                'target' => $tupleConsumed,
                'disposition' => 'allow',
            ]);
            $this->observerWitness->registerObject(
                owner: 'community',
                objectType: 'message',
                objectId: 'msg-consumed-1',
                objectRevision: 1,
                contentHash: $tupleConsumed['content_hash'],
                schoolId: $this->school,
                awaitingHeldResolution: false,
            );

            try {
                $service->revoke('community', (string) Str::uuid7(), $cred, [
                    'target' => [...$tupleConsumed, 'verdict_revision' => 2],
                    'predecessor_decision_id' => $decAllowConsumed['decision_id'],
                    'reason_code' => 'post_release_revoke',
                    'reason_note' => 'Attempt post-consumption revoke without M7 port attached.',
                ]);
                self::fail('Post-consumption revoke must be gated by M7 HeldReviewPostApprovalRevokePort.');
            } catch (CapabilityUnavailable $e) {
                self::assertSame('moderation.held_review.post_approval_revoke', $e->operation);
            }

            // 5. H02-T18: Database custody triggers block deleting or mutating decision/admission rows
            try {
                HeldReviewDecision::query()->whereKey($dec1['decision_id'])->update(['disposition' => 'allow']);
                self::fail('Custody trigger must block mutating decision disposition.');
            } catch (QueryException) {
                self::assertSame('reject', HeldReviewDecision::query()->findOrFail($dec1['decision_id'])->disposition);
            }

            try {
                HeldReviewDecision::query()->whereKey($dec1['decision_id'])->delete();
                self::fail('Custody trigger must block deleting decision row.');
            } catch (QueryException) {
                self::assertNotNull(HeldReviewDecision::query()->find($dec1['decision_id']));
            }

            try {
                HeldReviewAdmission::query()->where('command_id', $cmd1)->delete();
                self::fail('Custody trigger must block deleting admission row.');
            } catch (QueryException) {
                self::assertNotNull(HeldReviewAdmission::query()->where('command_id', $cmd1)->first());
            }
        });
    }

    private function bindSyntheticWitnesses(): void
    {
        $this->app->instance(HeldReviewAuthorityPort::class, $this->azguardWitness);
        $this->app->instance(HeldReviewObjectObserverPort::class, $this->observerWitness);
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function createHeldTarget(string $objectId, string $body): array
    {
        $contentHash = hash('sha256', $body);
        $request = [
            'owner' => 'community',
            'object_type' => 'message',
            'object_id' => $objectId,
            'object_revision' => 1,
            'snapshot' => ['body' => $body],
            'content_hash' => $contentHash,
            'school_id' => $this->school,
            'age_band' => 'unknown',
            'surface' => 'school_messenger',
            'minor_surface' => true,
        ];

        $prescreen = app(PrescreenDecisions::class)->request('community', $request);
        $this->observerWitness->registerObject(
            owner: 'community',
            objectType: 'message',
            objectId: $objectId,
            objectRevision: 1,
            contentHash: $contentHash,
            schoolId: $this->school,
            awaitingHeldResolution: true,
        );

        $tuple = [
            'owner' => 'community',
            'object_type' => 'message',
            'object_id' => $objectId,
            'object_revision' => 1,
            'content_hash' => $contentHash,
            'prescreen_id' => $prescreen['prescreen_id'],
            'held_id' => $prescreen['held_id'],
            'case_id' => null,
            'school_id' => $this->school,
            'policy_version' => PrescreenDecisions::POLICY_VERSION,
            'verdict_revision' => $prescreen['revision'],
        ];

        return [$tuple, $prescreen];
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function createGovernmentHeldTarget(string $verificationId, string $body, int $objectRevision = 0): array
    {
        $contentHash = hash('sha256', $body);
        $request = [
            'owner' => 'government',
            'object_type' => 'ministry_staff_verification',
            'object_id' => $verificationId,
            'object_revision' => $objectRevision,
            'snapshot' => ['body' => $body],
            'content_hash' => $contentHash,
            'school_id' => null,
            'age_band' => 'adult',
            'surface' => 'tenant_default',
            'minor_surface' => false,
        ];

        $prescreen = app(PrescreenDecisions::class)->request('government', $request);
        $this->observerWitness->registerObject(
            owner: 'government',
            objectType: 'ministry_staff_verification',
            objectId: $verificationId,
            objectRevision: $objectRevision,
            contentHash: $contentHash,
            schoolId: null,
            awaitingHeldResolution: true,
        );

        $tuple = [
            'owner' => 'government',
            'object_type' => 'ministry_staff_verification',
            'object_id' => $verificationId,
            'object_revision' => $objectRevision,
            'content_hash' => $contentHash,
            'prescreen_id' => $prescreen['prescreen_id'],
            'held_id' => $prescreen['held_id'],
            'case_id' => null,
            'school_id' => null,
            'policy_version' => PrescreenDecisions::POLICY_VERSION,
            'verdict_revision' => $prescreen['revision'],
        ];

        return [$tuple, $prescreen];
    }

    private function scope(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }

    private function scopePlatform(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $operation);
    }

    private function assertRejected(callable $operation, string $expectedReason): void
    {
        try {
            $operation();
            self::fail("Expected BoundaryRejected with reason [{$expectedReason}].");
        } catch (BoundaryRejected $e) {
            self::assertSame($expectedReason, $e->reason);
        }
    }
}

<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Vetting;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Government\Application\Ports\Identity\AccountReader;
use Government\Application\Ports\Identity\PlatformAdministratorDirectory;
use Government\Application\Vetting\DocumentaryApplicantAuthorityPort;
use Government\Application\Vetting\DocumentaryAttachmentStagePort;
use Government\Application\Vetting\DocumentaryReviewerAdmission;
use Government\Application\Vetting\UnavailableDocumentaryApplicantAuthority;
use Government\Application\Vetting\UnavailableDocumentaryAttachmentStage;
use Government\Application\Vetting\VettingClock;
use Government\Application\Vetting\VettingOwnerReads;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Domain\Models\VettingApprovalIntent;
use Government\Tests\Support\ControlledVettingClock;
use Government\Tests\Support\SyntheticDocumentaryVettingWitness;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * H01 two-phase documentary applicant staging and reviewer admission verification on guarded PG16 (M1-M3, N01-N06).
 */
final class DocumentaryReviewerAdmissionTest extends ServiceTestCase
{
    private ControlledVettingClock $clock;

    private SyntheticDocumentaryVettingWitness $witness;

    private string $reviewer;

    private string $candidate;

    private string $onBehalfStaff;

    private string $ministry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();

        [$this->reviewer, $this->candidate] = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $this->onBehalfStaff = $this->reviewer;
        $this->ministry = Ministry::factory()->create()->id;
        $this->clock = new ControlledVettingClock;
        $this->witness = new SyntheticDocumentaryVettingWitness;

        $knownAccounts = [$this->reviewer, $this->candidate];
        $reviewer = $this->reviewer;
        $this->app->instance(AccountReader::class, new class($knownAccounts, $reviewer) implements AccountReader
        {
            /** @param list<string> $accounts */
            public function __construct(private array $accounts, private string $admin) {}

            public function exists(string $userId): bool
            {
                return in_array($userId, $this->accounts, true);
            }

            public function isPlatformAdministrator(string $userId): bool
            {
                return $userId === $this->admin;
            }
        });
        $this->app->instance(PlatformAdministratorDirectory::class, new class($reviewer) implements PlatformAdministratorDirectory
        {
            public function __construct(private string $admin) {}

            public function administratorIds(): array
            {
                return [$this->admin];
            }
        });
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_default_production_documentary_ports_fail_closed(): void
    {
        $this->assertInstanceOf(
            UnavailableDocumentaryApplicantAuthority::class,
            app(DocumentaryApplicantAuthorityPort::class),
        );
        $this->assertInstanceOf(
            UnavailableDocumentaryAttachmentStage::class,
            app(DocumentaryAttachmentStagePort::class),
        );

        $service = app(DocumentaryReviewerAdmission::class);
        try {
            $this->inPlatform(fn () => $service->submitDocumentary(
                (string) Str::uuid7(),
                'any-credential',
                $this->payload((string) Str::uuid7()),
            ));
            $this->fail('Default production documentary applicant port must fail closed.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('M1/M2/M3', $e->getMessage());
        }
    }

    public function test_documentary_submit_replay_conflicts_reviewer_separation_and_atomic_rollback_recovery(): void
    {
        $this->bindSyntheticWitness();
        $service = app(DocumentaryReviewerAdmission::class);

        $this->inPlatform(function () use ($service): void {
            $fileA = (string) Str::uuid7();
            $fileB = (string) Str::uuid7();
            $unacceptedFile = (string) Str::uuid7();
            $foreignFile = (string) Str::uuid7();
            $this->witness->registerFile($fileA, $this->ministry, 'accepted');
            $this->witness->registerFile($fileB, $this->ministry, 'accepted');
            $this->witness->registerFile($unacceptedFile, $this->ministry, 'pending');
            $this->witness->registerFile($foreignFile, (string) Str::uuid7(), 'accepted');

            $candidateCred = $this->witness->issueCredential($this->candidate, $this->clock);
            $reviewerCred = $this->witness->issueCredential($this->reviewer, $this->clock, isReviewerOnly: true);

            // N04: Reviewer-only credential rejected BEFORE any staging IO
            try {
                $service->submitDocumentary(
                    (string) Str::uuid7(),
                    $reviewerCred,
                    $this->payload($fileA),
                );
                $this->fail('Reviewer-only credential must be rejected for applicant submission.');
            } catch (AuthorizationException $e) {
                $this->assertStringContainsString('applicant_authority_required', $e->getMessage());
            }
            $this->assertSame(0, $this->witness->prepareCalls);

            // N01: Multi-file, unaccepted file, and foreign ministry file rejected
            try {
                $service->submitDocumentary(
                    (string) Str::uuid7(),
                    $candidateCred,
                    [...$this->payload($fileA), 'basis_file_ids' => [$fileA, $fileB]],
                );
                $this->fail('Multi-file basis must be rejected.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('at most one file', $e->getMessage());
            }

            foreach ([$unacceptedFile, $foreignFile] as $badFile) {
                try {
                    $service->submitDocumentary(
                        (string) Str::uuid7(),
                        $candidateCred,
                        $this->payload($badFile),
                    );
                    $this->fail('Unaccepted or foreign-ministry file must fail staging.');
                } catch (LogicException $e) {
                    $this->assertStringContainsString('file_not_stageable', $e->getMessage());
                }
            }
            $this->assertSame(0, MinistryStaffVerification::query()->count());

            // N05: Post-write failure inside final transaction rolls back verification row, K2 receipt, audit, and outbox atomically,
            // while retaining the prepared intent so retry of the same operation_id recovers without re-running prepare!
            $opId = (string) Str::uuid7();
            $prepareCallsBefore = $this->witness->prepareCalls;
            try {
                $service->submitDocumentary(
                    $opId,
                    $candidateCred,
                    $this->payload($fileA),
                    static function (): void {
                        throw new RuntimeException('simulated_post_write_failure');
                    },
                );
                $this->fail('Simulated post-write failure must throw.');
            } catch (RuntimeException $e) {
                $this->assertSame('simulated_post_write_failure', $e->getMessage());
            }

            $this->assertSame(0, MinistryStaffVerification::query()->count());
            $this->assertSame(0, $this->stagingAuditCount());
            $this->assertSame(
                'prepared',
                VettingApprovalIntent::query()->where('caller_service', 'identity')->where('operation_id', $opId)->value('state'),
            );
            $this->assertSame($prepareCallsBefore + 1, $this->witness->prepareCalls);

            // Retry with the exact same operation_id and input re-uses the prepared stage (no extra prepare call) and commits!
            $committed = $service->submitDocumentary(
                $opId,
                $candidateCred,
                $this->payload($fileA),
            );
            $this->assertSame('submitted', $committed['status']);
            $this->assertSame(0, $committed['basis_revision']);
            $this->assertFalse($committed['replayed']);
            $this->assertSame($prepareCallsBefore + 1, $this->witness->prepareCalls);
            $this->assertSame(1, MinistryStaffVerification::query()->count());
            $this->assertSame(1, $this->stagingAuditCount());

            // Replay of committed operation_id is idempotent
            $replayed = $service->submitDocumentary(
                $opId,
                $candidateCred,
                $this->payload($fileA),
            );
            $this->assertTrue($replayed['replayed']);
            $this->assertSame($committed['verification_id'], $replayed['verification_id']);

            // N02/N03: Reusing operation_id with changed file or reference fails with staging_intent_conflict
            try {
                $service->submitDocumentary(
                    $opId,
                    $candidateCred,
                    $this->payload($fileB),
                );
                $this->fail('Reusing operation_id with different file must fail.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('staging_intent_conflict', $e->getMessage());
            }
        });
    }

    public function test_on_behalf_submit_mid_flight_revocation_and_candidate_only_resubmit_with_revision_and_intent_supersession(): void
    {
        $this->bindSyntheticWitness();
        $service = app(DocumentaryReviewerAdmission::class);

        $this->inPlatform(function () use ($service): void {
            $staffApproval = MinistryStaffVerification::factory()->approved()->create([
                'user_id' => $this->onBehalfStaff,
                'submitted_by' => $this->onBehalfStaff,
                'reviewed_by' => $this->candidate,
                'ministry_id' => $this->ministry,
                'requested_until' => today()->addYear()->toDateString(),
            ]);
            MinistryStaff::factory()->create([
                'user_id' => $this->onBehalfStaff,
                'verification_id' => $staffApproval->id,
                'ministry_id' => $this->ministry,
                'is_active' => true,
                'revoked_at' => null,
                'expires_at' => today()->addMonths(6),
            ]);

            $fileA = (string) Str::uuid7();
            $fileB = (string) Str::uuid7();
            $this->witness->registerFile($fileA, $this->ministry, 'accepted');
            $this->witness->registerFile($fileB, $this->ministry, 'accepted');

            $staffCred = $this->witness->issueCredential($this->onBehalfStaff, $this->clock);
            $candidateCred = $this->witness->issueCredential($this->candidate, $this->clock);

            // Complete on-behalf submit while staff role is active
            $submitted = $service->submitDocumentary(
                (string) Str::uuid7(),
                $staffCred,
                $this->payload($fileA),
            );
            $verificationId = $submitted['verification_id'];
            $verification = MinistryStaffVerification::query()->findOrFail($verificationId);
            $this->assertSame($this->onBehalfStaff, $verification->submitted_by);
            $this->assertSame(0, (int) $verification->basis_revision);

            // N04: Mid-flight revocation during staging IO for another ministry aborts before local commit!
            $secondMinistry = Ministry::factory()->create()->id;
            $secondStaffApproval = MinistryStaffVerification::factory()->approved()->create([
                'user_id' => $this->onBehalfStaff,
                'submitted_by' => $this->onBehalfStaff,
                'reviewed_by' => $this->candidate,
                'ministry_id' => $secondMinistry,
                'requested_until' => today()->addYear()->toDateString(),
            ]);
            $secondStaffRow = MinistryStaff::factory()->create([
                'user_id' => $this->onBehalfStaff,
                'verification_id' => $secondStaffApproval->id,
                'ministry_id' => $secondMinistry,
                'is_active' => true,
                'revoked_at' => null,
                'expires_at' => today()->addMonths(6),
            ]);
            $fileSecond = (string) Str::uuid7();
            $this->witness->registerFile($fileSecond, $secondMinistry, 'accepted');

            $this->witness->onPrepare = function () use ($secondStaffRow): void {
                app(VettingOwnerReads::class)->run(function (): void {
                    app(VettingOwnerReads::class)->administrator($this->candidate, static fn (): bool => true);
                }, function () use ($secondStaffRow): void {
                    app(StateMachinePort::class)->fire(
                        edge: 'gov_vetting.revoke',
                        subjectType: 'gov_membership',
                        subjectId: $secondStaffRow->id,
                        actorId: $this->candidate,
                        payload: ['_closed_at' => today()->toDateString(), '_actor_id' => $this->candidate],
                    );
                });
            };
            try {
                $service->submitDocumentary(
                    (string) Str::uuid7(),
                    $staffCred,
                    [...$this->payload($fileSecond), 'ministry_id' => $secondMinistry],
                );
                $this->fail('Mid-flight revocation of on-behalf staff role must abort before local commit.');
            } catch (AuthorizationException $e) {
                $this->assertStringContainsString('applicant_authority_revoked', $e->getMessage());
            } finally {
                $this->witness->onPrepare = null;
            }
            $this->assertSame(0, MinistryStaffVerification::query()->where('user_id', $this->candidate)->where('ministry_id', $secondMinistry)->count());

            // Transition to changes_requested via StateMachinePort and set historical reviewer fields
            $machines = app(StateMachinePort::class);
            $reqId = (string) Str::uuid7();
            $this->assertSame('prescreen', $machines->fire(
                edge: 'gov_vetting.start_prescreen',
                subjectType: 'gov_vetting',
                subjectId: $verificationId,
                payload: ['request_id' => $reqId],
            ));
            $this->assertSame('changes_requested', $machines->fire(
                edge: 'gov_vetting.prescreen_reject',
                subjectType: 'gov_vetting',
                subjectId: $verificationId,
                payload: ['verdict' => 'reject', '_expected_request_id' => $reqId, '_expected_basis_revision' => 0],
            ));
            MinistryStaffVerification::query()->whereKey($verificationId)->update([
                'case_id' => (string) Str::uuid7(),
                'prescreen_completed' => true,
                'reviewed_by' => $this->reviewer,
                'basis_verified_at' => now(),
                'basis_verified_offline' => true,
                'review_notes' => 'Please attach updated order',
            ]);

            $oldReviewerOpId = (string) Str::uuid7();
            VettingApprovalIntent::query()->create([
                'caller_service' => 'identity',
                'operation_id' => $oldReviewerOpId,
                'actor_account_id' => $this->reviewer,
                'verification_id' => $verificationId,
                'ministry_id' => $this->ministry,
                'basis_revision' => 0,
                'file_version_ids' => [$fileA],
                'input_hash' => hash('sha256', 'old-rev-0-reviewer-intent'),
                'prepared_operation_id' => (string) Str::uuid7(),
                'prepare_input_hash' => hash('sha256', 'old-rev-0-reviewer-intent'),
                'state' => 'prepared',
                'expires_at' => now()->addMinutes(15),
                'retain_until' => now()->addDays(31),
                'snapshot' => ['kind' => 'reviewer_approve'],
                'approval' => ['basis_verified' => true],
            ]);

            // On-behalf creator is forbidden from resubmitting (candidate-only policy)
            try {
                $service->resubmitDocumentary(
                    (string) Str::uuid7(),
                    $verificationId,
                    $staffCred,
                    $this->payload($fileB),
                );
                $this->fail('Only the candidate may resubmit a vetting request.');
            } catch (AuthorizationException $e) {
                $this->assertStringContainsString('only the candidate', $e->getMessage());
            }

            // Candidate resubmits with fileB -> increments basis_revision to 1, resets prescreen/reviewer fields, supersedes old reviewer intent!
            $resubmitOp = (string) Str::uuid7();
            $resubmitted = $service->resubmitDocumentary(
                $resubmitOp,
                $verificationId,
                $candidateCred,
                [...$this->payload($fileB), 'basis_reference' => 'Order #2'],
            );
            $this->assertSame('submitted', $resubmitted['status']);
            $this->assertSame(1, $resubmitted['basis_revision']);

            $verification->refresh();
            $this->assertSame(1, (int) $verification->basis_revision);
            $this->assertSame($fileB, $verification->basis_file_id);
            $this->assertSame('Order #2', $verification->basis_reference);
            $this->assertFalse((bool) $verification->prescreen_completed);
            $this->assertFalse((bool) $verification->basis_verified_offline);
            $this->assertNull($verification->request_id);
            $this->assertNull($verification->case_id);
            $this->assertNull($verification->reviewed_by);
            $this->assertNull($verification->basis_verified_at);
            $this->assertNull($verification->review_notes);
            $this->assertSame(
                'conflict',
                VettingApprovalIntent::query()->where('caller_service', 'identity')->where('operation_id', $oldReviewerOpId)->value('state'),
            );
        });
    }

    private function bindSyntheticWitness(): void
    {
        $this->app->instance(VettingClock::class, $this->clock);
        $this->app->instance(DocumentaryApplicantAuthorityPort::class, $this->witness);
        $this->app->instance(DocumentaryAttachmentStagePort::class, $this->witness);
    }

    private function stagingAuditCount(): int
    {
        $model = new class extends Model {};

        return $model->setTable('carrier_audit')
            ->newQuery()
            ->whereNull('carrier_audit.school_id')
            ->where('action', 'k2.applicant_staging')
            ->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(?string $fileId): array
    {
        return [
            'user_id' => $this->candidate,
            'ministry_id' => $this->ministry,
            'basis_kind' => 'order',
            'basis_reference' => 'Order #1',
            'basis_file_id' => $fileId,
            'requested_until' => today()->addMonth()->toDateString(),
            'position' => 'Specialist',
        ];
    }

    private function inPlatform(\Closure $operation): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $operation);
    }
}

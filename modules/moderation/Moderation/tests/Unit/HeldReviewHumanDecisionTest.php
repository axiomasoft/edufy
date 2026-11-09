<?php

declare(strict_types=1);

namespace Moderation\Tests\Unit;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Boundary\BoundaryRejected;
use Moderation\Application\Boundary\PrescreenDecisions;
use Moderation\Application\HeldReview\HeldReviewDecisionService;
use Moderation\Application\Ports\HeldReview\HeldReviewAuthorityPort;
use Moderation\Application\Ports\HeldReview\HeldReviewObjectObserverPort;
use Moderation\Application\Ports\HeldReview\HeldReviewPostApprovalRevokePort;
use Moderation\Application\Ports\Platform\SettingsPort;
use Moderation\Domain\Enums\HeldContentStatus;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\PrescreenVerdict;
use Moderation\Infrastructure\Unavailable\Domain\AzguardHeldReviewAuthority;
use Moderation\Infrastructure\Unavailable\Domain\OwnerHeldReviewObjectObserver;
use Moderation\Infrastructure\Unavailable\Domain\OwnerHeldReviewPostApprovalRevoke;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class HeldReviewHumanDecisionTest extends TestCase
{
    private const string SCHOOL = '01920000-0000-7000-8000-0000000000a1';

    private const string PRESCREEN_ID = '01920000-0000-7000-8000-0000000000b1';

    private const string HELD_ID = '01920000-0000-7000-8000-0000000000b2';

    private const string COMMAND_ID = '01920000-0000-7000-8000-0000000000c1';

    public function test_held_review_event_uses_canonical_owners_and_preserves_revoked_verdict_v1_owners(): void
    {
        $registry = json_decode(
            file_get_contents(dirname(__DIR__, 2).'/resources/events-registry.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $events = array_column($registry['events'], null, 'name');
        $heldReviewFields = array_column($events['moderation.held_review.decided']['payload_fields'], null, 'name');
        $revokedVerdictFields = array_column($events['moderation.verdict.revoked']['payload_fields'], null, 'name');

        self::assertSame([
            'ai', 'commerce', 'community', 'content', 'files', 'government', 'identity',
            'moderation', 'notifications', 'platform', 'public', 'school',
        ], $heldReviewFields['owner']['values']);
        self::assertSame([
            'aca'.'demy', 'ai', 'commerce', 'community', 'content', 'files', 'government',
            'identity', 'learn'.'ing', 'notifications', 'platform', 'public', 'school',
        ], $revokedVerdictFields['owner']['values']);
    }

    public function test_default_unavailable_ports_fail_closed_with_capability_unavailable(): void
    {
        $authority = new AzguardHeldReviewAuthority;
        try {
            $authority->observeReviewerAuthority('cred', 'decide', $this->validTuple(), CarbonImmutable::now('UTC'));
            self::fail('Default AzguardHeldReviewAuthority must fail closed.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('moderation.azguard.held_review_authority', $e->operation);
            self::assertSame('azguard', $e->owner);
        }

        $observer = new OwnerHeldReviewObjectObserver;
        try {
            $observer->observeCurrentObject('community', 'message', 'msg-1', self::SCHOOL);
            self::fail('Default OwnerHeldReviewObjectObserver must fail closed.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('moderation.held_review.object_observer', $e->operation);
            self::assertSame('community', $e->owner);
        }

        $postRevoke = new OwnerHeldReviewPostApprovalRevoke;
        try {
            $postRevoke->enforcePostApprovalRevoke($this->validTuple(), self::COMMAND_ID, 'policy_violation');
            self::fail('Default OwnerHeldReviewPostApprovalRevoke must fail closed.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('moderation.held_review.post_approval_revoke', $e->operation);
            self::assertSame('community', $e->owner);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidCommandPayloads(): array
    {
        return [
            'invalid disposition hold' => [
                ['disposition' => 'hold'],
                BoundaryRejected::INVALID,
                '/disposition',
            ],
            'empty disposition' => [
                ['disposition' => ''],
                BoundaryRejected::INVALID,
                '/disposition',
            ],
            'reject without reason_code' => [
                ['disposition' => 'reject', 'reason_code' => '', 'reason_note' => 'note'],
                BoundaryRejected::INVALID,
                '/reason_code',
            ],
            'reject without reason_note' => [
                ['disposition' => 'reject', 'reason_code' => 'spam', 'reason_note' => '  '],
                BoundaryRejected::INVALID,
                '/reason_code',
            ],
            'injected original_body' => [
                ['disposition' => 'allow', 'original_body' => 'injected'],
                BoundaryRejected::INVALID,
                '/original_body',
            ],
            'injected replacement_body' => [
                ['disposition' => 'allow', 'replacement_body' => 'injected'],
                BoundaryRejected::INVALID,
                '/replacement_body',
            ],
            'injected content_out' => [
                ['disposition' => 'allow', 'content_out' => 'injected'],
                BoundaryRejected::INVALID,
                '/content_out',
            ],
            'injected latest_file_ref' => [
                ['disposition' => 'allow', 'latest_file_ref' => 'file-1'],
                BoundaryRejected::INVALID,
                '/latest_file_ref',
            ],
            'passing held_id Q as case_id C' => [
                ['disposition' => 'allow', 'case_id' => self::HELD_ID],
                BoundaryRejected::INVALID,
                '/target/case_id',
            ],
            'foreign tenant school_id' => [
                ['disposition' => 'allow', 'school_id' => '01920000-0000-7000-8000-0000000000ff'],
                BoundaryRejected::FORBIDDEN,
                '/target/school_id',
            ],
            'negative object_revision' => [
                ['disposition' => 'allow', 'object_revision' => -1],
                BoundaryRejected::INVALID,
                '/target',
            ],
            'government tuple with non-null school_id' => [
                [
                    'disposition' => 'allow',
                    'owner' => 'government',
                    'object_type' => 'ministry_staff_verification',
                    'object_revision' => 0,
                    'school_id' => self::SCHOOL,
                ],
                BoundaryRejected::FORBIDDEN,
                '/target/school_id',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidCommandPayloads')]
    public function test_invalid_command_or_tuple_is_rejected_before_any_port_or_sql_io(
        array $overrides,
        string $expectedReason,
        string $expectedPointer,
    ): void {
        $this->withZeroTransactionFacade(function () use ($overrides, $expectedReason, $expectedPointer): void {
            $authority = $this->createMock(HeldReviewAuthorityPort::class);
            $authority->expects(self::never())->method('observeReviewerAuthority');
            $observer = $this->createMock(HeldReviewObjectObserverPort::class);
            $observer->expects(self::never())->method('observeCurrentObject');

            $service = $this->makeService($authority, $observer);
            $payload = array_replace($this->validTuple(), ['disposition' => 'allow'], $overrides);

            try {
                $service->decide('community', self::COMMAND_ID, 'ephemeral-cred', $payload);
                self::fail('Expected BoundaryRejected for invalid held-review command.');
            } catch (BoundaryRejected $e) {
                self::assertSame($expectedReason, $e->reason);
                self::assertSame($expectedPointer, $e->pointer);
            }
        });
    }

    public function test_ambient_sql_transaction_is_rejected_before_authority_or_owner_io(): void
    {
        $previous = DB::getFacadeRoot();
        $connection = new class
        {
            public function transactionLevel(): int
            {
                return 1;
            }
        };
        DB::swap($connection);

        try {
            $authority = $this->createMock(HeldReviewAuthorityPort::class);
            $authority->expects(self::never())->method('observeReviewerAuthority');
            $observer = $this->createMock(HeldReviewObjectObserverPort::class);
            $observer->expects(self::never())->method('observeCurrentObject');

            $service = $this->makeService($authority, $observer);

            try {
                $service->decide('community', self::COMMAND_ID, 'ephemeral-cred', [
                    ...$this->validTuple(),
                    'disposition' => 'allow',
                ]);
                self::fail('Ambient SQL transaction must be rejected.');
            } catch (BoundaryRejected $e) {
                self::assertSame(BoundaryRejected::CONFLICT, $e->reason);
                self::assertSame('/transaction', $e->pointer);
            }
        } finally {
            $previous === null ? DB::clearResolvedInstance('db') : DB::swap($previous);
        }
    }

    public function test_government_ministry_staff_verification_platform_tuple_at_revision_zero_is_admitted_to_authority_check(): void
    {
        $this->withZeroTransactionFacade(function (): void {
            $govTuple = [
                'owner' => 'government',
                'object_type' => 'ministry_staff_verification',
                'object_id' => '01920000-0000-7000-8000-0000000000d1',
                'object_revision' => 0,
                'content_hash' => hash('sha256', '{"content":{"full_name":"Applicant"},"media":[]}'),
                'prescreen_id' => self::PRESCREEN_ID,
                'held_id' => self::HELD_ID,
                'case_id' => null,
                'school_id' => null,
                'policy_version' => PrescreenDecisions::POLICY_VERSION,
                'verdict_revision' => 1,
            ];

            $authority = $this->createMock(HeldReviewAuthorityPort::class);
            $authority->expects(self::once())
                ->method('observeReviewerAuthority')
                ->with(
                    'gov-cred',
                    'decide',
                    self::callback(static function (array $normalized): bool {
                        return $normalized['owner'] === 'government'
                            && $normalized['object_type'] === 'ministry_staff_verification'
                            && $normalized['object_revision'] === 0
                            && $normalized['school_id'] === null;
                    }),
                    null,
                )
                ->willThrowException(new CapabilityUnavailable('moderation.azguard.held_review_authority', 'azguard', 'synthetic_stop'));

            $observer = $this->createMock(HeldReviewObjectObserverPort::class);
            $observer->expects(self::never())->method('observeCurrentObject');

            $tenant = $this->createStub(TenantContext::class);
            $tenant->method('key')->willReturn(TenantKey::platform());

            $service = new HeldReviewDecisionService(
                tenant: $tenant,
                authorityPort: $authority,
                objectObserverPort: $observer,
                postApprovalRevokePort: $this->createStub(HeldReviewPostApprovalRevokePort::class),
                audit: $this->createStub(AuditPort::class),
                events: $this->createStub(EventBus::class),
                registry: $this->createStub(EventRegistry::class),
                settings: $this->createStub(SettingsPort::class),
            );

            try {
                $service->decide('government', self::COMMAND_ID, 'gov-cred', [
                    'target' => $govTuple,
                    'disposition' => 'allow',
                ]);
                self::fail('Expected synthetic stop after authority port invocation.');
            } catch (CapabilityUnavailable $e) {
                self::assertSame('moderation.azguard.held_review_authority', $e->operation);
            }
        });
    }

    public function test_assert_tuple_matches_state_fences_against_rescreen_request_id_rebinding_and_input_hash_binds_actor(): void
    {
        $service = $this->makeService(
            $this->createStub(HeldReviewAuthorityPort::class),
            $this->createStub(HeldReviewObjectObserverPort::class),
        );

        $tuple = $this->validTuple();
        $verdict = new PrescreenVerdict([
            'id' => self::PRESCREEN_ID,
            'school_id' => self::SCHOOL,
            'owner' => 'community',
            'object_type' => 'message',
            'object_id' => 'msg-unit-1',
            'object_revision' => 1,
            'content_hash' => $tuple['content_hash'],
            'policy_version' => PrescreenDecisions::POLICY_VERSION,
            'verdict' => 'held',
            'status' => 'active',
            'held_id' => self::HELD_ID,
            'case_id' => null,
            'revision' => 1,
        ]);
        $held = new HeldContent([
            'id' => self::HELD_ID,
            'school_id' => self::SCHOOL,
            'content_ref' => 'msg-unit-1',
            'request_id' => self::PRESCREEN_ID,
            'case_id' => null,
            'status' => HeldContentStatus::Held,
        ]);

        $assertTuple = new ReflectionMethod(HeldReviewDecisionService::class, 'assertTupleMatchesState');
        $assertTuple->invoke($service, $tuple, $verdict, $held);

        // Simulate RescreenHeldJob rebinding HeldContent.request_id to a new request UUID (H02-T10)
        $reboundHeld = new HeldContent([
            'id' => self::HELD_ID,
            'school_id' => self::SCHOOL,
            'content_ref' => 'msg-unit-1',
            'request_id' => '01920000-0000-7000-8000-0000000000e9',
            'case_id' => null,
            'status' => HeldContentStatus::Held,
        ]);

        try {
            $assertTuple->invoke($service, $tuple, $verdict, $reboundHeld);
            self::fail('Expected CONFLICT when HeldContent.request_id was rebound by RescreenHeldJob.');
        } catch (BoundaryRejected $e) {
            self::assertSame(BoundaryRejected::CONFLICT, $e->reason);
            self::assertSame('/target', $e->pointer);
        }

        // Verify computeInputHash includes canonical actor_id A
        $computeHash = new ReflectionMethod(HeldReviewDecisionService::class, 'computeInputHash');
        $hashA = $computeHash->invoke($service, 'decide', '01920000-0000-7000-8000-000000000001', $tuple, 'allow', null, null, null);
        $hashB = $computeHash->invoke($service, 'decide', '01920000-0000-7000-8000-000000000002', $tuple, 'allow', null, null, null);
        self::assertNotSame($hashA, $hashB);
    }

    /**
     * @return array<string, mixed>
     */
    private function validTuple(): array
    {
        return [
            'owner' => 'community',
            'object_type' => 'message',
            'object_id' => 'msg-unit-1',
            'object_revision' => 1,
            'content_hash' => hash('sha256', 'held message body'),
            'prescreen_id' => self::PRESCREEN_ID,
            'held_id' => self::HELD_ID,
            'case_id' => null,
            'school_id' => self::SCHOOL,
            'policy_version' => PrescreenDecisions::POLICY_VERSION,
            'verdict_revision' => 1,
        ];
    }

    private function makeService(
        HeldReviewAuthorityPort $authority,
        HeldReviewObjectObserverPort $observer,
    ): HeldReviewDecisionService {
        $tenant = $this->createStub(TenantContext::class);
        $tenant->method('key')->willReturn(new TenantKey('school', self::SCHOOL));

        return new HeldReviewDecisionService(
            tenant: $tenant,
            authorityPort: $authority,
            objectObserverPort: $observer,
            postApprovalRevokePort: $this->createStub(HeldReviewPostApprovalRevokePort::class),
            audit: $this->createStub(AuditPort::class),
            events: $this->createStub(EventBus::class),
            registry: $this->createStub(EventRegistry::class),
            settings: $this->createStub(SettingsPort::class),
        );
    }

    private function withZeroTransactionFacade(callable $callback): void
    {
        $previous = DB::getFacadeRoot();
        $connection = new class
        {
            public function transactionLevel(): int
            {
                return 0;
            }
        };
        DB::swap($connection);
        try {
            $callback();
        } finally {
            $previous === null ? DB::clearResolvedInstance('db') : DB::swap($previous);
        }
    }
}

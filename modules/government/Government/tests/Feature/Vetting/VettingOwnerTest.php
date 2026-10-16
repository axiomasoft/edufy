<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Vetting;

use Closure;
use Composer\Autoload\ClassLoader;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Testing\DoubleServer;
use Government\Application\Ports\Files\ReplaceAttachments;
use Government\Application\Ports\Identity\AccountReader;
use Government\Application\Ports\Identity\PlatformAdministratorDirectory;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\PrescreenPort;
use Government\Contracts\MinistryVettingProcess;
use Government\Contracts\PreparedFileBinding;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Infrastructure\Clients\Moderation\HttpPrescreenPort;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;
use RuntimeException;

/**
 * C2.1 item 4: vetting reads online Identity facts and the current moderation verdict only. An unanswered Identity
 * read creates nothing; an unavailable/incomplete prescreen and a verdict for an older request are never an approval.
 */
final class VettingOwnerTest extends ServiceTestCase
{
    /** @var array<string, bool> */
    private array $admins = [];

    private bool $identityDown = false;

    /** @var Closure(array<string, mixed>): array<string, mixed> */
    private Closure $prescreen;

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_unavailable_prescreen_is_never_an_approval(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $this->prescreen = fn (array $v): array => throw new CapabilityUnavailable('government.school.prescreen_port.start', 'moderation', 'pending:C5.1');
        $this->platform(function () use ($candidate, $reviewer, $basis): void {
            $id = $this->process()->submit(payload: $basis, actorId: $candidate);
            $this->process()->startPrescreen(verificationId: $id);
            $this->assertFalse(MinistryStaffVerification::query()->findOrFail($id)->prescreen_completed);
            $this->assertDenied(fn () => $this->process()->fire(edge: 'gov_vetting.approve', verificationId: $id,
                payload: ['basis_verified' => true, 'basis_verified_offline' => true, 'prescreen_completed' => true], actorId: $reviewer));
            $this->assertSame(0, MinistryStaff::query()->count());
        });
    }

    public function test_a_late_verdict_for_an_older_request_is_rejected_and_only_the_current_one_counts(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $this->prescreen = fn (array $v): array => ['verdict' => 'hold', 'case_id' => 'case-1', 'request_id' => $v['request_id']];
        $this->platform(function () use ($candidate, $reviewer, $basis): void {
            $id = $this->process()->submit(payload: $basis, actorId: $candidate);
            $this->assertSame('prescreen_hold', $this->process()->startPrescreen(verificationId: $id));
            $old = MinistryStaffVerification::query()->findOrFail($id)->request_id;
            $this->assertSame('in_review', $this->process()->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'case-1', 'request_id' => $old]));
            $this->process()->fire(edge: 'gov_vetting.request_changes', verificationId: $id, payload: ['review_notes' => 'replace'], actorId: $reviewer);
            $this->process()->fire(edge: 'gov_vetting.resubmit', verificationId: $id, payload: $basis, actorId: $candidate);
            $this->assertSame('prescreen_hold', $this->process()->startPrescreen(verificationId: $id));

            $this->assertDenied(fn () => $this->process()->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'case-1', 'request_id' => $old]));
            $this->assertDenied(fn () => $this->process()->fire(edge: 'gov_vetting.approve', verificationId: $id,
                payload: ['basis_verified' => true, 'basis_verified_offline' => true], actorId: $reviewer));

            $current = MinistryStaffVerification::query()->findOrFail($id)->request_id;
            $this->assertNotSame($old, $current);
            $this->assertSame('in_review', $this->process()->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'case-1', 'request_id' => $current]));
            $this->assertSame('approved', $this->process()->fire(edge: 'gov_vetting.approve', verificationId: $id,
                payload: ['basis_verified' => true, 'basis_verified_offline' => true], actorId: $reviewer));
            $this->assertSame(1, MinistryStaff::query()->where('user_id', $candidate)->where('is_active', true)->count());
        });
    }

    public function test_http_human_hold_survives_reload_and_only_matching_resolution_unlocks_review(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $contracts = __DIR__;
        while (! is_dir($contracts.'/contracts/moderation') && $contracts !== dirname($contracts)) {
            $contracts = dirname($contracts);
        }
        $catalog = new ContractCatalog($contracts.'/contracts');
        $autoload = dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $double = (new DoubleServer($catalog->contractsDir, 'moderation', 'government',
            sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/gov-hold-'.bin2hex(random_bytes(4)), $autoload))->start();
        $requestId = CallContext::uuid();
        $caseId = CallContext::uuid();
        try {
            // Exact Moderation response shape, with other owner facts explicitly doubled by world().
            $double->plan(['moderation.prescreen.request' => ['scenario' => 'success', 'data' => ['result' => [
                'prescreen_id' => $requestId, 'verdict' => 'held', 'status' => 'active', 'complete' => false, 'current' => true,
                'object_revision' => 0, 'policy_version' => 1, 'revision' => 1, 'held_id' => $caseId, 'reasons' => ['Human review required.'],
            ]]]]);
            $this->app->instance(PrescreenPort::class, new HttpPrescreenPort(new WireClient($catalog, $double->endpoint()),
                fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(),
                    ['type' => 'platform', 'owner' => 'moderation', 'id' => null, 'purpose' => $purpose])));
            $this->platform(function () use ($candidate, $reviewer, $basis, $requestId, $caseId, $double): void {
                $id = $this->process()->submit($basis, $candidate);
                $this->assertSame('prescreen_hold', $this->process()->startPrescreen($id));
                $stored = MinistryStaffVerification::query()->findOrFail($id);
                $this->assertSame($requestId, $stored->request_id);
                $this->assertSame($caseId, $stored->case_id);
                $this->assertFalse($stored->prescreen_completed);
                $approval = ['basis_verified' => true, 'basis_verified_offline' => true, 'prescreen_completed' => true];
                $this->assertDenied(fn () => $this->process()->fire('gov_vetting.approve', $id, $approval, $reviewer));
                $this->assertSame(0, MinistryStaff::query()->count());
                $resolution = ['verdict' => 'allow', 'request_id' => $requestId, 'case_id' => $caseId];
                $this->assertDenied(fn () => $this->process()->applyModerationResolution($id, [...$resolution, 'case_id' => CallContext::uuid()]));
                $this->assertDenied(fn () => $this->process()->applyModerationResolution($id, [...$resolution, 'request_id' => CallContext::uuid()]));
                $this->assertSame('prescreen_hold', MinistryStaffVerification::query()->findOrFail($id)->status);
                // A newly resolved process reads the persisted owner IDs, not the adapter's transient response.
                $this->app->forgetInstance(MinistryVettingProcess::class);
                $this->assertSame('in_review', $this->process()->applyModerationResolution($id, $resolution));
                $this->assertTrue(MinistryStaffVerification::query()->findOrFail($id)->prescreen_completed);
                $this->assertSame(0, MinistryStaff::query()->count());
                $this->process()->fire('gov_vetting.request_changes', $id, [], $reviewer);
                $this->process()->fire('gov_vetting.resubmit', $id, [...$basis, 'basis_reference' => 'Changed order'], $candidate);
                $nextRequest = CallContext::uuid();
                $nextCase = CallContext::uuid();
                $double->plan(['moderation.prescreen.request' => ['scenario' => 'success', 'data' => ['result' => [
                    'prescreen_id' => $nextRequest, 'verdict' => 'held', 'status' => 'active', 'complete' => false, 'current' => true,
                    'object_revision' => 1, 'policy_version' => 1, 'revision' => 1, 'held_id' => $nextCase, 'reasons' => [],
                ]]]]);
                $this->assertSame('prescreen_hold', $this->process()->startPrescreen($id));
                $this->assertSame(1, MinistryStaffVerification::query()->findOrFail($id)->basis_revision);
                $this->assertSame($nextRequest, MinistryStaffVerification::query()->findOrFail($id)->request_id);
                $this->assertDenied(fn () => $this->process()->applyModerationResolution($id, $resolution));
                $this->assertSame('in_review', $this->process()->applyModerationResolution($id,
                    ['verdict' => 'allow', 'request_id' => $nextRequest, 'case_id' => $nextCase]));
                $this->assertSame('approved', $this->process()->fire('gov_vetting.approve', $id, $approval, $reviewer));
                $this->assertSame(1, MinistryStaff::query()->where('user_id', $candidate)->where('is_active', true)->count());
            });
        } finally {
            $double->stop();
        }
    }

    public function test_identity_outage_creates_nothing_and_a_non_administrator_cannot_review(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $this->prescreen = fn (array $v): array => ['verdict' => 'allow', 'request_id' => $v['request_id']];
        $this->platform(function () use ($candidate, $reviewer, $basis): void {
            $this->identityDown = true;
            $this->assertDenied(fn () => $this->process()->submit(payload: $basis, actorId: $candidate));
            $this->assertSame(0, MinistryStaffVerification::query()->count());

            $this->identityDown = false;
            $id = $this->process()->submit(payload: $basis, actorId: $candidate);
            $this->assertSame('in_review', $this->process()->startPrescreen(verificationId: $id));
            $this->admins[$reviewer] = false;
            $this->assertDenied(fn () => $this->process()->fire(edge: 'gov_vetting.approve', verificationId: $id,
                payload: ['basis_verified' => true, 'basis_verified_offline' => true], actorId: $reviewer));
            $this->assertSame(0, MinistryStaff::query()->count());
        });
    }

    public function test_resubmission_versions_the_snapshot_and_rejects_a_late_result_even_with_the_current_request_id(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $seen = [];
        $this->prescreen = function (array $v) use (&$seen): array {
            $seen[] = $v;

            return ['verdict' => 'allow', 'request_id' => $v['request_id']];
        };
        $this->platform(function () use ($candidate, $reviewer, $basis, &$seen): void {
            $id = $this->process()->submit([...$basis, 'basis_revision' => 500], $candidate);
            $this->assertSame('in_review', $this->process()->startPrescreen($id));
            $this->assertSame(0, $seen[0]['basis_revision']);
            $this->process()->fire('gov_vetting.request_changes', $id, [], $reviewer);
            $changed = [...$basis, 'basis_reference' => 'Order 13 of 2026-09-26', 'basis_revision' => 0];
            $this->process()->fire('gov_vetting.resubmit', $id, $changed, $candidate);
            $stored = MinistryStaffVerification::query()->findOrFail($id);
            $this->assertSame(1, $stored->basis_revision);
            $this->assertNull($stored->request_id);
            $this->assertNull($stored->case_id);
            $this->assertFalse($stored->prescreen_completed);
            $this->prescreen = function (array $v) use (&$seen, $id): array {
                $seen[] = $v;
                $this->assertDenied(fn () => app(StateMachinePort::class)->fire(
                    edge: 'gov_vetting.prescreen_allow', subjectType: 'gov_vetting', subjectId: $id,
                    payload: ['verdict' => 'allow', '_expected_request_id' => $v['request_id'], '_expected_basis_revision' => 0]));
                $this->assertSame('prescreen', MinistryStaffVerification::query()->findOrFail($id)->status);

                return ['verdict' => 'hold', 'request_id' => $v['request_id'], 'case_id' => 'revision-one-case'];
            };
            $this->assertSame('prescreen_hold', $this->process()->startPrescreen($id));
            $this->assertSame(1, $seen[1]['basis_revision']);
            $this->assertSame($changed['basis_reference'], $seen[1]['content']['text']);
            $this->assertNotSame($seen[0]['request_id'], $seen[1]['request_id']);
            $this->assertDenied(fn () => $this->process()->applyModerationResolution($id,
                ['verdict' => 'allow', 'request_id' => $seen[0]['request_id'], 'case_id' => 'revision-one-case']));
            $this->assertFalse(MinistryStaffVerification::query()->findOrFail($id)->prescreen_completed);
            $this->assertSame(0, MinistryStaff::query()->count());
        });
    }

    public function test_basis_revision_is_atomic_and_used_revisions_refuse_destructive_downgrade(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $this->prescreen = fn (array $v): array => ['verdict' => 'allow', 'request_id' => $v['request_id']];
        $this->platform(function () use ($candidate, $reviewer, $basis): void {
            $id = $this->process()->submit($basis, $candidate);
            $this->assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
            $this->assertDenied(fn () => MinistryStaffVerification::query()->findOrFail($id)->update(['basis_reference' => 'Unversioned change']));
            $this->assertDenied(fn () => MinistryStaffVerification::query()->findOrFail($id)->update(['basis_revision' => 1]));
            $this->process()->startPrescreen($id);
            $this->process()->fire('gov_vetting.request_changes', $id, [], $reviewer);
            $files = $this->createMock(ReplaceAttachments::class);
            $files->method('replace')->willThrowException(new RuntimeException('fixture Files failure'));
            $this->app->instance(ReplaceAttachments::class, $files);
            $changed = [...$basis, 'basis_reference' => 'Replacement order'];
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.resubmit', $id, $changed, $candidate));
            $stored = MinistryStaffVerification::query()->findOrFail($id);
            $this->assertSame(0, $stored->basis_revision);
            $this->assertSame($basis['basis_reference'], $stored->basis_reference);
            $this->assertSame('changes_requested', $stored->status);
            $this->app->instance(ReplaceAttachments::class, $this->createMock(ReplaceAttachments::class));
            $this->process()->fire('gov_vetting.resubmit', $id, $changed, $candidate);
            $this->assertSame(1, MinistryStaffVerification::query()->findOrFail($id)->basis_revision);
            $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_16_200000_version_vetting_basis.php';
            // Keep the runtime connection fixed (A01); only the downgrade DDL uses the separate fixture administrator.
            DB::setDefaultConnection('fixture_admin');
            try {
                $this->expectException(QueryException::class);
                $migration->down();
            } finally {
                DB::setDefaultConnection('pgsql');
                $this->assertSame(1, MinistryStaffVerification::query()->findOrFail($id)->basis_revision);
            }
        });
    }

    public function test_files_prepare_authority_is_bound_to_current_reviewer_ministry_purpose_and_basis_revision(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $this->prescreen = fn (array $v): array => ['verdict' => 'allow', 'request_id' => $v['request_id']];
        $this->configureVettingVisibility();
        $this->platform(function () use ($candidate, $reviewer, $basis): void {
            $documentary = [...$basis, 'basis_file_id' => CallContext::uuid()];
            $id = $this->process()->submit($documentary, $candidate);
            $scope = ['type' => 'government', 'owner' => 'government', 'id' => $basis['ministry_id'], 'purpose' => 'attachments.prepare'];
            $payload = ['object_type' => 'ministry_staff_verification', 'object_id' => $id, 'account_id' => $reviewer];
            $this->assertFalse($this->vettingVisibility($scope, $payload)->json('data.result.visible'), 'submitted is not ready for prepare');
            $this->process()->startPrescreen($id);
            $this->assertSame(['visible' => true, 'revision' => 0], $this->vettingVisibility($scope, $payload)->json('data.result'));
            foreach ([
                [...$payload, 'account_id' => $candidate],
                [...$payload, 'account_id' => CallContext::uuid()],
                [...$payload, 'object_id' => CallContext::uuid()],
                [...$payload, 'object_type' => MinistryStaffVerification::class],
            ] as $denied) {
                $this->assertFalse($this->vettingVisibility($scope, $denied)->json('data.result.visible'));
            }
            foreach ([
                [...$scope, 'id' => CallContext::uuid()], [...$scope, 'id' => null],
                [...$scope, 'type' => 'school'], [...$scope, 'owner' => 'files'],
                [...$scope, 'purpose' => 'downloads.authorize'], [...$scope, 'purpose' => 'replace_attachments.replace'],
            ] as $denied) {
                $this->assertFalse($this->vettingVisibility($denied, $payload)->json('data.result.visible'));
            }
            $this->assertFalse($this->vettingVisibility($scope, $payload, 'government-vetting-school-test-secret-32b')->json('data.result.visible'), 'only canonical account assertions from Files are admitted');
            $this->admins[$reviewer] = false;
            $this->assertFalse($this->vettingVisibility($scope, $payload)->json('data.result.visible'), 'revoked reviewer');
            $this->admins[$reviewer] = true;
            $this->identityDown = true;
            $this->vettingVisibility($scope, $payload)->assertStatus(503);
            $this->identityDown = false;
            $this->process()->fire('gov_vetting.request_changes', $id, [], $reviewer);
            $this->assertFalse($this->vettingVisibility($scope, $payload)->json('data.result.visible'), 'changes requested');
            $this->process()->fire('gov_vetting.resubmit', $id, [...$documentary, 'basis_reference' => 'New documentary order'], $candidate);
            $this->assertFalse($this->vettingVisibility($scope, $payload)->json('data.result.visible'), 'resubmit clears completion');
            $this->process()->startPrescreen($id);
            $this->assertSame(['visible' => true, 'revision' => 1], $this->vettingVisibility($scope, $payload)->json('data.result'));
            $this->process()->fire('gov_vetting.withdraw', $id, [], $candidate);
            $this->assertFalse($this->vettingVisibility($scope, $payload)->json('data.result.visible'), 'withdrawn verification');
            $this->assertSame(0, MinistryStaff::query()->count(), 'prepare visibility creates no membership');
        });
    }

    public function test_files_prepare_denies_incomplete_prescreen_and_an_offline_basis(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $this->prescreen = fn (array $v): array => throw new CapabilityUnavailable('government.moderation.prescreen.request', 'moderation', 'fixture outage');
        $this->configureVettingVisibility();
        $this->platform(function () use ($candidate, $reviewer, $basis): void {
            $id = $this->process()->submit([...$basis, 'basis_file_id' => CallContext::uuid()], $candidate);
            $scope = ['type' => 'government', 'owner' => 'government', 'id' => $basis['ministry_id'], 'purpose' => 'attachments.prepare'];
            $payload = ['object_type' => 'ministry_staff_verification', 'object_id' => $id, 'account_id' => $reviewer];
            $this->process()->startPrescreen($id);
            $this->assertFalse($this->vettingVisibility($scope, $payload)->json('data.result.visible'), 'incomplete prescreen');
            $this->process()->fire('gov_vetting.request_changes', $id, [], $reviewer);
            $this->process()->fire('gov_vetting.resubmit', $id, $basis, $candidate);
            $this->prescreen = fn (array $v): array => ['verdict' => 'allow', 'request_id' => $v['request_id']];
            $this->process()->startPrescreen($id);
            $this->assertFalse($this->vettingVisibility($scope, $payload)->json('data.result.visible'), 'no documentary file');
        });
    }

    private function configureVettingVisibility(): void
    {
        config()->set('government.wire.credentials', [
            ['caller' => 'files', 'sha256' => hash('sha256', 'government-vetting-files-test-secret-32b'),
                'operations' => ['government.visibility.check'], 'testing' => true],
            ['caller' => 'school', 'sha256' => hash('sha256', 'government-vetting-school-test-secret-32b'),
                'operations' => ['government.visibility.check'], 'testing' => true],
        ]);
        $this->app->forgetInstance(WireKernel::class);
    }

    /**
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $payload
     */
    private function vettingVisibility(array $scope, array $payload, string $secret = 'government-vetting-files-test-secret-32b'): TestResponse
    {
        return $this->withToken($secret)->postJson('/internal/v1/visibility/check', [
            'operation_id' => CallContext::uuid(), 'correlation_id' => CallContext::uuid(), 'causation_id' => null,
            'actor_credential' => null, 'scope' => $scope, 'reason' => null, 'payload' => $payload,
        ]);
    }

    public function test_approval_receipt_rechecks_reviewer_before_lookup_and_never_trusts_a_payload_hash(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $this->prescreen = fn (array $v): array => ['verdict' => 'allow', 'request_id' => $v['request_id']];
        $this->platform(function () use ($candidate, $reviewer, $basis): void {
            $id = $this->process()->submit($basis, $candidate);
            $this->process()->startPrescreen($id);
            $this->process()->fire('gov_vetting.approve', $id, ['basis_verified' => true, 'basis_verified_offline' => true], $reviewer);
            $binding = new class implements PreparedFileBinding
            {
                public array $hashes = [];

                public function stored(string $objectType, string $objectId, string $operationId, string $requestHash): ?string
                {
                    $this->hashes[] = $requestHash;

                    return 'approved';
                }

                public function commit(string $actorId, string $objectType, string $objectId, string $scopeType, ?string $scopeId, string $operationId, int $expectedRevision, string $requestHash): void
                {
                    throw new LogicException('Replay must not mutate.');
                }

                public function retry(callable $command): mixed
                {
                    throw new LogicException('Replay must not run a mutation.');
                }
            };
            app()->instance(PreparedFileBinding::class, $binding);
            $payload = ['prepared_operation_id' => '01920000-0000-7000-8000-0000000000f1', 'expected_revision' => 1,
                'basis_verified' => true, 'basis_verified_offline' => true, 'request_hash' => str_repeat('a', 64)];
            $this->assertSame('approved', $this->process()->fire('gov_vetting.approve', $id, $payload, $reviewer));
            $this->assertNotSame($payload['request_hash'], $binding->hashes[0]);
            $this->assertSame('approved', $this->process()->fire('gov_vetting.approve', $id, [...$payload, 'request_hash' => str_repeat('b', 64)], $reviewer));
            $this->assertSame($binding->hashes[0], $binding->hashes[1]);
            $this->admins[$reviewer] = false;
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.approve', $id, $payload, $reviewer));
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.approve', $id, $payload, $candidate));
            $this->assertCount(2, $binding->hashes);
            $this->assertSame(1, MinistryStaff::query()->count());
        });
    }

    /** @return array{string, string, array<string, string>} */
    private function world(): array
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->travelTo(now()->setDate(2026, 9, 26)->startOfDay());
        [$candidate, $reviewer] = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $this->admins = [$candidate => false, $reviewer => true];
        $test = $this;
        $identity = new class($test) implements AccountReader, PlatformAdministratorDirectory
        {
            public function __construct(private VettingOwnerTest $test) {}

            public function notificationRecipientIds(array $userIds): array
            {
                return $this->test->known($userIds);
            }

            public function exists(string $userId): bool
            {
                return $this->test->known([$userId]) !== [];
            }

            public function isPlatformAdministrator(string $userId): bool
            {
                return $this->test->admin($userId);
            }

            public function administratorIds(): array
            {
                return $this->test->adminIds();
            }
        };
        $this->app->instance(AccountReader::class, $identity);
        $this->app->instance(PlatformAdministratorDirectory::class, $identity);
        $this->app->instance(ReplaceAttachments::class, $this->createMock(ReplaceAttachments::class));
        $settings = $this->createMock(SettingsPort::class);
        $settings->method('resolve')->willReturnCallback(fn (string $key): ?int => $key === 'gov.appointment_max_months' ? 18 : null);
        $this->app->instance(SettingsPort::class, $settings);
        $this->app->instance(PrescreenPort::class, new class($test) implements PrescreenPort
        {
            public function __construct(private VettingOwnerTest $test) {}

            public function start(array $verification): array
            {
                return $this->test->screen($verification);
            }
        });
        $ministry = Ministry::factory()->create()->id;

        return [$candidate, $reviewer, ['user_id' => $candidate, 'ministry_id' => $ministry, 'basis_kind' => 'order',
            'basis_reference' => 'Order 12 of 2026-09-26', 'requested_until' => '2028-03-26']];
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function known(array $ids): array
    {
        if ($this->identityDown) {
            throw new CapabilityUnavailable('government.identity.account_reader.exists', 'identity', 'wire:unavailable:not_applied');
        }

        return array_values(array_filter($ids, fn (string $id): bool => array_key_exists($id, $this->admins)));
    }

    public function admin(string $id): bool
    {
        if ($this->identityDown) {
            throw new CapabilityUnavailable('government.identity.account_reader.is_platform_administrator', 'identity', 'wire:unavailable:not_applied');
        }

        return $this->admins[$id] ?? false;
    }

    /** @return list<string> */
    public function adminIds(): array
    {
        return array_keys(array_filter($this->admins));
    }

    /**
     * @param  array<string, mixed>  $verification
     * @return array<string, mixed>
     */
    public function screen(array $verification): array
    {
        return ($this->prescreen)($verification);
    }

    private function process(): MinistryVettingProcess
    {
        return app(MinistryVettingProcess::class);
    }

    private function platform(Closure $run): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), operation: $run);
    }

    private function assertDenied(Closure $run): void
    {
        try {
            $run();
        } catch (LogicException|RuntimeException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('expected the vetting step to be denied');
    }
}

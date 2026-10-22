<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Vetting;

use Closure;
use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Testing\DoubleServer;
use Government\Application\Ports\Files\ReplaceAttachments;
use Government\Application\Ports\Identity\AccountReader;
use Government\Application\Ports\Identity\PlatformAdministratorDirectory;
use Government\Application\Ports\Moderation\CurrentPrescreen;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\PrescreenPort;
use Government\Application\Vetting\VettingOwnerReads;
use Government\Contracts\MinistryVettingProcess;
use Government\Contracts\PreparedFileBinding;
use Government\Contracts\VettingOwnerFacts;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Infrastructure\Clients\Files\HttpFilesReplaceAttachments;
use Government\Infrastructure\Clients\Moderation\HttpPrescreenPort;
use Government\Infrastructure\Settings\PolicySnapshotSettings;
use GuzzleHttp\ClientInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;
use RuntimeException;

/**
 * Vetting reads online Identity facts and the current moderation verdict only. An unanswered Identity
 * read creates nothing; an unavailable/incomplete prescreen and a verdict for an older request are never an approval.
 */
final class VettingOwnerTest extends ServiceTestCase
{
    /** @var array<string, bool> */
    private array $admins = [];

    private bool $identityDown = false;

    /** @var list<string> */
    private array $ownerCalls = [];

    private ?Closure $ownerReadHook = null;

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
        $this->prescreen = fn (array $v): array => throw new CapabilityUnavailable('government.school.prescreen_port.start', 'moderation', 'pending:government.school.prescreen_port.start');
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
            $changed = [...$basis, 'basis_reference' => 'Replacement order', 'basis_file_id' => CallContext::uuid()];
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

    public function test_ambient_transactions_refuse_entry_before_owner_io_or_prescreen_state_changes(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $this->prescreen = fn (array $v): array => ['verdict' => 'allow'];
        $this->platform(function () use ($candidate, $reviewer, $basis): void {
            $id = $this->process()->submit($basis, $candidate);
            $before = $this->ownerCalls;
            foreach ([
                fn () => $this->process()->submit($basis, $candidate),
                fn () => $this->process()->startPrescreen($id),
                fn () => $this->process()->fire('gov_vetting.request_changes', $id, [], $reviewer),
                fn () => $this->process()->fire('gov_vetting.approve', $id, ['prepared_operation_id' => CallContext::uuid()], $reviewer),
                fn () => $this->process()->applyModerationResolution($id, ['verdict' => 'allow']),
            ] as $command) {
                try {
                    DB::transaction($command);
                    $this->fail('Ambient transaction was admitted.');
                } catch (LogicException $error) {
                    $this->assertStringContainsString('outside a caller transaction', $error->getMessage());
                }
                $this->assertSame($before, $this->ownerCalls);
                $this->assertSame('submitted', MinistryStaffVerification::query()->findOrFail($id)->status);
            }
            $this->assertSame('in_review', $this->process()->startPrescreen($id));
        });
    }

    public function test_domain_owner_facts_share_one_command_scope_and_clear_on_success_and_failure(): void
    {
        [$candidate] = $this->world();
        $reads = app(VettingOwnerReads::class);
        $facts = app(VettingOwnerFacts::class);
        $this->assertSame($reads, $facts);
        $this->assertSame($facts, app(VettingOwnerFacts::class));
        $this->platform(function () use ($candidate, $reads, $facts): void {
            foreach ([false, true] as $fail) {
                try {
                    $reads->run(fn (): bool => $facts->exists($candidate, fn (): bool => $this->known([$candidate]) !== []),
                        function () use ($candidate, $facts, $fail): void {
                            DB::transaction(function () use ($candidate, $facts, $fail): void {
                                $this->assertTrue($facts->exists($candidate, fn (): bool => throw new RuntimeException('Unexpected owner IO under SQL.')));
                                if ($fail) {
                                    throw new RuntimeException('Abort observed command.');
                                }
                            });
                        });
                } catch (RuntimeException $error) {
                    $this->assertTrue($fail);
                    $this->assertSame('Abort observed command.', $error->getMessage());
                }
                // A later direct call must read again, including after an aborted command.
                $this->assertFalse($facts->exists($candidate, fn (): bool => false));
                try {
                    DB::transaction(fn () => $facts->exists($candidate, fn (): bool => true));
                    $this->fail('An expired command observation survived under SQL.');
                } catch (LogicException $error) {
                    $this->assertStringContainsString('outside a caller transaction', $error->getMessage());
                }
            }
        });
    }

    public function test_files_http_refuses_transactions_before_context_or_transport_and_rolls_back_submission(): void
    {
        [$candidate, , $basis] = $this->world();
        $contracts = __DIR__;
        while (! is_dir($contracts.'/contracts/files') && $contracts !== dirname($contracts)) {
            $contracts = dirname($contracts);
        }
        $http = $this->createMock(ClientInterface::class);
        $http->expects($this->never())->method('request');
        $contextCalls = 0;
        $files = new HttpFilesReplaceAttachments(new WireClient(new ContractCatalog($contracts.'/contracts'),
            new OwnerEndpoint('government', 'files', 'http://127.0.0.1:9', str_repeat('a', 32), testing: true), http: $http),
            function (string $purpose) use (&$contextCalls): CallContext {
                $contextCalls++;

                return new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'government', 'owner' => 'files', 'id' => null, 'purpose' => $purpose]);
            });
        $this->app->instance(ReplaceAttachments::class, $files);
        $this->platform(function () use ($candidate, $basis, $files, &$contextCalls): void {
            $before = $this->durableCounts();
            $replace = fn () => $files->replace('case', CallContext::uuid(), []);
            foreach ([
                fn () => DB::transaction($replace),
                fn () => DB::transaction(fn () => DB::transaction($replace)),
                fn () => $this->process()->submit([...$basis, 'basis_file_id' => CallContext::uuid()], $candidate),
            ] as $command) {
                try {
                    $command();
                    $this->fail('Files HTTP was admitted inside SQL.');
                } catch (LogicException $error) {
                    $this->assertSame('Files replacement HTTP requires a call outside a transaction.', $error->getMessage());
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertSame(0, $contextCalls);
                $this->assertSame(0, MinistryStaffVerification::query()->count());
                $this->assertSame(0, MinistryStaff::query()->count());
                $this->assertSame($before, $this->durableCounts());
            }
        });
    }

    public function test_files_http_outside_transactions_keeps_success_and_wire_failure_behavior(): void
    {
        $this->world();
        $contracts = __DIR__;
        while (! is_dir($contracts.'/contracts/files') && $contracts !== dirname($contracts)) {
            $contracts = dirname($contracts);
        }
        $catalog = new ContractCatalog($contracts.'/contracts');
        $autoload = dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $double = (new DoubleServer($catalog->contractsDir, 'files', 'government',
            sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/gov-replace-'.bin2hex(random_bytes(4)), $autoload))->start();
        $contextCalls = 0;
        try {
            $files = new HttpFilesReplaceAttachments(new WireClient($catalog, $double->endpoint()),
                function (string $purpose) use (&$contextCalls): CallContext {
                    $this->ownerIO('files-context');
                    $this->assertSame('replace_attachments.replace', $purpose);
                    $contextCalls++;

                    return new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'government', 'owner' => 'files', 'id' => null, 'purpose' => $purpose]);
                });
            $this->platform(function () use ($files, $double, &$contextCalls): void {
                $double->plan([HttpFilesReplaceAttachments::OPERATION => ['scenario' => 'success']]);
                $files->replace('case', CallContext::uuid(), [7 => CallContext::uuid()]);
                $files->replace('case', CallContext::uuid(), []);
                $this->assertSame(2, $contextCalls);
                foreach (['reject', 'unavailable'] as $scenario) {
                    $double->plan([HttpFilesReplaceAttachments::OPERATION => ['scenario' => $scenario]]);
                    try {
                        $files->replace('case', CallContext::uuid(), []);
                        $this->fail('Files wire failure was accepted.');
                    } catch (CapabilityUnavailable $error) {
                        $this->assertStringContainsString('government.files.replace_attachments.replace', $error->getMessage());
                    }
                }
                $this->assertSame(4, $contextCalls);
            });
        } finally {
            $double->stop();
        }
    }

    public function test_pending_prescreen_resumes_the_same_remote_intent_after_recipient_outage(): void
    {
        [$candidate, , $basis] = $this->world();
        $contracts = __DIR__;
        while (! is_dir($contracts.'/contracts/moderation') && $contracts !== dirname($contracts)) {
            $contracts = dirname($contracts);
        }
        $catalog = new ContractCatalog($contracts.'/contracts');
        $autoload = dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $double = (new DoubleServer($catalog->contractsDir, 'moderation', 'government',
            sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/gov-resume-'.bin2hex(random_bytes(4)), $autoload))->start();
        $result = ['prescreen_id' => CallContext::uuid(), 'verdict' => 'allowed', 'status' => 'active', 'complete' => true,
            'current' => true, 'object_revision' => 0, 'policy_version' => 1, 'revision' => 1, 'held_id' => null, 'reasons' => []];
        try {
            $double->plan(['moderation.prescreen.request' => ['scenario' => 'success', 'data' => ['result' => $result]]]);
            $this->app->instance(PrescreenPort::class, new HttpPrescreenPort(new WireClient($catalog, $double->endpoint()),
                function (string $purpose): CallContext {
                    $this->ownerIO('prescreen');

                    return new CallContext(CallContext::uuid(), CallContext::uuid(),
                        ['type' => 'platform', 'owner' => 'moderation', 'id' => null, 'purpose' => $purpose]);
                }));
            $this->platform(function () use ($candidate, $basis, $double, $result): void {
                $id = $this->process()->submit($basis, $candidate);
                $this->ownerReadHook = function (string $owner): void {
                    if ($owner === 'administrators') {
                        $this->ownerReadHook = null;
                        throw new CapabilityUnavailable('government.identity.administrators', 'identity', 'fixture outage');
                    }
                };
                $this->assertDenied(fn () => $this->process()->startPrescreen($id));
                $pending = MinistryStaffVerification::query()->findOrFail($id);
                $this->assertSame('prescreen', $pending->status);
                $this->assertFalse($pending->prescreen_completed);
                $this->assertNotNull($pending->request_id);
                $double->plan(['moderation.prescreen.request' => ['scenario' => 'success',
                    'data' => ['result' => [...$result, 'verdict' => 'rejected']]]]);
                // A fresh operation would receive rejected; the saved operation replays the original allowed result.
                $this->assertSame('in_review', $this->process()->startPrescreen($id));
                // The pending operation is retained until the reply commits; later status uses the owner's verdict ID.
                $this->assertNotSame($pending->request_id, $result['prescreen_id']);
                $this->assertSame($result['prescreen_id'], $pending->fresh()->request_id);
                $this->assertTrue($pending->fresh()->prescreen_completed);
                $this->assertSame(1, $this->carrier('carrier_audit')->where('action', 'gov_vetting.start_prescreen')->count());
                $this->assertSame(1, $this->carrier('carrier_audit')->where('action', 'gov_vetting.prescreen_allow')->count());
                $before = $this->durableCounts();
                $this->assertDenied(fn () => $this->process()->startPrescreen($id));
                $this->assertSame($before, $this->durableCounts());
            });
        } finally {
            $double->stop();
        }
    }

    public function test_delayed_owner_reads_allow_an_independent_row_lock_and_revalidate_request_and_case(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $this->prescreen = fn (array $v): array => ['verdict' => 'allow'];
        $this->platform(function () use ($candidate, $reviewer, $basis): void {
            foreach (['request_id', 'case_id', 'prescreen_completed'] as $field) {
                $id = $this->process()->submit($basis, $candidate);
                $this->process()->startPrescreen($id);
                $this->ownerReadHook = function (string $owner) use ($id, $field): void {
                    if ($owner !== 'settings') {
                        return;
                    }
                    $this->ownerReadHook = null;
                    $this->probe($id, [$field => $field === 'prescreen_completed' ? false : CallContext::uuid()]);
                    usleep(10000);
                };
                $before = $this->durableCounts();
                $this->assertDenied(fn () => $this->process()->fire('gov_vetting.approve', $id,
                    ['basis_verified' => true, 'basis_verified_offline' => true], $reviewer));
                $this->assertSame($before, $this->durableCounts());
                $this->assertSame(0, MinistryStaff::query()->count());
                $this->assertSame('in_review', MinistryStaffVerification::query()->findOrFail($id)->status);
                $this->process()->fire('gov_vetting.withdraw', $id, [], $candidate);
            }
        });
    }

    public function test_prescreen_rejects_changed_basis_even_when_request_and_state_are_reused(): void
    {
        [$candidate, , $basis] = $this->world();
        $this->platform(function () use ($candidate, $basis): void {
            $id = $this->process()->submit($basis, $candidate);
            $this->prescreen = function (array $v) use ($id, $candidate, $basis): array {
                $this->probe($id, []);
                app(StateMachinePort::class)->fire(edge: 'gov_vetting.prescreen_reject', subjectType: 'gov_vetting', subjectId: $id,
                    payload: ['verdict' => 'reject', '_expected_request_id' => $v['request_id'], '_expected_basis_revision' => $v['basis_revision']]);
                $this->process()->fire('gov_vetting.resubmit', $id, [...$basis, 'basis_reference' => 'Concurrent replacement'], $candidate);
                app(StateMachinePort::class)->fire(edge: 'gov_vetting.start_prescreen', subjectType: 'gov_vetting', subjectId: $id,
                    payload: ['request_id' => $v['request_id']]);

                return ['verdict' => 'allow', 'request_id' => $v['request_id']];
            };
            $this->assertDenied(fn () => $this->process()->startPrescreen($id));
            $current = MinistryStaffVerification::query()->findOrFail($id);
            $this->assertSame(1, $current->basis_revision);
            $this->assertSame('Concurrent replacement', $current->basis_reference);
            $this->assertFalse($current->prescreen_completed);
            $this->assertSame('prescreen', $current->status);
            $this->assertSame(0, MinistryStaff::query()->count());
        });
    }

    public function test_slow_recipient_discovery_refreshes_authority_and_settings_cannot_reuse_old_reviewer_facts(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $this->prescreen = fn (array $v): array => ['verdict' => 'allow'];
        $this->platform(function () use ($candidate, $reviewer, $basis): void {
            $this->ownerReadHook = function (string $owner): void {
                if ($owner === 'administrators') {
                    $this->identityDown = true;
                    $this->ownerReadHook = null;
                }
            };
            $this->assertDenied(fn () => $this->process()->submit($basis, $candidate));
            $this->assertSame(0, MinistryStaffVerification::query()->count());
            $this->identityDown = false;
            $id = $this->process()->submit($basis, $candidate);
            $this->process()->startPrescreen($id);
            $this->ownerReadHook = function (string $owner) use ($reviewer): void {
                if ($owner === 'settings') {
                    $this->admins[$reviewer] = false;
                    $this->ownerReadHook = null;
                }
            };
            $approval = ['basis_verified' => true, 'basis_verified_offline' => true];
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.approve', $id, $approval, $reviewer));
            $this->assertSame(0, MinistryStaff::query()->count());
            $this->admins[$reviewer] = true;
            $this->assertSame('approved', $this->process()->fire('gov_vetting.approve', $id, $approval, $reviewer));
            $counts = $this->durableCounts();
            $this->admins[$reviewer] = false;
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.approve', $id, $approval, $reviewer));
            $this->assertSame($counts, $this->durableCounts());
        });
    }

    public function test_rollback_after_prepared_owner_reads_keeps_audit_outbox_membership_and_basis_atomic(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $this->prescreen = fn (array $v): array => ['verdict' => 'allow'];
        $this->platform(function () use ($candidate, $reviewer, $basis): void {
            $id = $this->process()->submit($basis, $candidate);
            $this->process()->startPrescreen($id);
            $counts = $this->durableCounts();
            $observed = MinistryStaffVerification::query()->findOrFail($id)->attributesToArray();
            $real = app(EventBus::class);
            $events = $this->createMock(EventBus::class);
            $events->method('publish')->willReturnCallback(function ($event) use ($real): never {
                $this->assertGreaterThan(0, DB::transactionLevel());
                $real->publish($event);
                throw new RuntimeException('fixture failure after durable publication');
            });
            $this->app->instance(EventBus::class, $events);
            $approval = ['basis_verified' => true, 'basis_verified_offline' => true];
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.approve', $id, $approval, $reviewer));
            $this->assertSame($observed, MinistryStaffVerification::query()->findOrFail($id)->attributesToArray());
            $this->assertSame($counts, $this->durableCounts());
            $this->assertSame(0, MinistryStaff::query()->count());
            $this->app->instance(EventBus::class, $real);
            $this->admins[$reviewer] = false;
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.approve', $id, $approval, $reviewer));
            $this->admins[$reviewer] = true;
            $this->assertSame('approved', $this->process()->fire('gov_vetting.approve', $id, $approval, $reviewer));
        });
    }

    public function test_current_local_policy_version_and_override_are_revalidated_after_owner_observation(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $this->prescreen = fn (array $v): array => ['verdict' => 'allow'];
        $this->platform(function () use ($candidate, $reviewer, $basis): void {
            $id = $this->process()->submit($basis, $candidate);
            $this->process()->startPrescreen($id);
            $store = app(PolicySnapshot::class);
            $freshFor = max(600, time() - now()->getTimestamp() + 600);
            $store->remember('platform', null, 1, ['gov.appointment_max_months' => 18], [], freshSeconds: $freshFor);
            $this->app->instance(SettingsPort::class, new PolicySnapshotSettings);
            $this->ownerReadHook = function (string $owner) use ($store, $freshFor): void {
                if ($owner === 'reviewer') {
                    $this->ownerReadHook = null;
                    $store->remember('platform', null, 2, ['gov.appointment_max_months' => 1], [], freshSeconds: $freshFor);
                }
            };
            $approval = ['basis_verified' => true, 'basis_verified_offline' => true];
            $counts = $this->durableCounts();
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.approve', $id, $approval, $reviewer));
            $this->assertSame(0, MinistryStaff::query()->count());
            $this->assertSame($counts, $this->durableCounts());
            $this->ownerReadHook = function (string $owner) use ($store): void {
                if ($owner === 'reviewer') {
                    $this->ownerReadHook = null;
                    $store->putOverride('platform', null, 'gov.appointment_max_months', 2);
                }
            };
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.approve', $id, $approval, $reviewer));
            $this->assertSame(0, MinistryStaff::query()->count());
            $this->assertSame($counts, $this->durableCounts());
            $this->assertSame('approved', $this->process()->fire('gov_vetting.approve', $id, $approval, $reviewer));
            $this->assertSame(today()->addMonthsNoOverflow(2)->toDateString(), MinistryStaff::query()->sole()->expires_at->toDateString());
        });
    }

    public function test_renewal_revoke_expiry_and_notification_intents_preserve_history_with_prepared_reads(): void
    {
        [$candidate, $reviewer, $basis] = $this->world();
        $this->prescreen = fn (array $v): array => ['verdict' => 'allow'];
        $this->platform(function () use ($candidate, $reviewer, $basis): void {
            $approval = ['basis_verified' => true, 'basis_verified_offline' => true];
            $first = $this->process()->submit($basis, $candidate);
            $this->process()->startPrescreen($first);
            $this->process()->fire('gov_vetting.approve', $first, $approval, $reviewer);
            $old = MinistryStaff::query()->sole();
            $second = $this->process()->submit($basis, $candidate);
            $this->process()->startPrescreen($second);
            $this->process()->fire('gov_vetting.approve', $second, $approval, $reviewer);
            $this->assertFalse($old->fresh()->is_active);
            $this->assertSame(2, MinistryStaff::query()->count());
            $this->assertSame(1, MinistryStaff::query()->where('is_active', true)->count());
            $this->process()->fire('gov_vetting.revoke', $first, [], $reviewer);
            $this->assertSame(1, MinistryStaff::query()->where('is_active', true)->count());
            $current = MinistryStaff::query()->where('is_active', true)->sole();
            $this->travelTo($current->expires_at->addDay());
            $this->assertSame('closed', $this->process()->expire($current->id));
            $counts = $this->durableCounts();
            $this->assertSame('closed', $this->process()->expire($current->id));
            $this->assertSame($counts, $this->durableCounts());
            $this->assertSame(0, MinistryStaff::query()->where('is_active', true)->count());
            $this->assertSame($basis['basis_reference'], MinistryStaffVerification::query()->findOrFail($first)->basis_reference);
            $this->assertSame('approved', MinistryStaffVerification::query()->findOrFail($second)->status);
            $this->assertSame(1, $this->carrier('carrier_audit')->where('action', 'gov_staff.expired')->count());
        });
    }

    /** @return array{int, int} */
    private function durableCounts(): array
    {
        return [$this->carrier('carrier_audit')->count(), $this->carrier('carrier_outbox')->count()];
    }

    private function carrier(string $table): Builder
    {
        $model = new class extends Model {};
        $query = $model->setTable($table)->newQuery();

        return $table === 'carrier_audit'
            ? $query->whereNull($table.'.school_id')
            : $query->where('origin_scope_type', 'platform')->whereNull('origin_scope_id');
    }

    /** @param array<string, mixed> $changes */
    private function probe(string $id, array $changes): void
    {
        config()->set('database.connections.vetting_probe', config('database.connections.pgsql'));
        $probe = DB::connection('vetting_probe');
        try {
            $this->assertSame('government_runtime', $probe->selectOne('SELECT session_user AS login')->login);
            $probe->statement("SET lock_timeout = '200ms'");
            $probe->transaction(function () use ($id, $changes): void {
                $query = MinistryStaffVerification::on('vetting_probe')->whereKey($id);
                $this->assertNotNull($query->lockForUpdate()->first());
                if ($changes !== []) {
                    $query->update($changes);
                }
            });
        } finally {
            DB::purge('vetting_probe');
        }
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
        $settings->method('resolve')->willReturnCallback(fn (string $key): ?int => $this->setting($key));
        $this->app->instance(SettingsPort::class, $settings);
        // Explicit current-verdict component fixture; actual owner status is covered separately.
        $current = $this->createMock(CurrentPrescreen::class);
        $current->method('current')->willReturnCallback(function (array $verification): array {
            $this->ownerIO('moderation.status');

            return ['verdict' => 'allow', 'request_id' => $verification['request_id'], 'case_id' => $verification['case_id'], 'reasons' => []];
        });
        $this->app->instance(CurrentPrescreen::class, $current);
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
        $this->ownerIO('exists');
        if ($this->identityDown) {
            throw new CapabilityUnavailable('government.identity.account_reader.exists', 'identity', 'wire:unavailable:not_applied');
        }

        return array_values(array_filter($ids, fn (string $id): bool => array_key_exists($id, $this->admins)));
    }

    public function admin(string $id): bool
    {
        $this->ownerIO('reviewer');
        if ($this->identityDown) {
            throw new CapabilityUnavailable('government.identity.account_reader.is_platform_administrator', 'identity', 'wire:unavailable:not_applied');
        }

        return $this->admins[$id] ?? false;
    }

    /** @return list<string> */
    public function adminIds(): array
    {
        $this->ownerIO('administrators');

        return array_keys(array_filter($this->admins));
    }

    /**
     * @param  array<string, mixed>  $verification
     * @return array<string, mixed>
     */
    public function screen(array $verification): array
    {
        $this->ownerIO('prescreen');

        return ($this->prescreen)($verification);
    }

    public function setting(string $key): ?int
    {
        $this->ownerIO('settings');

        return $key === 'gov.appointment_max_months' ? 18 : null;
    }

    private function ownerIO(string $owner): void
    {
        $this->assertSame(0, DB::transactionLevel(), $owner.' read holds a business transaction');
        $this->assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->ownerCalls[] = $owner;
        if ($this->ownerReadHook !== null) {
            ($this->ownerReadHook)($owner);
        }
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

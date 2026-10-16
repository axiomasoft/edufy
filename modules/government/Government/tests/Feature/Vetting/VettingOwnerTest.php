<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Vetting;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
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

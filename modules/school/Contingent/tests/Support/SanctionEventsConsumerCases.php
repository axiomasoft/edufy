<?php

declare(strict_types=1);

namespace Contingent\Tests\Support;

use Contingent\Contracts\PlatformBanStaffMembership;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffSanction;
use Contingent\Infrastructure\Messaging\SanctionEventsConsumer;
use Contingent\Infrastructure\Moderation\PlatformBanStaffMembershipWriter;
use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\InboxDeduplicator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use SchoolOrg\Domain\Models\School;

/** U6 cases composed into the existing registered School membership boundary suite. */
trait SanctionEventsConsumerCases
{
    public function test_SanctionEvents_school_issue_deactivates_only_its_staff_and_duplicate_is_inert(): void
    {
        [$school, $other, $user] = $this->sanctionWorld();
        $event = $this->sanctionEvent($school, $user);
        self::assertSame('deactivated', $this->deliverSanction($event));
        $before = $this->staffState($school, $user);
        self::assertFalse($before['is_active']);
        self::assertNotNull($before['fired_at']);
        self::assertTrue($this->staffState($other, $user)['is_active']);
        self::assertSame('duplicate', $this->deliverSanction($event));
        self::assertSame($before, $this->staffState($school, $user));
        self::assertSame(1, $this->sanctionInboxCount());
        self::assertSame(1, $this->sanctionRow($event)->sanction_revision);
    }

    public function test_SanctionEvents_platform_issue_deactivates_all_schools_only_for_its_user(): void
    {
        [$school, $other, $user] = $this->sanctionWorld();
        $otherUser = (string) Str::uuid7();
        $this->schoolScope($school, fn () => SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $otherUser]));
        $event = $this->sanctionEvent(null, $user);
        self::assertSame('deactivated', $this->deliverSanction($event));
        self::assertFalse($this->staffState($school, $user)['is_active']);
        self::assertFalse($this->staffState($other, $user)['is_active']);
        self::assertTrue($this->staffState($school, $otherUser)['is_active']);
        self::assertSame('duplicate', $this->deliverSanction($event));
        self::assertNull($this->sanctionRow($event)->school_id);
    }

    public function test_SanctionEvents_terminal_before_issue_retains_revision_and_prevents_late_deactivation(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        $issue = $this->sanctionEvent($school, $user);
        $terminal = $this->sanctionEvent($school, $user, name: 'moderation.sanction.revoked', facts: [
            'sanction_id' => $issue->payload['sanction_id'], 'sanction_status' => 'revoked', 'sanction_revision' => 2,
        ]);
        self::assertSame('restoration_pending', $this->deliverSanction($terminal));
        // A new event ID and newer delivery timestamp do not turn revision 1 into revision 3.
        self::assertSame('stale', $this->deliverSanction($issue));
        self::assertSame(2, $this->sanctionRow($terminal)->sanction_revision);
        self::assertSame('revoked', $this->sanctionRow($terminal)->sanction_status);
        self::assertTrue($this->sanctionRow($terminal)->restoration_pending);
        self::assertTrue($this->staffState($school, $user)['is_active']);
        self::assertSame(2, $this->sanctionInboxCount());
    }

    public function test_SanctionEvents_all_owner_terminal_forms_remain_pending_without_restoring_memberships(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        foreach (['moderation.sanction.revoked', 'moderation.sanction.expired', 'moderation.appeal.resolved'] as $name) {
            $issue = $this->sanctionEvent($school, $user);
            self::assertSame('deactivated', $this->deliverSanction($issue));
            $terminal = $this->sanctionEvent($school, $user, name: $name, facts: [
                'sanction_id' => $issue->payload['sanction_id'], 'sanction_status' => str_ends_with($name, 'expired') ? 'expired' : 'revoked',
                'sanction_revision' => 2,
            ]);
            self::assertSame('restoration_pending', $this->deliverSanction($terminal));
            self::assertTrue($this->sanctionRow($terminal)->restoration_pending);
            self::assertFalse($this->staffState($school, $user)['is_active']);
        }
    }

    public function test_SanctionEvents_revoking_one_ground_never_removes_another_school_or_platform_ground(): void
    {
        [$school, $other, $user] = $this->sanctionWorld();
        $first = $this->sanctionEvent($school, $user);
        $second = $this->sanctionEvent($school, $user);
        $platform = $this->sanctionEvent(null, $user);
        foreach ([$first, $second, $platform] as $event) {
            self::assertSame('deactivated', $this->deliverSanction($event));
        }
        foreach ([$first, $platform] as $issue) {
            $terminal = $this->sanctionEvent($issue->schoolId, $user, name: 'moderation.sanction.revoked', facts: [
                'sanction_id' => $issue->payload['sanction_id'], 'sanction_status' => 'revoked', 'sanction_revision' => 2,
            ]);
            self::assertSame('restoration_pending', $this->deliverSanction($terminal));
        }
        self::assertSame('active', $this->sanctionRow($second)->sanction_status);
        self::assertFalse($this->staffState($school, $user)['is_active']);
        self::assertFalse($this->staffState($other, $user)['is_active']);
    }

    public function test_SanctionEvents_upheld_appeal_uses_same_owner_revision_and_overturn_does_not_increment_it(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        $issue = $this->sanctionEvent($school, $user);
        $this->deliverSanction($issue);
        $before = $this->staffState($school, $user);
        $upheld = $this->sanctionEvent($school, $user, name: 'moderation.appeal.resolved', facts: [
            'sanction_id' => $issue->payload['sanction_id'], 'status' => 'upheld',
        ]);
        self::assertSame('unchanged', $this->deliverSanction($upheld));
        self::assertSame(1, $this->sanctionRow($upheld)->sanction_revision);
        self::assertSame($before, $this->staffState($school, $user));
        foreach (['moderation.sanction.revoked', 'moderation.appeal.resolved'] as $name) {
            $terminal = $this->sanctionEvent($school, $user, name: $name, facts: [
                'sanction_id' => $issue->payload['sanction_id'], 'sanction_status' => 'revoked', 'sanction_revision' => 2,
            ]);
            self::assertSame($name === 'moderation.sanction.revoked' ? 'restoration_pending' : 'unchanged', $this->deliverSanction($terminal));
        }
        self::assertSame(2, $this->sanctionRow($terminal)->sanction_revision);
        self::assertSame(4, $this->sanctionInboxCount());
    }

    public function test_SanctionEvents_prescreen_revocation_legacy_versions_and_other_kinds_have_no_staff_effect(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        $issue = $this->sanctionEvent($school, $user);
        $this->deliverSanction($issue);
        $before = $this->staffState($school, $user);
        $events = [
            $this->sanctionEvent($school, $user, name: 'moderation.verdict.revoked', version: 1, facts: ['verdict_id' => (string) Str::uuid7()]),
            $this->sanctionEvent($school, $user, version: 1),
            $this->sanctionEvent($school, $user, name: 'moderation.appeal.resolved', version: 1),
            $this->sanctionEvent($school, $user, facts: ['kind' => 'warning']),
        ];
        foreach ($events as $event) {
            self::assertSame('ignored', $this->deliverSanction($event));
        }
        self::assertSame($before, $this->staffState($school, $user));
        self::assertSame(1, $this->sanctionInboxCount());
    }

    public function test_SanctionEvents_rejects_foreign_school_platform_and_non_school_context_before_inbox(): void
    {
        [$school, $other, $user] = $this->sanctionWorld();
        foreach ([[$this->sanctionEvent($school, $user), new TenantKey('school', $other)],
            [$this->sanctionEvent($school, $user), TenantKey::platform()],
            [$this->sanctionEvent(null, $user), new TenantKey('school', $school)],
            [$this->sanctionEvent($school, $user), new TenantKey('club', $school)],
        ] as [$event, $context]) {
            $this->assertSanctionRejected(fn () => app(TenantContext::class)->runFor($context, fn () => app(SanctionEventsConsumer::class)->handle($event)));
        }
        self::assertSame(0, $this->sanctionInboxCount());
        self::assertTrue($this->staffState($school, $user)['is_active']);
        self::assertTrue($this->staffState($other, $user)['is_active']);
    }

    public function test_SanctionEvents_rejects_missing_revision_malformed_owner_facts_and_scope_disagreement(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        foreach ([['sanction_revision' => null], ['sanction_revision' => '2'], ['sanction_revision' => 0],
            ['scope' => 'platform'], ['school_id' => (string) Str::uuid7()], ['sanction_status' => 'revoked'],
            ['kind' => 'platform_ban'], ['user_id' => 'invalid'], ['extra' => true],
        ] as $facts) {
            $event = $this->sanctionEvent($school, $user, facts: $facts);
            $this->assertSanctionRejected(fn () => $this->deliverSanction($event));
        }
        $this->assertSanctionRejected(fn () => $this->deliverSanction($this->sanctionEvent(null, $user, facts: ['kind' => 'teaching_suspension'])));
        $this->assertSanctionRejected(fn () => $this->deliverSanction($this->sanctionEvent($school, $user,
            name: 'moderation.appeal.resolved', facts: ['sanction_status' => 'active', 'status' => 'overturned'])));
        self::assertSame(0, $this->sanctionInboxCount());
        self::assertTrue($this->staffState($school, $user)['is_active']);
    }

    public function test_SanctionEvents_rejects_conflicting_revision_or_rebound_owner_identity_atomically(): void
    {
        [$school, $other, $user] = $this->sanctionWorld();
        $issue = $this->sanctionEvent($school, $user);
        $this->deliverSanction($issue);
        foreach ([[$school, $user, ['sanction_status' => 'revoked']],
            [$school, (string) Str::uuid7(), ['sanction_revision' => 2, 'sanction_status' => 'revoked']],
            [$other, $user, ['sanction_revision' => 2, 'sanction_status' => 'revoked']],
            [null, $user, ['sanction_revision' => 2, 'sanction_status' => 'revoked']],
        ] as [$target, $actor, $facts]) {
            $event = $this->sanctionEvent($target, $actor, name: 'moderation.sanction.revoked', facts: ['sanction_id' => $issue->payload['sanction_id'], ...$facts]);
            $this->assertSanctionRejected(fn () => $this->deliverSanction($event));
        }
        self::assertSame(1, $this->sanctionInboxCount());
        self::assertSame(1, $this->sanctionRow($issue)->sanction_revision);
        self::assertTrue($this->staffState($other, $user)['is_active']);
    }

    public function test_SanctionEvents_effect_failure_rolls_back_inbox_projection_and_partial_staff_update_then_replays(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        $event = $this->sanctionEvent($school, $user);
        $failing = new class implements PlatformBanStaffMembership
        {
            public function deactivateForSchool(string $userId, string $schoolId): void
            {
                (new PlatformBanStaffMembershipWriter)->deactivateForSchool(userId: $userId, schoolId: $schoolId);
                throw new RuntimeException('School effect unavailable after partial write.');
            }

            public function deactivateAllForUser(string $userId): void
            {
                throw new RuntimeException('School effect unavailable.');
            }

            public function restoreForSchool(string $userId, string $schoolId): void
            {
                throw new LogicException('Restoration must remain pending.');
            }

            public function restoreAllForUser(string $userId): void
            {
                throw new LogicException('Restoration must remain pending.');
            }
        };
        $consumer = new SanctionEventsConsumer(inbox: new InboxDeduplicator, memberships: $failing, tenant: app(TenantContext::class));
        try {
            $this->schoolScope($school, fn () => $consumer->handle($event));
            self::fail('The effect must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('School effect unavailable after partial write.', $error->getMessage());
        }
        self::assertSame(0, $this->sanctionInboxCount());
        self::assertTrue($this->schoolScope($school, fn () => StaffSanction::query()->doesntExist()));
        self::assertTrue($this->staffState($school, $user)['is_active']);
        // Reconstruct both consumer and connection, then retry the same event ID.
        DB::disconnect();
        self::assertSame('deactivated', $this->deliverSanction($event));
        DB::disconnect();
        self::assertSame('duplicate', $this->deliverSanction($event));
        self::assertFalse($this->staffState($school, $user)['is_active']);
        self::assertSame(1, $this->sanctionInboxCount());
    }

    public function test_SanctionEvents_outer_rollback_rolls_back_successful_inbox_and_effect_together(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        $event = $this->sanctionEvent($school, $user);
        try {
            DB::transaction(function () use ($event): void {
                self::assertSame('deactivated', $this->deliverSanction($event));
                throw new RuntimeException('Transaction aborted.');
            });
        } catch (RuntimeException $error) {
            self::assertSame('Transaction aborted.', $error->getMessage());
        }
        self::assertSame(0, $this->sanctionInboxCount());
        self::assertTrue($this->staffState($school, $user)['is_active']);
        self::assertTrue($this->schoolScope($school, fn () => StaffSanction::query()->doesntExist()));
        self::assertSame('deactivated', $this->deliverSanction($event));
    }

    public function test_SanctionEvents_contended_revision_lock_rolls_back_inbox_and_can_retry_after_outage(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        $issue = $this->sanctionEvent($school, $user);
        $this->deliverSanction($issue);
        $terminal = $this->sanctionEvent($school, $user, name: 'moderation.sanction.expired', facts: [
            'sanction_id' => $issue->payload['sanction_id'], 'sanction_status' => 'expired', 'sanction_revision' => 2,
        ]);
        $settings = DB::connection()->getConfig();
        self::assertSame('edufy_'.getenv('TEST_RUN_ID').'_test', $settings['database']);
        $other = new \PDO('pgsql:host='.$settings['host'].';port='.$settings['port'].';dbname='.$settings['database'],
            $settings['username'], $settings['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $other->beginTransaction();
        $lock = $other->prepare('SELECT id FROM school.idt_staff_sanctions WHERE id = ? FOR UPDATE');
        $lock->execute([$issue->payload['sanction_id']]);
        $previous = DB::selectOne('SHOW lock_timeout')->lock_timeout;
        DB::select("SELECT set_config('lock_timeout', '100ms', false)");
        try {
            $this->deliverSanction($terminal);
            self::fail('The contended owner revision must not be acknowledged.');
        } catch (QueryException $error) {
            self::assertSame('55P03', $error->errorInfo[0]);
            self::assertSame(1, $this->sanctionInboxCount());
        } finally {
            $other->rollBack();
            DB::select("SELECT set_config('lock_timeout', ?, false)", [$previous]);
        }
        self::assertSame(1, $this->sanctionRow($issue)->sanction_revision);
        self::assertSame('restoration_pending', $this->deliverSanction($terminal));
        self::assertSame(2, $this->sanctionRow($terminal)->sanction_revision);
        self::assertSame(2, $this->sanctionInboxCount());
        self::assertFalse($this->staffState($school, $user)['is_active']);
    }

    /** @return array{string, string, string} */
    private function sanctionWorld(): array
    {
        $school = School::factory()->create()->id;
        $other = School::factory()->create()->id;
        $user = (string) Str::uuid7();
        foreach ([$school, $other] as $id) {
            $this->schoolScope($id, fn () => SchoolStaff::factory()->create(['school_id' => $id, 'user_id' => $user]));
        }

        return [$school, $other, $user];
    }

    private function sanctionEvent(?string $school, string $user, string $name = 'moderation.sanction.issued', ?int $version = null, array $facts = []): EventEnvelopeData
    {
        $payload = ['sanction_id' => (string) Str::uuid7(), 'user_id' => $user, 'school_id' => $school,
            'scope' => $school === null ? 'platform' : 'school', 'kind' => $school === null ? 'platform_ban' : 'teaching_suspension',
            'sanction_status' => 'active', 'sanction_revision' => 1];
        if ($name === 'moderation.appeal.resolved') {
            $payload += ['appeal_id' => (string) Str::uuid7(), 'status' => 'overturned'];
        }

        return new EventEnvelopeData(eventId: (string) Str::uuid7(), name: $name,
            schemaVersion: $version ?? (in_array($name, ['moderation.sanction.issued', 'moderation.appeal.resolved'], true) ? 2 : 1),
            occurredAt: new DateTimeImmutable('2026-10-27T00:00:00Z'), schoolId: $school,
            actor: ['type' => 'system', 'id' => null], payload: array_replace($payload, $facts));
    }

    private function deliverSanction(EventEnvelopeData $event): string
    {
        return $this->schoolScope($event->schoolId, fn () => app(SanctionEventsConsumer::class)->handle($event));
    }

    private function schoolScope(?string $school, callable $operation): mixed
    {
        return app(TenantContext::class)->runFor($school === null ? TenantKey::platform() : new TenantKey('school', $school), $operation);
    }

    private function staffState(string $school, string $user): array
    {
        return $this->schoolScope($school, fn () => SchoolStaff::query()->where('user_id', $user)->firstOrFail()->getAttributes());
    }

    private function sanctionRow(EventEnvelopeData $event): StaffSanction
    {
        return $this->schoolScope($event->schoolId, fn () => StaffSanction::query()->findOrFail($event->payload['sanction_id']));
    }

    private function sanctionInboxCount(): int
    {
        return DB::table('carrier_inbox')->where('consumer_key', SanctionEventsConsumer::CONSUMER_KEY)->count();
    }

    private function assertSanctionRejected(callable $operation): void
    {
        try {
            $operation();
            self::fail('Invalid owner facts must be rejected.');
        } catch (LogicException) {
            self::assertTrue(true);
        }
    }
}

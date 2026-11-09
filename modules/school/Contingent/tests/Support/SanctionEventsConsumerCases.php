<?php

declare(strict_types=1);

namespace Contingent\Tests\Support;

use Contingent\Application\Vetting\VettingProcessHandler;
use Contingent\Contracts\PlatformBanStaffMembership;
use Contingent\Domain\Models\SanctionProjectionRecord;
use Contingent\Domain\Models\SanctionProjectionRun;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffSanction;
use Contingent\Domain\Models\StaffVerification;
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
        self::assertSame('restoration_not_owned', $this->deliverSanction($terminal));
        // A new event ID and newer delivery timestamp do not turn revision 1 into revision 3.
        self::assertSame('stale', $this->deliverSanction($issue));
        self::assertSame(2, $this->sanctionRow($terminal)->sanction_revision);
        self::assertSame('revoked', $this->sanctionRow($terminal)->sanction_status);
        self::assertFalse($this->sanctionRow($terminal)->restoration_pending);
        self::assertTrue($this->staffState($school, $user)['is_active']);
        self::assertSame(2, $this->sanctionInboxCount());
    }

    public function test_SanctionEvents_all_owner_terminal_forms_restore_the_only_ground(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        foreach (['moderation.sanction.revoked', 'moderation.sanction.expired', 'moderation.appeal.resolved'] as $name) {
            $issue = $this->sanctionEvent($school, $user);
            self::assertSame('deactivated', $this->deliverSanction($issue));
            $terminal = $this->sanctionEvent($school, $user, name: $name, facts: [
                'sanction_id' => $issue->payload['sanction_id'], 'sanction_status' => str_ends_with($name, 'expired') ? 'expired' : 'revoked',
                'sanction_revision' => 2,
            ]);
            self::assertSame('restored', $this->deliverSanction($terminal));
            self::assertFalse($this->sanctionRow($terminal)->restoration_pending);
            self::assertTrue($this->staffState($school, $user)['is_active']);
            self::assertNull($this->staffState($school, $user)['fired_at']);
            self::assertNull($this->staffState($school, $user)['sanction_restore_token']);
            $before = $this->staffState($school, $user);
            self::assertSame('duplicate', $this->deliverSanction($terminal));
            self::assertSame($before, $this->staffState($school, $user));
        }
    }

    public function test_SanctionEvents_school_release_observes_platform_and_same_school_blockers(): void
    {
        [$school, $other, $user] = $this->sanctionWorld();
        $first = $this->sanctionEvent($school, $user);
        $second = $this->sanctionEvent($school, $user);
        $platform = $this->sanctionEvent(null, $user);
        foreach ([$first, $second, $platform] as $event) {
            self::assertSame('deactivated', $this->deliverSanction($event));
        }
        foreach ([$first, $second] as $issue) {
            $terminal = $this->sanctionEvent($issue->schoolId, $user, name: 'moderation.sanction.revoked', facts: [
                'sanction_id' => $issue->payload['sanction_id'], 'sanction_status' => 'revoked', 'sanction_revision' => 2,
            ]);
            self::assertSame('restoration_blocked', $this->deliverSanction($terminal));
            self::assertFalse($this->sanctionRow($terminal)->restoration_pending);
        }
        self::assertSame('active', $this->sanctionRow($platform)->sanction_status);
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
            self::assertSame($name === 'moderation.sanction.revoked' ? 'restored' : 'unchanged', $this->deliverSanction($terminal));
        }
        self::assertSame(2, $this->sanctionRow($terminal)->sanction_revision);
        self::assertSame(4, $this->sanctionInboxCount());
    }

    public function test_SanctionEvents_last_school_ground_restores_only_its_school_despite_foreign_school_suspension(): void
    {
        [$school, $other, $user] = $this->sanctionWorld();
        $first = $this->sanctionEvent($school, $user);
        $last = $this->sanctionEvent($school, $user);
        $foreign = $this->sanctionEvent($other, $user);
        foreach ([$first, $last, $foreign] as $event) {
            $this->deliverSanction($event);
        }
        self::assertSame('restoration_blocked', $this->deliverSanction($this->terminalSanction($first)));
        self::assertFalse($this->staffState($school, $user)['is_active']);
        self::assertSame('restored', $this->deliverSanction($this->terminalSanction($last)));
        self::assertTrue($this->staffState($school, $user)['is_active']);
        self::assertFalse($this->staffState($other, $user)['is_active']);
        self::assertSame('active', $this->sanctionRow($foreign)->sanction_status);
    }

    public function test_SanctionEvents_last_platform_ground_restores_all_despite_teaching_suspension_per_owner_policy(): void
    {
        [$school, $other, $user] = $this->sanctionWorld();
        $teaching = $this->sanctionEvent($school, $user);
        $first = $this->sanctionEvent(null, $user);
        $last = $this->sanctionEvent(null, $user);
        foreach ([$teaching, $first, $last] as $event) {
            $this->deliverSanction($event);
        }
        self::assertSame('restoration_blocked', $this->deliverSanction($this->terminalSanction($first)));
        self::assertFalse($this->staffState($school, $user)['is_active']);
        self::assertFalse($this->staffState($other, $user)['is_active']);
        self::assertSame('restored', $this->deliverSanction($this->terminalSanction($last)));
        foreach ([$school, $other] as $id) {
            self::assertTrue($this->staffState($id, $user)['is_active']);
            self::assertNull($this->staffState($id, $user)['fired_at']);
        }
        self::assertSame('active', $this->sanctionRow($teaching)->sanction_status);
    }

    public function test_SanctionEvents_incomplete_projection_rejects_every_terminal_without_ack_and_retries_the_same_event(): void
    {
        self::assertFalse(config('contingent.sanction_projection_complete'));
        foreach ([false, true] as $platform) {
            foreach (['moderation.sanction.revoked', 'moderation.sanction.expired', 'moderation.appeal.resolved'] as $name) {
                [$school, $other, $user] = $this->sanctionWorld();
                config()->set('contingent.sanction_projection_complete', false);
                $issue = $this->sanctionEvent($platform ? null : $school, $user);
                $this->deliverSanction($issue);
                $terminal = $this->sanctionEvent($issue->schoolId, $user, name: $name, facts: [
                    'sanction_id' => $issue->payload['sanction_id'], 'sanction_revision' => 2,
                    'sanction_status' => str_ends_with($name, 'expired') ? 'expired' : 'revoked',
                ]);
                $before = $this->staffState($school, $user);
                $inbox = $this->sanctionInboxCount();
                for ($attempt = 0; $attempt < 2; $attempt++) {
                    $this->assertIncompleteSanctionProjection($terminal);
                    self::assertSame($inbox, $this->sanctionInboxCount());
                    self::assertSame(1, $this->sanctionRow($issue)->sanction_revision);
                    self::assertSame('active', $this->sanctionRow($issue)->sanction_status);
                    self::assertFalse($this->sanctionRow($issue)->restoration_pending);
                    self::assertSame($before, $this->staffState($school, $user));
                    DB::disconnect();
                }
                // This fixture contains all grounds; setting the flag is NOT evidence of real owner backfill.
                config()->set('contingent.sanction_projection_complete', true);
                self::assertSame('restored', $this->deliverSanction($terminal));
                self::assertSame($inbox + 1, $this->sanctionInboxCount());
                self::assertFalse($this->sanctionRow($terminal)->restoration_pending);
                self::assertTrue($this->staffState($school, $user)['is_active']);
                self::assertTrue($this->staffState($other, $user)['is_active']);
                self::assertSame('duplicate', $this->deliverSanction($terminal));
            }
        }
    }

    public function test_SanctionEvents_legacy_acknowledged_pending_retries_the_same_event_after_completeness(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        $issue = $this->sanctionEvent($school, $user);
        $this->deliverSanction($issue);
        $terminal = $this->terminalSanction($issue);
        // State left by the reviewed implementation: terminal inbox already committed, membership still inactive.
        $this->schoolScope($school, fn () => (new InboxDeduplicator)->process($terminal, SanctionEventsConsumer::CONSUMER_KEY,
            fn () => StaffSanction::query()->whereKey($issue->payload['sanction_id'])->update([
                'sanction_status' => 'revoked', 'sanction_revision' => 2, 'restoration_pending' => true,
            ])));
        config()->set('contingent.sanction_projection_complete', false);
        $this->assertIncompleteSanctionProjection($terminal);
        self::assertTrue($this->sanctionRow($terminal)->restoration_pending);
        self::assertFalse($this->staffState($school, $user)['is_active']);
        self::assertSame(2, $this->sanctionInboxCount());
        config()->set('contingent.sanction_projection_complete', true);
        try {
            DB::transaction(function () use ($terminal): void {
                self::assertSame('restored', $this->deliverSanction($terminal));
                throw new RuntimeException('Abort legacy pending reconciliation.');
            });
        } catch (RuntimeException $error) {
            self::assertSame('Abort legacy pending reconciliation.', $error->getMessage());
        }
        self::assertTrue($this->sanctionRow($terminal)->restoration_pending);
        self::assertFalse($this->staffState($school, $user)['is_active']);
        self::assertSame(2, $this->sanctionInboxCount());
        DB::disconnect();
        self::assertSame('restored', $this->deliverSanction($terminal));
        self::assertFalse($this->sanctionRow($terminal)->restoration_pending);
        self::assertTrue($this->staffState($school, $user)['is_active']);
        self::assertSame(2, $this->sanctionInboxCount());
        self::assertSame('duplicate', $this->deliverSanction($terminal));
    }

    public function test_SanctionEvents_incomplete_projection_retry_still_observes_a_competing_ground(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        $first = $this->sanctionEvent($school, $user);
        $last = $this->sanctionEvent($school, $user);
        $this->deliverSanction($first);
        $this->deliverSanction($last);
        $terminal = $this->terminalSanction($first);
        config()->set('contingent.sanction_projection_complete', false);
        $this->assertIncompleteSanctionProjection($terminal);
        self::assertSame(2, $this->sanctionInboxCount());
        config()->set('contingent.sanction_projection_complete', true);
        self::assertSame('restoration_blocked', $this->deliverSanction($terminal));
        self::assertFalse($this->staffState($school, $user)['is_active']);
        self::assertSame('restored', $this->deliverSanction($this->terminalSanction($last)));
        self::assertTrue($this->staffState($school, $user)['is_active']);
    }

    public function test_SanctionEvents_late_unseen_platform_ground_keeps_incomplete_school_terminal_retryable(): void
    {
        [$school, $other, $user] = $this->sanctionWorld();
        config()->set('contingent.sanction_projection_complete', false);
        $issue = $this->sanctionEvent($school, $user);
        $this->deliverSanction($issue);
        $terminal = $this->terminalSanction($issue);
        $before = $this->staffState($school, $user);
        $this->assertIncompleteSanctionProjection($terminal);
        self::assertSame($before, $this->staffState($school, $user));
        self::assertSame(1, $this->sanctionInboxCount());
        self::assertSame(1, $this->sanctionRow($issue)->sanction_revision);

        // An independently revisioned platform ground was absent when the first terminal arrived.
        // Seeing one ground's terminal revision cannot establish that every other ground was observed.
        DB::disconnect();
        $platform = $this->sanctionEvent(null, $user);
        self::assertSame('deactivated', $this->deliverSanction($platform));
        self::assertSame('duplicate', $this->deliverSanction($platform));
        $platformState = $this->staffState($school, $user);
        self::assertSame($before['sanction_restore_token'], $platformState['sanction_restore_token']);
        $this->assertIncompleteSanctionProjection($terminal);
        self::assertSame($platformState, $this->staffState($school, $user));
        self::assertSame(2, $this->sanctionInboxCount());
        self::assertSame(1, $this->sanctionRow($issue)->sanction_revision);
        self::assertSame(1, $this->sanctionRow($platform)->sanction_revision);

        // Only this fixture declares its complete ground set; this is not an owner backfill proof.
        config()->set('contingent.sanction_projection_complete', true);
        self::assertSame('restoration_blocked', $this->deliverSanction($terminal));
        self::assertSame('duplicate', $this->deliverSanction($terminal));
        self::assertSame(2, $this->sanctionRow($terminal)->sanction_revision);
        self::assertSame(3, $this->sanctionInboxCount());
        self::assertSame($platformState, $this->staffState($school, $user));
        self::assertFalse($this->staffState($other, $user)['is_active']);
        self::assertSame('restored', $this->deliverSanction($this->terminalSanction($platform)));
        foreach ([$school, $other] as $id) {
            self::assertTrue($this->staffState($id, $user)['is_active']);
            self::assertNull($this->staffState($id, $user)['sanction_restore_token']);
        }
    }

    public function test_SanctionEvents_profile_edit_and_next_day_vetting_submission_preserve_owned_restoration(): void
    {
        foreach ([false, true] as $platform) {
            [$school, $other, $user] = $this->sanctionWorld();
            $issue = $this->sanctionEvent($platform ? null : $school, $user);
            $this->deliverSanction($issue);
            $before = $this->staffState($school, $user);
            $this->travelTo(now()->addDay());
            try {
                $this->schoolScope($school, function () use ($school, $user, $before): void {
                    $staff = SchoolStaff::query()->where('user_id', $user)->firstOrFail();
                    $staff->forceFill(['position' => 'Senior teacher', 'weekly_load_hours' => '12.00'])->save();
                    self::assertSame($before['sanction_restore_token'], $staff->fresh()->sanction_restore_token);
                    $id = DB::transaction(fn () => app(VettingProcessHandler::class)->submitAction([
                        'school_id' => $school, 'user_id' => $user, 'documents' => ['profile' => 'updated'],
                    ], $user));
                    self::assertSame($staff->id, StaffVerification::query()->findOrFail($id)->school_staff_id);
                });
                $updated = $this->staffState($school, $user);
                self::assertNotSame(now()->toDateString(), $before['fired_at']);
                self::assertSame($before['sanction_restore_token'], $updated['sanction_restore_token']);
                self::assertSame($before['fired_at'], $updated['fired_at']);
                self::assertFalse($updated['is_active']);
                self::assertSame('restored', $this->deliverSanction($this->terminalSanction($issue)));
                self::assertTrue($this->staffState($school, $user)['is_active']);
                self::assertNull($this->staffState($school, $user)['sanction_restore_token']);
                self::assertSame('Senior teacher', $this->staffState($school, $user)['position']);
                self::assertTrue($this->staffState($other, $user)['is_active']);
            } finally {
                $this->travelBack();
            }
        }
    }

    public function test_SanctionEvents_platform_restores_proven_rows_without_enabling_previously_inactive_staff(): void
    {
        [$school, $other, $user] = $this->sanctionWorld();
        $this->schoolScope($school, fn () => SchoolStaff::query()->where('user_id', $user)
            ->update(['is_active' => false, 'fired_at' => now()->subDay()]));
        $before = $this->staffState($school, $user);
        $issue = $this->sanctionEvent(null, $user);
        $this->deliverSanction($issue);
        self::assertNull($this->staffState($school, $user)['sanction_restore_token']);
        self::assertNotNull($this->staffState($other, $user)['sanction_restore_token']);
        self::assertSame('restored', $this->deliverSanction($this->terminalSanction($issue)));
        self::assertSame($before, $this->staffState($school, $user));
        self::assertTrue($this->staffState($other, $user)['is_active']);
    }

    public function test_SanctionEvents_terminal_without_observed_deactivation_never_enables_inactive_staff(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        $this->schoolScope($school, fn () => SchoolStaff::query()->where('user_id', $user)
            ->update(['is_active' => false, 'fired_at' => now()->subDay()]));
        $before = $this->staffState($school, $user);
        self::assertSame('restoration_not_owned', $this->deliverSanction($this->terminalSanction($this->sanctionEvent($school, $user))));
        self::assertSame($before, $this->staffState($school, $user));
    }

    public function test_SanctionEvents_same_state_personnel_change_invalidates_provenance_even_in_the_same_transaction(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        DB::transaction(function () use ($school, $user): void {
            $issue = $this->sanctionEvent($school, $user);
            $this->deliverSanction($issue);
            self::assertNotNull($this->staffState($school, $user)['sanction_restore_token']);
            // Dismissal can write the exact same fired_at and is_active values as the sanction did.
            $this->schoolScope($school, fn () => SchoolStaff::query()->where('user_id', $user)
                ->update(['is_active' => false, 'fired_at' => now()]));
            $dismissed = $this->staffState($school, $user);
            self::assertNull($dismissed['sanction_restore_token']);
            self::assertSame('restoration_not_owned', $this->deliverSanction($this->terminalSanction($issue)));
            self::assertSame($dismissed, $this->staffState($school, $user));
        });
    }

    public function test_SanctionEvents_terminal_effect_failure_rolls_back_restore_revision_pending_and_inbox_then_replays(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        $issue = $this->sanctionEvent($school, $user);
        $this->deliverSanction($issue);
        $before = $this->staffState($school, $user);
        $terminal = $this->terminalSanction($issue);
        $failing = new class implements PlatformBanStaffMembership
        {
            public function deactivateForSchool(string $userId, string $schoolId): void {}

            public function deactivateAllForUser(string $userId): void {}

            public function restoreForSchool(string $userId, string $schoolId): int
            {
                (new PlatformBanStaffMembershipWriter(sanctionEvents: true))->restoreForSchool($userId, $schoolId);
                throw new RuntimeException('Restore unavailable after partial write.');
            }

            public function restoreAllForUser(string $userId): int
            {
                throw new LogicException('Unexpected platform effect.');
            }
        };
        $consumer = new SanctionEventsConsumer(new InboxDeduplicator, $failing, app(TenantContext::class));
        $this->completeSanctionFixture($terminal);
        try {
            $this->schoolScope($school, fn () => $consumer->handle($terminal));
            self::fail('The terminal effect must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Restore unavailable after partial write.', $error->getMessage());
        }
        self::assertSame($before, $this->staffState($school, $user));
        self::assertSame(1, $this->sanctionInboxCount());
        self::assertSame(1, $this->sanctionRow($issue)->sanction_revision);
        self::assertFalse($this->sanctionRow($issue)->restoration_pending);
        DB::disconnect();
        self::assertSame('restored', $this->deliverSanction($terminal));
        self::assertSame('duplicate', $this->deliverSanction($terminal));
        self::assertTrue($this->staffState($school, $user)['is_active']);
    }

    public function test_SanctionEvents_outer_rollback_of_platform_restore_retains_inbox_projection_and_provenance(): void
    {
        [$school, $other, $user] = $this->sanctionWorld();
        $issue = $this->sanctionEvent(null, $user);
        $this->deliverSanction($issue);
        $before = $this->staffState($school, $user);
        $terminal = $this->terminalSanction($issue);
        try {
            DB::transaction(function () use ($terminal): void {
                self::assertSame('restored', $this->deliverSanction($terminal));
                throw new RuntimeException('Abort platform restore.');
            });
        } catch (RuntimeException $error) {
            self::assertSame('Abort platform restore.', $error->getMessage());
        }
        self::assertSame($before, $this->staffState($school, $user));
        self::assertFalse($this->staffState($other, $user)['is_active']);
        self::assertSame(1, $this->sanctionInboxCount());
        self::assertSame(1, $this->sanctionRow($issue)->sanction_revision);
        self::assertSame('restored', $this->deliverSanction($terminal));
        self::assertTrue($this->staffState($school, $user)['is_active']);
        self::assertTrue($this->staffState($other, $user)['is_active']);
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
                (new PlatformBanStaffMembershipWriter(sanctionEvents: true))->deactivateForSchool(userId: $userId, schoolId: $schoolId);
                throw new RuntimeException('School effect unavailable after partial write.');
            }

            public function deactivateAllForUser(string $userId): void
            {
                throw new RuntimeException('School effect unavailable.');
            }

            public function restoreForSchool(string $userId, string $schoolId): int
            {
                throw new LogicException('Restoration must remain pending.');
            }

            public function restoreAllForUser(string $userId): int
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
        self::assertSame('restored', $this->deliverSanction($terminal));
        self::assertSame(2, $this->sanctionRow($terminal)->sanction_revision);
        self::assertSame(2, $this->sanctionInboxCount());
        self::assertTrue($this->staffState($school, $user)['is_active']);
    }

    public function test_SanctionEvents_different_grounds_serialize_on_the_user_before_deciding_restoration(): void
    {
        [$school, , $user] = $this->sanctionWorld();
        $first = $this->sanctionEvent($school, $user);
        $last = $this->sanctionEvent($school, $user);
        $this->deliverSanction($first);
        $this->deliverSanction($last);
        $settings = DB::connection()->getConfig();
        self::assertSame('edufy_'.getenv('TEST_RUN_ID').'_test', $settings['database']);
        $other = new \PDO('pgsql:host='.$settings['host'].';port='.$settings['port'].';dbname='.$settings['database'],
            $settings['username'], $settings['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $other->beginTransaction();
        $lock = $other->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))');
        $lock->execute([SanctionEventsConsumer::CONSUMER_KEY.':'.$user]);
        // Simulate the other ground's in-flight terminal transaction, holding the same user lock.
        $update = $other->prepare("UPDATE school.idt_staff_sanctions SET sanction_status = 'revoked', sanction_revision = 2 WHERE id = ?");
        $update->execute([$first->payload['sanction_id']]);
        $previous = DB::selectOne('SHOW lock_timeout')->lock_timeout;
        DB::select("SELECT set_config('lock_timeout', '100ms', false)");
        try {
            // The delivery is supposed to die on the user lock. deliverSanction would publish this
            // terminal into the projection first, so a lock failure would look like a committed release.
            $terminal = $this->terminalSanction($last);
            $this->schoolScope($school, fn () => app(SanctionEventsConsumer::class)->handle($terminal));
            self::fail('A different sanction must wait for the user restoration decision.');
        } catch (QueryException $error) {
            self::assertSame('55P03', $error->errorInfo[0]);
            self::assertSame(2, $this->sanctionInboxCount());
            self::assertFalse($this->staffState($school, $user)['is_active']);
        } finally {
            $other->rollBack();
            DB::select("SELECT set_config('lock_timeout', ?, false)", [$previous]);
        }
        self::assertSame(1, $this->sanctionRow($last)->sanction_revision);
        self::assertSame('restoration_blocked', $this->deliverSanction($this->terminalSanction($first)));
        self::assertSame('restored', $this->deliverSanction($this->terminalSanction($last)));
        self::assertTrue($this->staffState($school, $user)['is_active']);
    }

    /** @return array{string, string, string} */
    private function sanctionWorld(): array
    {
        // These fixtures contain the complete owner projection. Production remains fail-closed until U7 backfill.
        config()->set('contingent.sanction_projection_complete', true);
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
        // The old boolean remains only a fixture switch. Product restoration now requires durable scoped proof.
        // These cases explicitly own their entire ground set; bootstrap protocol cases use the real loader.
        if (config('contingent.sanction_projection_complete') === true) {
            $this->completeSanctionFixture($event);
        } else {
            DB::table('idt_sanction_projection_source')->where('id', 1)->update(['epoch' => null]);
        }

        return $this->schoolScope($event->schoolId, fn () => app(SanctionEventsConsumer::class)->handle($event));
    }

    private function completeSanctionFixture(EventEnvelopeData $event): void
    {
        $epoch = '01920000-0000-7000-8000-00000000e001';
        DB::table('idt_sanction_projection_source')->where('id', 1)->update(['epoch' => $epoch]);
        foreach (array_unique([null, $event->schoolId]) as $school) {
            $this->schoolScope($school, function () use ($school, $epoch, $event): void {
                $run = SanctionProjectionRun::query()->findOrNew($school ?? 'platform');
                $snapshot = $run->snapshot_id ?? (string) Str::uuid7();
                $run->forceFill(['id' => $school ?? 'platform', 'school_id' => $school, 'phase' => 'complete',
                    'attempt_id' => (string) Str::uuid7(), 'snapshot_id' => $snapshot, 'source_epoch' => $epoch,
                    'snapshot_watermark' => '100', 'target_watermark' => '100', 'position' => '100',
                    'expires_at' => now('UTC')->addDay(), 'pages' => 2])->save();
                $p = $event->payload;
                if ($school !== $event->schoolId || ! isset($p['sanction_id'], $p['user_id'], $p['kind'], $p['sanction_status'], $p['sanction_revision'])
                    || ! Str::isUuid($p['sanction_id']) || ! Str::isUuid($p['user_id'])
                    || ! is_int($p['sanction_revision']) || $p['sanction_revision'] < 1
                    || ($p['school_id'] ?? null) !== $school
                    || ($p['scope'] ?? null) !== ($school === null ? 'platform' : 'school')
                    || $p['kind'] !== ($school === null ? 'platform_ban' : 'teaching_suspension')
                    || ! in_array($p['sanction_status'], ['active', 'revoked', 'expired'], true)) {
                    return;
                }
                $record = SanctionProjectionRecord::query()->find($p['sanction_id']);
                // Invalid/conflicting and stale event cases must not rewrite the fixture's owner facts.
                if ($record !== null && ($record->sanction_revision >= $p['sanction_revision']
                    || $record->user_id !== $p['user_id'] || $record->kind !== $p['kind'])) {
                    return;
                }
                $values = ['id' => $p['sanction_id'], 'school_id' => $school,
                    'snapshot_id' => $snapshot, 'user_id' => $p['user_id'], 'kind' => $p['kind'],
                    'sanction_status' => $p['sanction_status'], 'sanction_revision' => $p['sanction_revision'], 'deleted' => false];
                if ($record === null) {
                    // A deliberately rebound ID may exist in another tenant; let the consumer reject it.
                    SanctionProjectionRecord::query()->insertOrIgnore([...$values, 'created_at' => now(), 'updated_at' => now()]);
                } else {
                    $record->fill($values)->save();
                }
            });
        }
    }

    private function terminalSanction(EventEnvelopeData $issue): EventEnvelopeData
    {
        return $this->sanctionEvent($issue->schoolId, $issue->payload['user_id'], name: 'moderation.sanction.revoked', facts: [
            'sanction_id' => $issue->payload['sanction_id'], 'sanction_status' => 'revoked', 'sanction_revision' => 2,
        ]);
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

    private function assertIncompleteSanctionProjection(EventEnvelopeData $event): void
    {
        try {
            $this->deliverSanction($event);
            self::fail('An undecidable terminal event must remain retryable, not acknowledged.');
        } catch (RuntimeException $error) {
            self::assertSame('Contingent sanction projection is incomplete; retry this event after authoritative backfill and watermark verification.', $error->getMessage());
        }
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

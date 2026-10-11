<?php

declare(strict_types=1);

namespace Clubs\Tests\Feature\Vetting;

use Clubs\Application\Ports\Identity\PlatformModerationReader;
use Clubs\Application\Ports\School\PrescreenPort;
use Clubs\Application\Ports\School\SanctionGate;
use Clubs\Application\Ports\School\TeachingSanctionReader;
use Clubs\Contracts\ClubLeadership;
use Clubs\Contracts\ClubVettingProcess;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Contracts\SchoolContextResolver;
use Identity\Domain\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class ClubVettingProcessTest extends TestCase
{
    use RefreshDatabase;

    private string $school;

    private string $applicant;

    private string $reviewer;

    private string $club;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = School::factory()->create()->id;
        $this->applicant = User::factory()->create()->id;
        $this->reviewer = User::factory()->create()->id;
        $this->club = $this->inSchool(function (): string {
            SchoolStaff::factory()->create(['school_id' => $this->school, 'user_id' => $this->reviewer, 'position' => 'admin', 'is_active' => true]);

            return Club::factory()->create(['school_id' => $this->school])->id;
        });
    }

    public function test_approved_own_pointer_grants_leadership_and_revoke_preserves_membership(): void
    {
        $this->allowTeaching();
        $this->inSchool(function (): void {
            $id = $this->inReview();
            $staff = ClubStaffVerification::query()->findOrFail($id)->clubStaff;
            $membership = $staff->only(['is_active', 'started_at', 'ended_at']);
            $leadership = app(ClubLeadership::class);
            $this->assertFalse($leadership->canLead(userId: $this->applicant, clubId: $this->club));
            $this->assertSame('approved', $this->fire('approve', $id, $this->reviewer));
            $this->assertSame($id, $staff->fresh()->verification_id);
            $this->assertTrue($leadership->canLead(userId: $this->applicant, clubId: $this->club));
            $this->rejected(fn () => $this->fire('revoke', $id, $this->reviewer, ['review_notes' => 'Школьная роль не даёт права отзыва.']));
            $this->allowModerator();
            $this->assertSame('rejected', $this->fire('revoke', $id, $this->reviewer, ['review_notes' => 'Решение разбора: допуск отозван.']));
            $this->assertFalse($leadership->canLead(userId: $this->applicant, clubId: $this->club));
            $this->assertSame($id, $staff->fresh()->verification_id);
            $this->assertEquals($membership, $staff->fresh()->only(['is_active', 'started_at', 'ended_at']));
        });
    }

    public function test_default_and_active_sanction_results_deny_ordinary_approval(): void
    {
        $this->inSchool(function (): void {
            $id = $this->inReview();
            $this->rejected(fn () => $this->fire('approve', $id, $this->reviewer));
            $this->allowTeaching(false);
            $this->rejected(fn () => $this->fire('approve', $id, $this->reviewer));
            $this->assertNull(ClubStaffVerification::query()->findOrFail($id)->clubStaff->verification_id);
            $this->assertSame('in_review', ClubStaffVerification::query()->findOrFail($id)->status->value);
        });
    }

    public function test_self_approval_and_foreign_school_reviewer_are_denied(): void
    {
        $this->allowTeaching();
        $otherSchool = School::factory()->create()->id;
        $foreign = User::factory()->create()->id;
        app(TenantContext::class)->runFor(new TenantKey('school', $otherSchool), fn () => SchoolStaff::factory()->create(['school_id' => $otherSchool, 'user_id' => $foreign, 'position' => 'admin', 'is_active' => true]));
        $this->inSchool(function () use ($foreign): void {
            $id = $this->inReview();
            $this->rejected(fn () => $this->fire('approve', $id, $this->applicant));
            $this->rejected(fn () => $this->fire('approve', $id, $foreign));
            $this->rejected(fn () => $this->fire('revoke', $id, $this->reviewer, ['review_notes' => 'reason']));
        });
    }

    public function test_candidate_cannot_submit_for_another_user_or_fire_system_edges(): void
    {
        $this->inSchool(function (): void {
            $this->rejected(fn () => app(ClubVettingProcess::class)->submit(payload: ['club_id' => $this->club, 'user_id' => $this->reviewer], actorId: $this->applicant));
            $id = $this->submit();
            $ownStaff = ClubStaffVerification::query()->findOrFail($id)->club_staff_id;
            $this->allowTeaching();
            $this->allowFastTrack();
            foreach (['submit', 'fastTrack'] as $method) {
                $this->rejected(fn () => app(ClubVettingProcess::class)->$method(payload: ['club_id' => $this->club, 'user_id' => $this->reviewer, 'club_staff_id' => $ownStaff], actorId: $this->applicant));
            }
            $this->rejected(fn () => $this->fire('start_prescreen', $id, $this->applicant));
            $this->assertSame('submitted', ClubStaffVerification::query()->findOrFail($id)->status->value);
        });
    }

    public function test_different_clubs_of_one_user_are_independent_and_partial_unique_is_physical(): void
    {
        $this->inSchool(function (): void {
            $first = $this->submit();
            try {
                DB::transaction(fn () => $this->submit());
                $this->fail('Partial unique did not reject a duplicate.');
            } catch (QueryException $error) {
                $this->assertSame('23505', $error->getCode());
            }
            $other = Club::factory()->create(['school_id' => $this->school]);
            $second = app(ClubVettingProcess::class)->submit(payload: ['club_id' => $other->id, 'user_id' => $this->applicant], actorId: $this->applicant);
            $this->assertNotSame(ClubStaffVerification::query()->findOrFail($first)->club_staff_id, ClubStaffVerification::query()->findOrFail($second)->club_staff_id);
            $this->assertSame(2, ClubStaffVerification::query()->count());
        });
    }

    public function test_prescreen_reject_and_held_reject_request_new_materials_and_reject_stale_case(): void
    {
        $this->inSchool(function (): void {
            $id = $this->submit();
            $this->fire('start_prescreen', $id, null, ['request_id' => 'request-1']);
            $this->assertSame('changes_requested', $this->fire('prescreen_reject', $id, null, ['verdict' => 'reject', 'content_out' => 'redacted', 'reasons' => ['Проверьте материалы.']]));
            $this->assertSame('redacted', ClubStaffVerification::query()->findOrFail($id)->prescreen_content);
            $this->fire('resubmit', $id, $this->applicant, ['documents' => ['revision' => 2]]);
            $this->fire('start_prescreen', $id, null, ['request_id' => 'request-2']);
            $this->fire('prescreen_hold', $id, null, ['verdict' => 'hold', 'case_id' => 'case-2']);
            $this->rejected(fn () => app(ClubVettingProcess::class)->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'case-1', 'request_id' => 'request-1']));
            $this->assertSame('changes_requested', app(ClubVettingProcess::class)->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'reject', 'case_id' => 'case-2', 'request_id' => 'request-2', 'content_out' => 'new redacted']));
            $this->assertSame('new redacted', ClubStaffVerification::query()->findOrFail($id)->prescreen_content);
            $this->fire('resubmit', $id, $this->applicant, ['documents' => ['revision' => 3]]);
            $v = ClubStaffVerification::query()->findOrFail($id);
            $this->assertNull($v->case_id);
            $this->assertNull($v->request_id);
            $this->assertNull($v->prescreen_content);
            $this->assertSame(['revision' => 3], $v->documents);
        });
    }

    public function test_missing_and_unknown_prescreen_enter_only_incomplete_human_review(): void
    {
        $this->inSchool(function (): void {
            $id = $this->submit();
            $this->assertSame('in_review', app(ClubVettingProcess::class)->startPrescreen($id));
            $this->assertStringContainsString('не завершён', ClubStaffVerification::query()->findOrFail($id)->review_notes);
            $this->rejected(fn () => $this->fire('approve', $id, $this->reviewer));
            $this->fire('withdraw', $id, $this->applicant);
            $this->app->instance(PrescreenPort::class, new class implements PrescreenPort
            {
                public function start(array $verification): array
                {
                    return ['verdict' => 'unexpected'];
                }
            });
            $this->app->forgetInstance(ClubVettingProcess::class);
            $next = $this->submit();
            $this->assertSame('in_review', app(ClubVettingProcess::class)->startPrescreen($next));
            $this->assertStringContainsString('не завершён', ClubStaffVerification::query()->findOrFail($next)->review_notes);
            $this->assertFalse(app(ClubLeadership::class)->canLead(userId: $this->applicant, clubId: $this->club));
        });
    }

    public function test_held_allow_matches_both_request_and_case(): void
    {
        $this->inSchool(function (): void {
            $id = $this->submit();
            $this->fire('start_prescreen', $id, null, ['request_id' => 'r']);
            $this->fire('prescreen_hold', $id, null, ['verdict' => 'hold', 'case_id' => 'c']);
            $this->rejected(fn () => app(ClubVettingProcess::class)->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'c', 'request_id' => 'wrong']));
            $this->assertSame('in_review', app(ClubVettingProcess::class)->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'c', 'request_id' => 'r']));
        });
    }

    public function test_hold_timeout_is_scheduled_and_cleans_context_without_granting_approval(): void
    {
        $this->seed([SetScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
        $id = $this->inSchool(function (): string {
            $id = $this->submit();
            $this->fire('start_prescreen', $id, null, ['request_id' => 'r']);
            $this->fire('prescreen_hold', $id, null, ['verdict' => 'hold', 'case_id' => 'c']);
            ClubStaffVerification::query()->whereKey($id)->update(['updated_at' => now()->subDays(2)]);

            return $id;
        });
        $this->assertSame(0, Artisan::call('clubs:expire-prescreen-holds'));
        $this->inSchool(function () use ($id): void {
            $v = ClubStaffVerification::query()->findOrFail($id);
            $this->assertSame('in_review', $v->status->value);
            $this->assertStringContainsString('таймаута', $v->review_notes);
            $this->assertFalse(app(ClubLeadership::class)->canLead(userId: $this->applicant, clubId: $this->club));
        });
        $this->rejected(fn () => app(TenantContext::class)->key()->storedId());
        $events = app(Schedule::class)->events();
        $this->assertNotEmpty(array_filter($events, fn ($event): bool => str_contains($event->command ?? '', 'clubs:expire-prescreen-holds')));
    }

    public function test_fast_track_requires_both_sanction_ports_and_never_auto_approves(): void
    {
        $this->allowTeaching();
        $this->inSchool(function (): void {
            $sourceClub = Club::factory()->create(['school_id' => $this->school]);
            $sourceStaff = ClubStaff::factory()->create(['club_id' => $sourceClub->id, 'school_id' => $this->school, 'user_id' => $this->applicant]);
            $source = ClubStaffVerification::factory()->create(['school_id' => $this->school, 'club_staff_id' => $sourceStaff->id, 'status' => 'approved']);
            $create = fn (): string => app(ClubVettingProcess::class)->fastTrack(payload: ['club_id' => $this->club, 'user_id' => $this->applicant], actorId: $this->applicant);
            $this->rejected($create);
            $this->allowFastTrack();
            $this->allowTeaching(false);
            $this->rejected($create);
            $this->allowTeaching();
            $id = $create();
            $v = ClubStaffVerification::query()->findOrFail($id);
            $this->assertSame('in_review', $v->status->value);
            $this->assertSame($source->id, $v->reused_from_verification_id);
            $this->assertNull($v->reused_from_staff_verification_id);
            $this->assertNull($v->documents);
            $this->assertFalse(app(ClubLeadership::class)->canLead(userId: $this->applicant, clubId: $this->club));
        });
    }

    public function test_teacher_reuse_is_id_only_and_same_school(): void
    {
        $this->allowTeaching();
        $this->allowFastTrack();
        $this->inSchool(function (): void {
            $staff = SchoolStaff::factory()->create(['school_id' => $this->school, 'user_id' => $this->applicant, 'is_active' => true]);
            $source = StaffVerification::factory()->create(['school_id' => $this->school, 'school_staff_id' => $staff->id, 'status' => 'approved', 'documents' => ['private' => 'do not copy']]);
            $id = app(ClubVettingProcess::class)->fastTrack(payload: ['club_id' => $this->club, 'user_id' => $this->applicant], actorId: $this->applicant);
            $v = ClubStaffVerification::query()->findOrFail($id);
            $this->assertSame($source->id, $v->reused_from_staff_verification_id);
            $this->assertNull($v->reused_from_verification_id);
            $this->assertNull($v->documents);
            $this->assertSame('in_review', $v->status->value);
        });
    }

    public function test_teacher_of_other_school_cannot_be_reused(): void
    {
        $this->allowTeaching();
        $this->allowFastTrack();
        $other = School::factory()->create()->id;
        app(TenantContext::class)->runFor(new TenantKey('school', $other), function () use ($other): void {
            $staff = SchoolStaff::factory()->create(['school_id' => $other, 'user_id' => $this->applicant, 'is_active' => true]);
            StaffVerification::factory()->create(['school_id' => $other, 'school_staff_id' => $staff->id, 'status' => 'approved']);
        });
        $this->inSchool(fn () => $this->rejected(fn () => app(ClubVettingProcess::class)->fastTrack(payload: ['club_id' => $this->club, 'user_id' => $this->applicant], actorId: $this->applicant)));
    }

    public function test_wrong_pointer_is_rejected_by_fk_and_resolver_even_without_fk(): void
    {
        $this->inSchool(function (): void {
            $own = ClubStaff::factory()->create(['school_id' => $this->school, 'club_id' => $this->club, 'user_id' => $this->applicant]);
            $foreign = ClubStaff::factory()->create(['school_id' => $this->school, 'club_id' => $this->club, 'user_id' => $this->reviewer]);
            $v = ClubStaffVerification::factory()->create(['school_id' => $this->school, 'club_staff_id' => $foreign->id, 'status' => 'approved']);
            try {
                DB::transaction(fn () => $own->forceFill(['verification_id' => $v->id])->save());
                $this->fail('Composite pointer FK did not reject foreign staff.');
            } catch (QueryException $error) {
                $this->assertSame('23503', $error->getCode());
            }
            DB::beginTransaction();
            try {
                DB::statement('ALTER TABLE org_club_staff DROP CONSTRAINT org_club_staff_own_verification_fk');
                $own->forceFill(['verification_id' => $v->id])->save();
                $this->assertFalse(app(ClubLeadership::class)->canLead(userId: $this->applicant, clubId: $this->club));
            } finally {
                DB::rollBack();
            }
        });
    }

    public function test_ended_membership_is_never_revived_by_new_approval_and_other_user_club_have_no_rights(): void
    {
        $this->allowTeaching();
        $this->inSchool(function (): void {
            $staff = ClubStaff::factory()->create(['school_id' => $this->school, 'club_id' => $this->club, 'user_id' => $this->applicant, 'is_active' => false, 'ended_at' => '2026-09-01']);
            $id = $this->inReview();
            $this->fire('approve', $id, $this->reviewer);
            $this->assertFalse($staff->fresh()->is_active);
            $resolver = app(ClubLeadership::class);
            $this->assertFalse($resolver->canLead(userId: $this->applicant, clubId: $this->club));
            $this->assertFalse($resolver->canLead(userId: $this->reviewer, clubId: $this->club));
            $this->assertFalse($resolver->canLead(userId: $this->applicant, clubId: (string) Str::uuid7()));
        });
    }

    public function test_out_of_school_admin_has_no_moderator_grant_but_configured_moderator_can_revoke(): void
    {
        $this->allowTeaching();
        $moderator = $this->reviewer;
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($moderator): void {
            $club = Club::factory()->create();
            $id = app(ClubVettingProcess::class)->submit(payload: ['club_id' => $club->id, 'user_id' => $this->applicant], actorId: $this->applicant);
            $this->fire('start_prescreen', $id, null);
            $this->fire('prescreen_allow', $id, null, ['verdict' => 'allow']);
            $this->rejected(fn () => $this->fire('approve', $id, $moderator));
            $this->app->instance(PlatformModerationReader::class, new class($moderator) implements PlatformModerationReader
            {
                public function __construct(private string $actor) {}

                public function canReviewClubVetting(string $userId): bool
                {
                    return $userId === $this->actor;
                }

                public function actorIdsForClubVetting(): array
                {
                    return [$this->actor];
                }
            });
            $this->fire('approve', $id, $moderator);
            $this->rejected(fn () => $this->fire('revoke', $id, $moderator));
            $this->fire('revoke', $id, $moderator, ['review_notes' => 'Решение разбора.']);
            $this->assertFalse(app(ClubLeadership::class)->canLead(userId: $this->applicant, clubId: $club->id));
        });
    }

    private function inSchool(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }

    private function submit(): string
    {
        return app(ClubVettingProcess::class)->submit(payload: ['club_id' => $this->club, 'user_id' => $this->applicant, 'documents' => []], actorId: $this->applicant);
    }

    private function inReview(): string
    {
        $id = $this->submit();
        $this->fire('start_prescreen', $id, null);
        $this->fire('prescreen_allow', $id, null, ['verdict' => 'allow']);

        return $id;
    }

    private function fire(string $verb, string $id, ?string $actor, array $payload = []): string
    {
        if ($actor === $this->reviewer && app(TenantContext::class)->key()->storedId() === $this->school) {
            return app(SchoolContextResolver::class)->runForSchool(userId: $actor, schoolId: $this->school,
                operation: fn (): string => app(ClubVettingProcess::class)->fire(edge: 'club_vetting.'.$verb, verificationId: $id, payload: $payload, actorId: $actor));
        }

        return app(ClubVettingProcess::class)->fire(edge: 'club_vetting.'.$verb, verificationId: $id, payload: $payload, actorId: $actor);
    }

    private function rejected(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Forbidden operation unexpectedly succeeded.');
        } catch (LogicException $error) {
            $this->assertNotSame('', $error->getMessage());
        }
    }

    private function allowTeaching(bool $allow = true): void
    {
        $this->app->instance(TeachingSanctionReader::class, new class($allow) implements TeachingSanctionReader
        {
            public function __construct(private bool $allow) {}

            public function hasNoActiveTeachingSanction(string $userId): bool
            {
                return $this->allow;
            }
        });
    }

    private function allowFastTrack(): void
    {
        $this->app->instance(SanctionGate::class, new class implements SanctionGate
        {
            public function permitsFastTrack(string $userId): bool
            {
                return true;
            }
        });
    }

    private function allowModerator(): void
    {
        $this->app->instance(PlatformModerationReader::class, new class($this->reviewer) implements PlatformModerationReader
        {
            public function __construct(private string $actor) {}

            public function canReviewClubVetting(string $userId): bool
            {
                return $userId === $this->actor;
            }

            public function actorIdsForClubVetting(): array
            {
                return [$this->actor];
            }
        });
    }

    public function test_delayed_provider_response_cannot_apply_to_resubmitted_materials(): void
    {
        $applicant = $this->applicant;
        $this->app->instance(PrescreenPort::class, new class($applicant) implements PrescreenPort
        {
            public function __construct(private string $applicant) {}

            public function start(array $verification): array
            {
                $process = app(ClubVettingProcess::class);
                $process->fire(edge: 'club_vetting.prescreen_reject', verificationId: $verification['id'], payload: ['verdict' => 'reject'], actorId: null);
                $process->fire(edge: 'club_vetting.resubmit', verificationId: $verification['id'], payload: ['documents' => ['revision' => 2]], actorId: $this->applicant);
                $process->fire(edge: 'club_vetting.start_prescreen', verificationId: $verification['id'], payload: ['request_id' => 'new-generation'], actorId: null);

                return ['verdict' => 'allow', 'content_out' => 'stale material'];
            }
        });
        $this->inSchool(function (): void {
            $id = $this->submit();
            $this->rejected(fn () => app(ClubVettingProcess::class)->startPrescreen($id));
            $verification = ClubStaffVerification::query()->findOrFail($id);
            self::assertSame('prescreen', $verification->status->value);
            self::assertSame('new-generation', $verification->request_id);
            self::assertSame(['revision' => 2], $verification->documents);
            self::assertNull($verification->prescreen_content);
        });
    }

    public function test_reviewer_requests_changes_then_rejects_without_switching_membership(): void
    {
        $this->inSchool(function (): void {
            $id = $this->inReview();
            self::assertSame('changes_requested', $this->fire('request_changes', $id, $this->reviewer, ['review_notes' => 'Нужна новая справка.']));
            $this->fire('resubmit', $id, $this->applicant, ['documents' => ['revision' => 2]]);
            $this->fire('start_prescreen', $id, null);
            $this->fire('prescreen_allow', $id, null, ['verdict' => 'allow']);
            self::assertSame('rejected', $this->fire('reject', $id, $this->reviewer, ['review_notes' => 'Отказ.']));
            $staff = ClubStaffVerification::query()->findOrFail($id)->clubStaff;
            self::assertTrue($staff->is_active);
            self::assertNull($staff->verification_id);
            $this->rejected(fn () => $this->fire('resubmit', $id, $this->applicant));
        });
    }
}

<?php

declare(strict_types=1);

namespace Clubs\Tests\Feature\Vetting;

use Clubs\Application\Ports\Identity\PlatformModerationReader;
use Clubs\Application\Ports\Notifications\NotificationCategory;
use Clubs\Application\Ports\School\TeachingSanctionReader;
use Clubs\Contracts\ClubLeadership;
use Clubs\Contracts\ClubVettingProcess;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Clubs\Tests\Support\OwnerDoubles;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Files\Domain\Models\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationData;
use Notifications\Domain\Models\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Platform\Domain\Models\DomainEventInbox;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Infrastructure\Outbox\DomainEventDeliveryJob;
use Platform\Infrastructure\Outbox\OutboxRelay;
use SchoolOrg\Tests\Support\SchoolContextResolver;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/Support/functions.php';

final class ClubVettingConcurrencyTest extends ServiceTestCase
{
    use CommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        OwnerDoubles::bind();
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_concurrent_first_submissions_have_one_staff_and_one_nonterminal_verification(): void
    {
        $fixture = $this->fixture();
        [$first, $second] = $this->race($fixture, 'duplicate');
        self::assertSame('accepted', $first['result']);
        self::assertSame('duplicate', $second['result']);
        self::assertSame('23505', $second['sqlstate']);
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school_id']), function () use ($fixture): void {
            self::assertSame(1, ClubStaff::query()->where('club_id', $fixture['club_id'])->where('user_id', $fixture['user_id'])->count());
            self::assertSame(1, ClubStaffVerification::query()->count());
            self::assertFalse(app(ClubLeadership::class)->canLead(userId: $fixture['user_id'], clubId: $fixture['club_id']));
        });
    }

    /** @return array<string, array{string}> */
    public static function sourceOrders(): array
    {
        return ['revoke commits before reuse' => ['revoke-first'], 'reuse reads approved before revoke' => ['reuse-first']];
    }

    #[DataProvider('sourceOrders')]
    public function test_source_revoke_and_reuse_serialize_on_the_source_row(string $scenario): void
    {
        $fixture = $this->fixture(withSource: true);
        [$first, $second] = $this->race($fixture, $scenario);
        self::assertSame('accepted', $first['result']);
        self::assertSame($scenario === 'revoke-first' ? 'denied' : 'accepted', $second['result']);
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school_id']), function () use ($fixture, $scenario): void {
            $source = ClubStaffVerification::query()->findOrFail($fixture['source_id']);
            self::assertSame('rejected', $source->status->value);
            self::assertSame($source->id, $source->clubStaff->verification_id);
            self::assertTrue($source->clubStaff->is_active);
            self::assertNull($source->clubStaff->ended_at);
            $targets = ClubStaffVerification::query()->where('reused_from_verification_id', $source->id)->get();
            self::assertCount($scenario === 'revoke-first' ? 0 : 1, $targets);
            if ($scenario === 'reuse-first') {
                self::assertSame('in_review', $targets->sole()->status->value);
            }
            self::assertFalse(app(ClubLeadership::class)->canLead(userId: $fixture['user_id'], clubId: $fixture['club_id']));
        });
    }

    public function test_committed_owner_events_are_relayed_once_and_duplicate_job_does_not_repeat_delivery(): void
    {
        Queue::fake([DomainEventDeliveryJob::class]);
        $fixture = $this->fixture();
        $this->app->instance(TeachingSanctionReader::class, new class implements TeachingSanctionReader
        {
            public function hasNoActiveTeachingSanction(string $userId): bool
            {
                return true;
            }
        });
        $this->app->instance(PlatformModerationReader::class, new class($fixture['reviewer_id']) implements PlatformModerationReader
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
        $bus = Mockery::mock(NotificationBus::class);
        $bus->shouldNotReceive('deferParentNotification');
        // submitted(2), prescreen(1), in_review(2), approved(2), revoked(2).
        $bus->shouldReceive('notify')->times(9)->andReturnUsing(function (string $recipientId, NotificationCategory $category, array $payload, ?string $schoolId): NotificationData {
            self::assertSame(NotificationCategory::Moderation, $category);
            self::assertSame(['event_id', 'event_name'], array_keys($payload));

            $notification = Notification::query()->create(['type' => $category->value, 'notifiable_type' => User::class, 'notifiable_id' => $recipientId, 'data' => $payload, 'category' => $category, 'school_id' => $schoolId]);

            return new NotificationData(id: $notification->id, createdAt: $notification->created_at->toDateTimeImmutable(), recipientId: $recipientId, category: $category->value, payload: $payload, schoolId: $schoolId);
        });
        $this->app->instance(NotificationBus::class, $bus);
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school_id']), function () use ($fixture): void {
            DB::transaction(function () use ($fixture): void {
                $process = app(ClubVettingProcess::class);
                $id = $process->submit(payload: ['club_id' => $fixture['club_id'], 'user_id' => $fixture['user_id']], actorId: $fixture['user_id']);
                foreach ([['start_prescreen', null, []], ['prescreen_allow', null, ['verdict' => 'allow']], ['approve', $fixture['reviewer_id'], []], ['revoke', $fixture['reviewer_id'], ['review_notes' => 'Решение разбора.']]] as [$verb, $actor, $payload]) {
                    $fire = fn (): string => $process->fire(edge: 'club_vetting.'.$verb, verificationId: $id, payload: $payload, actorId: $actor);
                    $actor === null ? $fire() : app(SchoolContextResolver::class)->runForSchool(userId: $actor, schoolId: $fixture['school_id'], operation: $fire);
                }
                self::assertSame(0, Notification::query()->count());
                Queue::assertNothingPushed();
            });
        });
        self::assertSame(0, DB::connection()->transactionLevel());
        $relay = app(OutboxRelay::class);
        self::assertSame(5, $relay->sweep());
        Queue::assertPushed(DomainEventDeliveryJob::class, 5);
        foreach (Queue::pushed(DomainEventDeliveryJob::class) as $job) {
            $job->handle($relay);
            $job->handle($relay);
        }
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school_id']), function (): void {
            self::assertSame(9, Notification::query()->count());
            self::assertSame(5, DomainEventInbox::query()->where('consumer_key', 'notify.route_event')->count());
            self::assertSame(5, DomainEventOutbox::query()->where('status', 'delivered')->count());
        });
    }

    private function fixture(bool $withSource = false): array
    {
        $schoolId = clubsSchool()->id;
        $userId = clubsAccount()->id;
        $reviewerId = clubsAccount()->id;

        return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $userId, $reviewerId, $withSource): array {
            SchoolStaff::factory()->create(['school_id' => $schoolId, 'user_id' => $reviewerId, 'position' => 'admin', 'is_active' => true]);
            $club = Club::factory()->create(['school_id' => $schoolId]);
            $input = ['school_id' => $schoolId, 'user_id' => $userId, 'reviewer_id' => $reviewerId, 'club_id' => $club->id];
            if ($withSource) {
                $sourceClub = Club::factory()->create(['school_id' => $schoolId]);
                $staff = ClubStaff::factory()->create(['school_id' => $schoolId, 'club_id' => $sourceClub->id, 'user_id' => $userId]);
                $source = ClubStaffVerification::factory()->create(['school_id' => $schoolId, 'club_staff_id' => $staff->id, 'status' => 'approved']);
                $staff->forceFill(['verification_id' => $source->id])->save();
                $input['source_id'] = $source->id;
            }

            return $input;
        });
    }

    public function test_direct_files_replacements_serialize_and_leave_only_the_last_set(): void
    {
        $fixture = $this->fixture();
        $fixture = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school_id']), function () use ($fixture): array {
            $id = app(ClubVettingProcess::class)->submit(payload: ['club_id' => $fixture['club_id'], 'user_id' => $fixture['user_id']], actorId: $fixture['user_id']);
            $files = [File::factory()->create(['school_id' => $fixture['school_id'], 'uploaded_by' => $fixture['user_id']]), File::factory()->create(['school_id' => $fixture['school_id'], 'uploaded_by' => $fixture['user_id']])];

            return [...$fixture, 'source_id' => $id, 'first_file_id' => $files[0]->id, 'second_file_id' => $files[1]->id];
        });
        [$first, $second] = $this->race($fixture, 'replacement');
        self::assertSame('accepted', $first['result']);
        self::assertSame('accepted', $second['result']);
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school_id']), function () use ($fixture): void {
            self::assertSame([$fixture['second_file_id']], File::query()->where('attachable_type', ClubStaffVerification::class)->where('attachable_id', $fixture['source_id'])->pluck('id')->all());
            self::assertNull(File::query()->findOrFail($fixture['first_file_id'])->attachable_id);
        });
    }

    public function test_teacher_source_is_rechecked_after_concurrent_staff_deactivation(): void
    {
        $fixture = $this->fixture();
        $fixture = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school_id']), function () use ($fixture): array {
            $staff = SchoolStaff::factory()->create(['school_id' => $fixture['school_id'], 'user_id' => $fixture['user_id'], 'is_active' => true]);
            StaffVerification::factory()->create(['school_id' => $fixture['school_id'], 'school_staff_id' => $staff->id, 'status' => 'approved']);

            return [...$fixture, 'teacher_staff_id' => $staff->id];
        });
        [$first, $second] = $this->race($fixture, 'teacher-fire');
        self::assertSame('accepted', $first['result']);
        self::assertSame('denied', $second['result']);
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school_id']), function (): void {
            self::assertSame(0, ClubStaffVerification::query()->count());
        });
    }

    private function race(array $fixture, string $scenario): array
    {
        $barrier = storage_path('framework/testing/club-vetting-'.Str::uuid());
        file_put_contents($barrier.'.json', json_encode([...$fixture, 'scenario' => $scenario, 'barrier' => $barrier], JSON_THROW_ON_ERROR));
        $worker = __DIR__.'/Fixtures/club-vetting-worker.php';
        $first = new Process([PHP_BINARY, $worker, $barrier.'.json', 'first'], base_path(), timeout: 25);
        $second = new Process([PHP_BINARY, $worker, $barrier.'.json', 'second'], base_path(), timeout: 25);
        try {
            $first->start();
            $this->await(fn (): bool => is_file($barrier.'.ready'), $first);
            $second->start();
            $this->await(fn (): bool => DB::selectOne("SELECT count(*) AS count FROM pg_stat_activity WHERE application_name = 'edufy-club-vetting-second' AND wait_event_type = 'Lock'")->count > 0, $second);
            touch($barrier.'.release');
            $first->wait();
            $second->wait();
            self::assertTrue($first->isSuccessful(), $first->getErrorOutput().$first->getOutput());
            self::assertTrue($second->isSuccessful(), $second->getErrorOutput().$second->getOutput());

            return [json_decode($first->getOutput(), true, flags: JSON_THROW_ON_ERROR), json_decode($second->getOutput(), true, flags: JSON_THROW_ON_ERROR)];
        } finally {
            $first->stop();
            $second->stop();
            foreach (glob($barrier.'.*') as $path) {
                unlink($path);
            }
        }
    }

    private function await(callable $condition, Process $process): void
    {
        $deadline = microtime(true) + 10;
        while (! $condition()) {
            if (! $process->isRunning() || microtime(true) > $deadline) {
                self::fail('Club vetting barrier failed: '.$process->getErrorOutput().$process->getOutput());
            }
            usleep(20_000);
        }
    }
}

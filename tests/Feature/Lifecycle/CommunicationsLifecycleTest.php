<?php

declare(strict_types=1);

namespace Tests\Feature\Lifecycle;

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Lifecycle\RetentionHoldLookupFailed;
use Edufy\Kernel\Lifecycle\RetentionHoldReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Contracts\Hold;
use Files\Domain\Models\File;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Infrastructure\Erasure\MessengerErasureHandler;
use Messenger\Infrastructure\Lifecycle\HeldMessageRetentionPolicy;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Models\Report;
use Platform\Application\Lifecycle\CompletenessReport;
use Platform\Application\Lifecycle\RunRetentionPurge;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\RetentionHoldFacts;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Infrastructure\Lifecycle\CommunicationsRetentionGuard;
use SchoolOrg\Domain\Models\School;
use Social\Contracts\SocialPort;
use Social\Infrastructure\Erasure\SocialErasureHandler;
use Tests\TestCase;

/**
 * @group CommunicationsLifecycle
 */
final class CommunicationsLifecycleTest extends TestCase
{
    use DatabaseMigrations;

    private TenantContext $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['messenger.driver' => 'fake']);
        config(['social.driver' => 'fake']);
        $this->tenant = app(TenantContext::class);
        $this->seed(SetScopeLevelsSeeder::class);
        $this->seed(SetDefinitionsSeeder::class);
    }

    protected function tearDown(): void
    {
        $this->tenant->clear();
        parent::tearDown();
    }

    /** @return array{candidates:int,purged:int,skipped:array<string,int>} */
    private function runHeldMessagesRetention(): array
    {
        return app(RunRetentionPurge::class)->execute(contour: 'msg_held_messages')['msg_held_messages'];
    }

    public function test_reports_erasure_completeness_with_bypassed_package_contours_when_drivers_are_missing(): void
    {
        $subject = User::factory()->create();
        $messengerReport = app(MessengerErasureHandler::class)->erase(subjectUserId: $subject->id);
        $socialReport = app(SocialErasureHandler::class)->erase(subjectUserId: $subject->id);

        $completeness = CompletenessReport::fromResults(
            registry: app(DataLifecycleRegistry::class),
            retentionResults: [],
            erasureReports: [
                'msg_host' => $messengerReport->toArray(),
                'soc_host' => $socialReport->toArray(),
            ],
            messengerPort: app(MessengerPort::class)->erase(subjectUserId: $subject->id),
            socialPort: app(SocialPort::class)->erase(subjectUserId: $subject->id),
        );

        $this->assertGreaterThanOrEqual(2, $completeness->erasureContoursBypassed);
        $this->assertFalse($completeness->isErasureComplete());
        $this->assertNotEmpty($completeness->bypassedContours);
    }

    public function test_skips_retention_purge_for_held_messages_tied_to_active_complaints(): void
    {
        $school = School::factory()->create();
        $this->tenant->runFor(new TenantKey('school', $school->id), function () use ($school): void {
            $report = Report::factory()->create(['school_id' => $school->id, 'status' => ReportStatus::Open->value]);
            HeldMessage::factory()->create([
                'sender_id' => User::factory()->create()->id,
                'report_id' => $report->id,
                'body' => 'held content',
                'created_at' => now()->subDays(2000),
            ]);
        });

        $results = $this->runHeldMessagesRetention();
        $this->assertSame(0, $results['purged']);
        $this->assertGreaterThanOrEqual(1, $results['skipped']['active_complaint'] ?? 0);
        $this->assertSame(
            'held content',
            $this->tenant->runFor(TenantKey::platform(), fn () => HeldMessage::query()->value('body')),
        );
    }

    public function test_tombstones_eligible_held_messages_without_physical_delete_when_guards_expire(): void
    {
        $school = School::factory()->create();
        $heldId = $this->tenant->runFor(new TenantKey('school', $school->id), function () use ($school): string {
            $report = Report::factory()->create(['school_id' => $school->id, 'status' => ReportStatus::Resolved->value]);

            return (string) HeldMessage::factory()->create([
                'sender_id' => User::factory()->create()->id,
                'report_id' => $report->id,
                'body' => 'old content',
                'created_at' => now()->subDays(2000),
            ])->id;
        });

        $results = $this->runHeldMessagesRetention();
        $this->assertGreaterThanOrEqual(1, $results['purged']);
        $this->assertTrue($this->tenant->runFor(TenantKey::platform(), fn () => HeldMessage::query()->whereKey($heldId)->exists()));
        $this->assertNull($this->tenant->runFor(TenantKey::platform(), fn () => HeldMessage::query()->whereKey($heldId)->value('body')));
    }

    public function test_uses_tombstone_mechanism_for_messenger_retention_policies(): void
    {
        $this->assertSame('tombstone', app(HeldMessageRetentionPolicy::class)->mechanism());
    }

    public function test_owner_reader_failure_skips_purge_instead_of_deleting(): void
    {
        $school = School::factory()->create();
        $heldId = $this->tenant->runFor(new TenantKey('school', $school->id), function () use ($school): string {
            $report = Report::factory()->create(['school_id' => $school->id, 'status' => ReportStatus::Resolved->value]);

            return (string) HeldMessage::factory()->create([
                'sender_id' => User::factory()->create()->id,
                'report_id' => $report->id,
                'body' => 'must remain',
                'created_at' => now()->subDays(2000),
            ])->id;
        });

        $guard = new CommunicationsRetentionGuard;
        $guard->register(new class implements RetentionHoldReader
        {
            public function skipReason(string $table, string $rowId): ?string
            {
                throw new RetentionHoldLookupFailed('owner reader unavailable');
            }
        });
        app()->instance(RetentionHoldFacts::class, $guard);

        $results = $this->runHeldMessagesRetention();
        $this->assertSame(0, $results['purged']);
        $this->assertGreaterThanOrEqual(1, $results['skipped']['owner_unavailable'] ?? 0);
        $this->assertSame(
            'must remain',
            $this->tenant->runFor(TenantKey::platform(), fn () => HeldMessage::query()->whereKey($heldId)->value('body')),
        );
    }

    public function test_skips_channel_meta_tombstone_when_attachment_has_legal_hold(): void
    {
        $school = School::factory()->create();
        $channelId = $this->tenant->runFor(new TenantKey('school', $school->id), function () use ($school): string {
            $channel = ChannelMeta::factory()->create([
                'school_id' => $school->id,
                'provisioned_by' => User::factory()->create()->id,
                'created_at' => now()->subDays(2000),
            ]);
            $file = File::factory()->create([
                'school_id' => $school->id,
                'attachable_type' => 'msg_channel_meta',
                'attachable_id' => $channel->id,
            ]);
            app(Hold::class)->hold(fileId: $file->id, until: now()->addYear(), reason: 'legal_hold');

            return (string) $channel->id;
        });

        $results = app(RunRetentionPurge::class)->execute(contour: 'msg_channel_meta')['msg_channel_meta'];
        $this->assertSame(0, $results['purged']);
        $this->assertGreaterThanOrEqual(1, $results['skipped']['legal_hold'] ?? 0);
        $this->assertNotNull(
            $this->tenant->runFor(new TenantKey('school', $school->id), fn () => ChannelMeta::query()->whereKey($channelId)->value('provisioned_by')),
        );
    }
}

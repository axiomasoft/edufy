<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Clubs\Contracts\ClubVettingProcess;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\FileVisibility;
use Files\Contracts\PublishFile;
use Files\Contracts\ReplaceAttachments;
use Files\Contracts\ResolveDownload;
use Files\Contracts\ScanStatus;
use Files\Domain\Models\File;
use Identity\Contracts\SchoolPermissionReader;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class ClubVettingAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_submit_and_resubmit_deduplicate_uuid_scans_and_replace_materials_atomically(): void
    {
        $fixture = $this->fixture();
        app(TenantContext::class)->runForSchool(schoolId: $fixture['school'], operation: function () use ($fixture): void {
            $old = $this->scan($fixture);
            $new = $this->scan($fixture);
            $process = app(ClubVettingProcess::class);
            $id = $process->submit(payload: ['club_id' => $fixture['club'], 'user_id' => $fixture['candidate'], 'documents' => ['profile' => 'old'], 'document_file_ids' => [$old->id, $old->id]], actorId: $fixture['candidate']);
            self::assertSame(1, File::query()->where('attachable_id', $id)->count());
            $this->requestCorrections($id);

            $process->fire(edge: 'club_vetting.resubmit', verificationId: $id, payload: ['documents' => ['profile' => 'corrected'], 'document_file_ids' => [$new->id, $new->id]], actorId: $fixture['candidate']);

            $verification = ClubStaffVerification::query()->findOrFail($id);
            self::assertSame('submitted', $verification->status->value);
            self::assertSame(['profile' => 'corrected'], $verification->documents);
            self::assertNull($verification->request_id);
            self::assertNull($verification->case_id);
            self::assertNull($verification->prescreen_content);
            self::assertNull($verification->review_notes);
            self::assertNull($old->fresh()->attachable_id);
            self::assertNull($old->fresh()->attachable_type);
            self::assertSame($id, $new->fresh()->attachable_id);
            self::assertSame(ClubStaffVerification::class, $new->fresh()->attachable_type);
            self::assertSame(1, File::query()->where('attachable_id', $id)->count());
        });
    }

    /** @return array<string, array{string}> */
    public static function forbiddenSources(): array
    {
        return ['unrelated same-school uploader' => ['third_party'], 'reviewer is also a third-party uploader' => ['reviewer'], 'foreign school scan' => ['foreign_school'], 'scan already bound elsewhere' => ['already_bound']];
    }

    #[DataProvider('forbiddenSources')]
    public function test_invalid_replacement_rolls_back_materials_prior_links_state_and_events(string $source): void
    {
        $fixture = $this->fixture();
        $foreign = null;
        if ($source === 'foreign_school') {
            $foreignSchool = School::factory()->create()->id;
            $foreign = app(TenantContext::class)->runForSchool(schoolId: $foreignSchool, operation: fn (): File => File::factory()->create(['school_id' => $foreignSchool, 'uploaded_by' => $fixture['candidate']]));
        }
        app(TenantContext::class)->runForSchool(schoolId: $fixture['school'], operation: function () use ($fixture, $source, $foreign): void {
            $old = $this->scan($fixture);
            $new = $this->scan($fixture);
            $process = app(ClubVettingProcess::class);
            $id = $process->submit(payload: ['club_id' => $fixture['club'], 'user_id' => $fixture['candidate'], 'documents' => ['profile' => 'original'], 'document_file_ids' => [$old->id]], actorId: $fixture['candidate']);
            $this->requestCorrections($id);
            $invalid = $foreign ?? $this->scan($fixture, $source === 'reviewer' ? $fixture['reviewer'] : ($source === 'third_party' ? $fixture['other'] : null));
            if ($source === 'already_bound') {
                $otherClub = Club::factory()->create(['school_id' => $fixture['school']]);
                $otherId = $process->submit(payload: ['club_id' => $otherClub->id, 'user_id' => $fixture['candidate'], 'document_file_ids' => [$invalid->id]], actorId: $fixture['candidate']);
                self::assertSame($otherId, $invalid->fresh()->attachable_id);
            }
            $before = ClubStaffVerification::query()->findOrFail($id)->attributesToArray();
            $invalidBefore = $source === 'foreign_school' ? null : $invalid->fresh()->attributesToArray();
            $eventCount = DomainEventOutbox::query()->count();

            try {
                $process->fire(edge: 'club_vetting.resubmit', verificationId: $id, payload: ['documents' => ['profile' => 'must roll back'], 'document_file_ids' => [$new->id, $invalid->id]], actorId: $fixture['candidate']);
                self::fail('A scan from a forbidden owner must reject the entire resubmission.');
            } catch (LogicException) {
                self::assertSame($before, ClubStaffVerification::query()->findOrFail($id)->attributesToArray());
                self::assertSame($id, $old->fresh()->attachable_id);
                self::assertSame(ClubStaffVerification::class, $old->fresh()->attachable_type);
                self::assertNull($new->fresh()->attachable_id);
                self::assertNull($new->fresh()->attachable_type);
                self::assertSame($eventCount, DomainEventOutbox::query()->count());
                if ($invalidBefore !== null) {
                    self::assertSame($invalidBefore, $invalid->fresh()->attributesToArray());
                }
            }
        });
    }

    public function test_invalid_submit_leaves_no_verification_staff_or_outbox(): void
    {
        $fixture = $this->fixture();
        app(TenantContext::class)->runForSchool(schoolId: $fixture['school'], operation: function () use ($fixture): void {
            $file = $this->scan($fixture, $fixture['other']);
            try {
                app(ClubVettingProcess::class)->submit(payload: ['club_id' => $fixture['club'], 'user_id' => $fixture['candidate'], 'documents' => ['profile' => 'private'], 'document_file_ids' => [$file->id]], actorId: $fixture['candidate']);
                self::fail('Third-party scan must reject submit.');
            } catch (LogicException) {
                self::assertSame(0, ClubStaffVerification::query()->count());
                self::assertSame(0, ClubStaff::query()->count());
                self::assertSame(0, DomainEventOutbox::query()->count());
                self::assertNull($file->fresh()->attachable_id);
            }
        });
    }

    public function test_clean_scan_is_private_to_candidate_and_own_reviewer_even_when_marked_public(): void
    {
        $fixture = $this->fixture();
        $fileId = app(TenantContext::class)->runForSchool(schoolId: $fixture['school'], operation: function () use ($fixture): string {
            $file = $this->scan($fixture);
            app(ClubVettingProcess::class)->submit(payload: ['club_id' => $fixture['club'], 'user_id' => $fixture['candidate'], 'document_file_ids' => [$file->id]], actorId: $fixture['candidate']);
            $file->forceFill(['scan_status' => ScanStatus::Clean, 'visibility' => FileVisibility::Public])->save();
            $downloads = app(ResolveDownload::class);
            self::assertSame($file->id, $downloads->resolve(fileId: $file->id, actorId: $fixture['candidate'])?->id);
            self::assertSame($file->id, $downloads->resolve(fileId: $file->id, actorId: $fixture['reviewer'])?->id);
            self::assertNull($downloads->resolve(fileId: $file->id, actorId: $fixture['other']));
            foreach ([$fixture['candidate'], $fixture['reviewer'], $fixture['other']] as $actorId) {
                try {
                    app(PublishFile::class)->publish(fileId: $file->id, actorId: $actorId);
                    self::fail('Vetting scans cannot be published.');
                } catch (LogicException) {
                    self::assertFalse(app(AttachableRegistry::class)->visibilityFor(ClubStaffVerification::class)->canPublish(file: $file->toData(), actorId: $actorId));
                }
            }

            return $file->id;
        });
        $foreignSchool = School::factory()->create()->id;
        app(TenantContext::class)->runForSchool(schoolId: $foreignSchool, operation: function () use ($fixture, $fileId): void {
            self::assertNull(app(ResolveDownload::class)->resolve(fileId: $fileId, actorId: $fixture['reviewer']));
        });
    }

    public function test_unregistered_morph_replacement_rejects_without_changing_the_file(): void
    {
        $fixture = $this->fixture();
        app(TenantContext::class)->runForSchool(schoolId: $fixture['school'], operation: function () use ($fixture): void {
            $file = $this->scan($fixture);
            try {
                app(ReplaceAttachments::class)->replace(attachableType: 'unknown.type', attachableId: $fixture['club'], fileIds: [$file->id]);
                self::fail('An unregistered morph must reject.');
            } catch (LogicException) {
                self::assertNull($file->fresh()->attachable_type);
                self::assertNull($file->fresh()->attachable_id);
            }
        });
    }

    /** @return array{school: string, club: string, candidate: string, reviewer: string, other: string} */
    private function fixture(): array
    {
        $school = School::factory()->create()->id;
        $candidate = User::factory()->create()->id;
        $reviewer = User::factory()->create()->id;
        $other = User::factory()->create()->id;
        $club = app(TenantContext::class)->runForSchool(schoolId: $school, operation: fn (): string => Club::factory()->create(['school_id' => $school])->id);
        $this->app->instance(SchoolPermissionReader::class, new class($reviewer) implements SchoolPermissionReader
        {
            public function __construct(private string $reviewer) {}

            public function roleFor(string $actorId, string $permission): ?string
            {
                return $actorId === $this->reviewer && $permission === 'app.contingent.vetting.review' ? 'admin' : null;
            }

            public function actorIdsFor(string $permission): array
            {
                return $permission === 'app.contingent.vetting.review' ? [$this->reviewer] : [];
            }
        });

        return compact('school', 'club', 'candidate', 'reviewer', 'other');
    }

    private function scan(array $fixture, ?string $uploader = null): File
    {
        return File::factory()->create(['school_id' => $fixture['school'], 'uploaded_by' => $uploader ?? $fixture['candidate']]);
    }

    private function requestCorrections(string $id): void
    {
        $process = app(ClubVettingProcess::class);
        $process->fire(edge: 'club_vetting.start_prescreen', verificationId: $id, payload: ['request_id' => 'old-request'], actorId: null);
        $process->fire(edge: 'club_vetting.prescreen_hold', verificationId: $id, payload: ['verdict' => 'hold', 'case_id' => 'old-case'], actorId: null);
        $process->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'reject', 'case_id' => 'old-case', 'request_id' => 'old-request', 'content_out' => 'redacted', 'review_notes' => 'Replace scans']);
    }
}

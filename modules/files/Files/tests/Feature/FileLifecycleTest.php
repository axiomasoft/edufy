<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Files\Contracts\FileBytes;
use Files\Contracts\Hold;
use Files\Domain\Detectors\HeldPurgeCandidatesDetector;
use Files\Domain\Models\File;
use Files\Infrastructure\Lifecycle\FileBytePurge;
use Files\Infrastructure\Lifecycle\FileRetentionLock;
use Files\Infrastructure\Lifecycle\SubjectFileTombstone;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FileLifecycleTest extends TestCase
{
    use CommittedDatabase;

    protected function connectionsToTransact(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::unprepared('CREATE SCHEMA IF NOT EXISTS identity');
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid) RETURNS void
LANGUAGE plpgsql AS $$ BEGIN RETURN; END $$;
SQL);
        Storage::fake('testing');
    }

    public function test_tombstone_is_idempotent_and_keeps_the_row(): void
    {
        $school = (string) Str::uuid7();
        $actor = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor): void {
            $old = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor, 'created_at' => now()->subDays(800)]);
            $young = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor, 'created_at' => now()->subDays(10)]);
            Storage::disk('testing')->put($old->storage_key, 'physical bytes');
            Storage::disk('testing')->put($young->storage_key, 'fresh bytes');
            $first = app(FileBytePurge::class)->purge(at: CarbonImmutable::now('UTC'));
            $this->assertSame(1, $first->purged);
            $this->assertFalse(Storage::disk('testing')->exists($old->storage_key));
            $this->assertTrue(Storage::disk('testing')->exists($young->storage_key));
            $this->assertNotNull($old->refresh()->bytes_purged_at);
            $this->assertNotNull($old->expires_at);
            $this->assertSame(0, app(FileBytePurge::class)->purge(at: CarbonImmutable::now('UTC'))->purged);
        });
    }

    public function test_legal_hold_keeps_bytes_and_erasure_tombstone_does_not_revisit_the_provider(): void
    {
        $school = (string) Str::uuid7();
        $actor = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor): void {
            $held = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor]);
            $open = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor]);
            Storage::disk('testing')->put($held->storage_key, 'held personal bytes');
            Storage::disk('testing')->put($open->storage_key, 'subject bytes');
            app(Hold::class)->hold(fileId: $held->id, until: now()->addDays(10), reason: 'legal_hold');
            $report = app(SubjectFileTombstone::class)->erase(subjectUserId: $actor);
            $this->assertSame(1, $report->counts['retained']);
            $this->assertSame(1, $report->counts['tombstoned']);
            $this->assertTrue(Storage::disk('testing')->exists($held->storage_key));
            $this->assertFalse(Storage::disk('testing')->exists($open->storage_key));
            $this->assertNull($held->refresh()->expires_at);
            $this->assertNotNull($open->refresh()->bytes_purged_at);
            $provider = \Mockery::mock(FileBytes::class);
            $provider->shouldNotReceive('delete');
            $again = app()->makeWith(SubjectFileTombstone::class, ['bytes' => $provider])->erase(subjectUserId: $actor);
            $this->assertSame(1, $again->counts['tombstoned']);
        });
    }

    /** @return array<string, array{string, int}> */
    public static function unknownHolds(): array
    {
        return [
            'expired future policy' => ['future_policy', -1],
            'active future policy' => ['future_policy', 1],
            'empty reason' => ['', -1],
            'case mismatch' => ['LEGAL_HOLD', -1],
        ];
    }

    #[DataProvider('unknownHolds')]
    public function test_unknown_hold_never_authorizes_retention_deletion(string $reason, int $holdDays): void
    {
        $school = (string) Str::uuid7();
        $actor = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor, $reason, $holdDays): void {
            $file = $this->fileWithPersistedHold($school, $actor, $reason, $holdDays);
            /** @var Factory&MockInterface $provider */
            $provider = \Mockery::mock(Factory::class);
            $provider->shouldNotReceive('disk');
            $at = CarbonImmutable::now('UTC');

            $result = (new FileBytePurge(
                lock: app(FileRetentionLock::class),
                bytes: app(FileBytes::class),
                legacyStorage: $provider,
            ))->purge(at: $at);

            $this->assertSame(['candidates' => 1, 'purged' => 0, 'skipped' => ['unknown_hold' => 1]], $result->toArray());
            $this->assertSame([$file->id], app(HeldPurgeCandidatesDetector::class)->ids(olderThan: $at->subDays(730), at: $at));
            $this->assertNull($file->refresh()->expires_at);
            $this->assertNull($file->bytes_purged_at);
            $this->assertSame($reason, $file->retention_hold_reason);
            $this->assertSame('proof.pdf', $file->original_name);
            $this->assertSame('held personal bytes', Storage::disk('testing')->get($file->storage_key));
        });
    }

    #[DataProvider('unknownHolds')]
    public function test_unknown_hold_blocks_erasure_before_tombstoning(string $reason, int $holdDays): void
    {
        $school = (string) Str::uuid7();
        $actor = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor, $reason, $holdDays): void {
            $file = $this->fileWithPersistedHold($school, $actor, $reason, $holdDays);
            $provider = \Mockery::mock(FileBytes::class);
            $provider->shouldNotReceive('delete');

            try {
                app()->makeWith(SubjectFileTombstone::class, ['bytes' => $provider])->erase(subjectUserId: $actor);
                $this->fail('An unknown retention policy must not authorize subject erasure.');
            } catch (LogicException $error) {
                $this->assertSame('Unknown attachment retention hold; owner policy verification required.', $error->getMessage());
            }

            $this->assertNull($file->refresh()->expires_at);
            $this->assertNull($file->bytes_purged_at);
            $this->assertSame($reason, $file->retention_hold_reason);
            $this->assertSame('proof.pdf', $file->original_name);
            $this->assertSame('held personal bytes', Storage::disk('testing')->get($file->storage_key));
        });
    }

    /** @return array<string, array{string, int, bool}> */
    public static function knownHolds(): array
    {
        return [
            'legal hold requires release' => ['legal_hold', -1, false],
            'academic archive requires release' => ['academic_archive', -1, false],
            'active investigation' => ['investigation', 1, false],
            'expired investigation' => ['investigation', -1, true],
        ];
    }

    #[DataProvider('knownHolds')]
    public function test_known_hold_expiration_semantics_are_preserved(string $reason, int $holdDays, bool $purged): void
    {
        $school = (string) Str::uuid7();
        $actor = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor, $reason, $holdDays, $purged): void {
            $file = $this->fileWithPersistedHold($school, $actor, $reason, $holdDays);

            $result = app(FileBytePurge::class)->purge(at: CarbonImmutable::now('UTC'));

            $this->assertSame(['candidates' => 1, 'purged' => (int) $purged, 'skipped' => $purged ? [] : [$reason => 1]], $result->toArray());
            $this->assertSame(! $purged, Storage::disk('testing')->exists($file->storage_key));
            $this->assertSame($purged, $file->refresh()->bytes_purged_at !== null);
            $this->assertSame($purged, $file->expires_at !== null);
        });
    }

    public function test_lifecycle_operations_do_not_reach_another_tenants_unknown_hold(): void
    {
        $school = (string) Str::uuid7();
        $foreignSchool = (string) Str::uuid7();
        $actor = (string) Str::uuid7();
        $tenant = app(TenantContext::class);
        $foreign = $tenant->runFor(new TenantKey('school', $foreignSchool), fn (): File => $this->fileWithPersistedHold($foreignSchool, $actor, 'future_policy', -1));

        $tenant->runFor(new TenantKey('school', $school), function () use ($school, $actor): void {
            $old = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor, 'created_at' => now()->subDays(800)]);
            $young = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor]);
            Storage::disk('testing')->put($old->storage_key, 'expired bytes');
            Storage::disk('testing')->put($young->storage_key, 'subject bytes');

            $result = app(FileBytePurge::class)->purge(at: CarbonImmutable::now('UTC'));
            $this->assertSame(['candidates' => 1, 'purged' => 1, 'skipped' => []], $result->toArray());
            $this->assertSame([], app(HeldPurgeCandidatesDetector::class)->ids(olderThan: CarbonImmutable::now('UTC')->subDays(730), at: CarbonImmutable::now('UTC')));
            $report = app(SubjectFileTombstone::class)->erase(subjectUserId: $actor);
            $this->assertSame(['tombstoned' => 2, 'retained' => 0], $report->counts);
            $this->assertFalse(Storage::disk('testing')->exists($old->storage_key));
            $this->assertFalse(Storage::disk('testing')->exists($young->storage_key));
        });

        $tenant->runFor(new TenantKey('school', $foreignSchool), function () use ($foreign): void {
            $this->assertNull($foreign->refresh()->expires_at);
            $this->assertNull($foreign->bytes_purged_at);
            $this->assertSame('future_policy', $foreign->retention_hold_reason);
            $this->assertSame('held personal bytes', Storage::disk('testing')->get($foreign->storage_key));
        });
    }

    private function fileWithPersistedHold(string $school, string $actor, string $reason, int $holdDays): File
    {
        $file = File::factory()->create(['school_id' => $school, 'uploaded_by' => $actor, 'created_at' => now()->subDays(800)]);
        // Seed forward-versioned persisted data without widening the Hold contract's accepted reasons.
        DB::connection()->getPdo()->prepare('UPDATE att_files SET retention_hold_reason = ?, retention_hold_until = ? WHERE id = ? AND school_id = ?')
            ->execute([$reason, now()->addDays($holdDays)->toDateTimeString(), $file->id, $school]);
        Storage::disk('testing')->put($file->storage_key, 'held personal bytes');

        return $file->refresh();
    }
}

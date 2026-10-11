<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Contracts\Hold;
use Files\Domain\Models\File;
use Files\Infrastructure\Lifecycle\FileBytePurge;
use Files\Infrastructure\Lifecycle\FileRetentionLock;
use Files\Infrastructure\Lifecycle\SubjectFileTombstone;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class FileLifecycleTest extends TestCase
{
    use DatabaseMigrations;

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
            $provider = \Mockery::mock(Factory::class);
            $provider->shouldNotReceive('disk');
            $again = (new SubjectFileTombstone(lock: app(FileRetentionLock::class), storage: $provider))->erase(subjectUserId: $actor);
            $this->assertSame(1, $again->counts['tombstoned']);
        });
    }
}

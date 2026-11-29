<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Files\Contracts\ConditionalFileWrite;
use Files\Contracts\ConditionalWriteResult;
use Files\Domain\Models\File;
use Files\Infrastructure\Lifecycle\FileBytePurge;
use Files\Infrastructure\Storage\FilesDisk;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File as Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FileRecoveryVerificationTest extends TestCase
{
    use CommittedDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('app/recovery-'.Str::uuid7());
        config(['files.storage.local_root' => $this->root]);
    }

    protected function tearDown(): void
    {
        try {
            Filesystem::deleteDirectory($this->root);
        } finally {
            parent::tearDown();
        }
    }

    public function test_checks_platform_and_school_bytes_and_excludes_tombstones(): void
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($now): void {
            $this->storeFile(str_repeat('platform bytes', 100_000), $now->subDays(12));
            $tombstone = $this->storeFile('purge me', $now->subDays(800));
            self::assertSame(1, app(FileBytePurge::class)->purge($now)->purged);
            self::assertNotNull($tombstone->refresh()->bytes_purged_at);
            self::assertFalse(app(FilesDisk::class)->exists($tombstone->storage_key));
        });
        app(TenantContext::class)->runFor(new TenantKey('school', (string) Str::uuid7()), function (): void {
            $this->storeFile('school bytes');
        });

        self::assertSame([
            'checked' => 2,
            'ok' => 2,
            'missing_bytes' => [],
            'sha256_mismatch' => [],
            'size_mismatch' => [],
            'gc_window_valid' => true,
            'pitr_window_hours' => 168,
            'gc_retention_hours' => 240,
            'orphan_count' => 2,
        ], $this->report(0));
        self::assertSame(0, Artisan::call('files:verify-recovery'));
        self::assertStringContainsString('Orphan candidates', Artisan::output());
    }

    public function test_checks_existence_and_streams_bytes_from_the_recorded_legacy_disk(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $legacyRoot = dirname($this->root).'/legacy-'.basename($this->root);
            config(['filesystems.disks.legacy-recovery' => ['driver' => 'local', 'root' => $legacyRoot]]);
            $bytes = 'legacy bytes';
            $file = File::factory()->create([
                'school_id' => null,
                'uploaded_by' => null,
                'disk' => 'legacy-recovery',
                'storage_key' => 'versions/'.Str::uuid7(),
                'size_bytes' => strlen($bytes),
                'sha256' => hash('sha256', $bytes),
            ]);
            try {
                Storage::disk('legacy-recovery')->put($file->storage_key, $bytes);

                $report = $this->report(0);
                self::assertSame(1, $report['checked']);
                self::assertSame(1, $report['ok']);
                self::assertDirectoryDoesNotExist($this->root);
            } finally {
                Filesystem::deleteDirectory($legacyRoot);
                Storage::forgetDisk('legacy-recovery');
            }

            self::assertSame([$file->id], $this->report(1)['missing_bytes']);
            self::assertDirectoryDoesNotExist($legacyRoot);
        });
    }

    public function test_missing_bytes_are_reported_without_creating_the_root_or_mutating_metadata(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $file = $this->storeFile('missing bytes');
            $before = $file->refresh()->getRawOriginal();
            self::assertTrue(Filesystem::deleteDirectory($this->root));

            $report = $this->report(1);
            self::assertSame([$file->id], $report['missing_bytes']);
            self::assertSame([], $report['size_mismatch']);
            self::assertSame([], $report['sha256_mismatch']);
            self::assertDirectoryDoesNotExist($this->root);
            self::assertSame($before, $file->refresh()->getRawOriginal());
        });
    }

    public function test_reports_digest_and_size_independently_without_rewriting_files(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $corrupt = $this->storeFile('correct');
            $resized = $this->storeFile('correct');
            $unhashed = $this->storeFile('', withDigest: false);
            $before = $corrupt->refresh()->getRawOriginal();
            $disk = app(FilesDisk::class);
            $disk->put($corrupt->storage_key, 'corrupt');
            $disk->put($resized->storage_key, '');

            $report = $this->report(1);
            self::assertSame(3, $report['checked']);
            self::assertSame(0, $report['ok']);
            self::assertSame([], $report['missing_bytes']);
            self::assertEqualsCanonicalizing([$corrupt->id, $resized->id, $unhashed->id], $report['sha256_mismatch']);
            self::assertSame([$resized->id], $report['size_mismatch']);
            self::assertSame('corrupt', $disk->get($corrupt->storage_key));
            self::assertSame('', $disk->get($resized->storage_key));
            self::assertSame($before, $corrupt->refresh()->getRawOriginal());
        });
    }

    public function test_conditional_write_preserves_original_bytes_on_replay_and_conflict(): void
    {
        config(['files.storage.disk' => 'custom-files']);
        $writer = app(ConditionalFileWrite::class);
        $key = 'versions/object';
        $contents = "first\0version";
        $sha256 = hash('sha256', $contents);

        self::assertSame(ConditionalWriteResult::Stored, $writer->putIfAbsent($key, $contents, $sha256));
        self::assertSame(ConditionalWriteResult::AlreadyExists412, $writer->putIfAbsent('versions\\object', $contents, strtoupper($sha256)));
        self::assertSame(ConditionalWriteResult::Conflict409, $writer->putIfAbsent($key, 'second', hash('sha256', 'second')));
        self::assertSame($contents, file_get_contents($this->root.'/'.$key));
        self::assertSame(['object'], array_map(basename(...), glob($this->root.'/versions/{*,.tmp-*}', GLOB_BRACE)));
        self::assertSame('custom-files', app(FilesDisk::class)->diskName());
    }

    public function test_empty_local_root_is_rejected_before_accessing_storage(): void
    {
        config(['files.storage.local_root' => '']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FILES_STORAGE_LOCAL_ROOT must not be empty.');
        app(FilesDisk::class)->exists('versions/object');
    }

    public function test_conditional_write_rejects_a_bad_digest_before_creating_the_root(): void
    {
        try {
            app(ConditionalFileWrite::class)->putIfAbsent('versions/object', 'bytes', str_repeat('0', 64));
            self::fail('A mismatched digest was accepted.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Expected SHA-256 does not match payload bytes.', $error->getMessage());
            self::assertDirectoryDoesNotExist($this->root);
        }
    }

    public function test_conditional_write_rejects_symlinked_ancestors(): void
    {
        Filesystem::ensureDirectoryExists($this->root.'/other');
        self::assertTrue(symlink($this->root.'/other', $this->root.'/versions'));

        try {
            app(ConditionalFileWrite::class)->putIfAbsent('versions/object', 'bytes', hash('sha256', 'bytes'));
            self::fail('A symlinked directory was accepted.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('File storage key cannot traverse a symbolic link.', $error->getMessage());
            self::assertFileDoesNotExist($this->root.'/other/object');
        }
    }

    public static function invalidWindows(): array
    {
        return [
            'equal to PITR plus 48 hours' => [168, 48, 216],
            'configured margin below 48 hours' => [168, 47, 240],
            'equal to PITR plus a larger margin' => [168, 72, 240],
            'negative PITR window' => [-1, 48, 240],
        ];
    }

    #[DataProvider('invalidWindows')]
    public function test_invalid_gc_window_fails_before_queries_and_is_reported(int $pitr, int $margin, int $retention): void
    {
        config([
            'files.storage.pitr_window_hours' => $pitr,
            'files.storage.gc_safety_margin_hours' => $margin,
            'files.storage.gc_retention_hours' => $retention,
        ]);
        $now = CarbonImmutable::now('UTC');
        $file = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): File => $this->storeFile('keep bytes', $now->subDays(800)));

        // With no tenant on entry, any File query would fail with a different exception message.
        try {
            app(FileBytePurge::class)->purge($now);
            self::fail('Purge accepted an invalid recovery window.');
        } catch (LogicException $error) {
            self::assertStringContainsString('Invalid files GC recovery window', $error->getMessage());
        }

        $report = $this->report(1);
        self::assertFalse($report['gc_window_valid']);
        self::assertSame(1, $report['ok']);
        self::assertSame('keep bytes', app(FilesDisk::class)->get($file->storage_key));
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($file): void {
            self::assertNull($file->refresh()->bytes_purged_at);
        });
    }

    public function test_short_requested_retention_keeps_bytes_at_and_inside_the_gc_cutoff(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $now = CarbonImmutable::now('UTC')->startOfSecond();
            $recent = $this->storeFile('recent', $now->subHours(48));
            $boundary = $this->storeFile('boundary', $now->subHours(240));
            $old = $this->storeFile('old', $now->subHours(240)->subSecond());

            self::assertSame(0, app(FileBytePurge::class)->purge($now, days: 1)->purged);
            foreach ([$recent, $boundary] as $file) {
                self::assertNull($file->refresh()->expires_at);
                self::assertNull($file->bytes_purged_at);
                self::assertTrue(app(FilesDisk::class)->exists($file->storage_key));
            }
            self::assertTrue($old->created_at->addDay()->equalTo($old->refresh()->expires_at));
        });
    }

    public static function expiryWindows(): array
    {
        return [
            'at the expiry cutoff' => [240 * 3600, false],
            'past the expiry cutoff' => [240 * 3600 + 1, true],
        ];
    }

    #[DataProvider('expiryWindows')]
    public function test_old_file_is_purged_only_after_the_expiry_window(int $elapsedSeconds, bool $eligible): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($elapsedSeconds, $eligible): void {
            $now = CarbonImmutable::now('UTC')->startOfSecond();
            $file = $this->storeFile('old file', $now->subDays(730));
            $purge = app(FileBytePurge::class);
            $disk = app(FilesDisk::class);

            self::assertSame(0, $purge->purge($now->addSecond())->purged);
            self::assertTrue($now->equalTo($file->refresh()->expires_at));
            self::assertNull($file->bytes_purged_at);
            self::assertTrue($disk->exists($file->storage_key));

            $nextPass = $now->addSeconds($elapsedSeconds);
            self::assertSame((int) $eligible, $purge->purge($nextPass, days: 1)->purged);
            $file->refresh();
            self::assertEquals($eligible ? $nextPass : null, $file->bytes_purged_at);
            self::assertTrue($now->equalTo($file->expires_at));
            self::assertSame(! $eligible, $disk->exists($file->storage_key));
        });
    }

    private function storeFile(string $bytes, ?CarbonImmutable $createdAt = null, bool $withDigest = true): File
    {
        $disk = app(FilesDisk::class);
        $file = File::factory()->create([
            'school_id' => app(TenantContext::class)->key()->storedId(),
            'uploaded_by' => null,
            'disk' => $disk->diskName(),
            'storage_key' => 'versions/'.Str::uuid7(),
            'created_at' => $createdAt ?? CarbonImmutable::now('UTC'),
            'size_bytes' => strlen($bytes),
            'sha256' => $withDigest ? hash('sha256', $bytes) : null,
        ]);
        $disk->put($file->storage_key, $bytes);

        return $file;
    }

    private function report(int $exitCode): array
    {
        self::assertSame($exitCode, Artisan::call('files:verify-recovery', ['--json' => true]));

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }
}

<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Files\Application\Downloads\DownloadAuthorization;
use Files\Application\Downloads\DownloadDenied;
use Files\Application\Downloads\ServeReceipt;
use Files\Application\Permissions\CanonicalActor;
use Files\Application\Permissions\ObjectPermission;
use Files\Application\Uploads\AcceptBytes;
use Files\Application\Uploads\CreateUpload;
use Files\Contracts\FileBytes;
use Files\Contracts\Hold;
use Files\Domain\Models\File;
use Files\Infrastructure\Lifecycle\FileBytePurge;
use Files\Infrastructure\Vaulter\VaulterFileBytes;
use Files\Tests\Support\AllowPermission;
use Files\Tests\Support\FixedActor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Contracts\Cas\BlobPins;

final class CanonicalBytePurgeTest extends TestCase
{
    use CommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CanonicalReferenceDouble::accept();
        Storage::fake('files');
    }

    public function test_purge_releases_only_the_expired_cas_reference_and_keeps_the_tombstone(): void
    {
        $school = (string) Str::uuid7();
        $contents = 'canonical upload';
        app()->instance(CanonicalActor::class, new FixedActor);
        app()->instance(ObjectPermission::class, new AllowPermission);
        $bytes = app(FileBytes::class);
        self::assertInstanceOf(VaulterFileBytes::class, $bytes);

        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $contents, $bytes): void {
            $file = $this->upload($school, $contents);
            $other = $this->upload($school, $contents);
            $key = 'cas/'.$file->id;
            self::assertSame('files', $file->disk);
            self::assertSame($key, $file->storage_key);
            self::assertNotNull($file->vaulter_blob_id);
            self::assertSame($file->vaulter_blob_id, $other->vaulter_blob_id);
            self::assertTrue($bytes->exists($key));
            $pins = fn () => app(VaulterDatabase::class)->transaction(fn () => app(BlobPins::class)->countByOwner());
            self::assertSame(2, $pins()['files.att_file']);
            Storage::disk('files')->put($key, 'separate named disk object');

            $file->forceFill(['owner_service' => 'school', 'attachable_type' => 'note', 'attachable_id' => (string) Str::uuid7()])->save();
            $receipt = app(DownloadAuthorization::class)->authorize(
                $file, 'school', FixedActor::ACCOUNT, FixedActor::SECRET, 'downloads.authorize', 1, 'school', $school,
            );
            $serve = app(ServeReceipt::class);
            self::assertSame($contents, $serve->execute($receipt->id, 'school', FixedActor::SECRET));

            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $file->forceFill(['created_at' => $at->subDays(800)])->save();
            self::assertSame(1, app(FileBytePurge::class)->purge($at)->purged);

            self::assertFalse($bytes->exists($key));
            self::assertSame(1, $pins()['files.att_file']);
            self::assertTrue($bytes->exists($other->storage_key));
            self::assertSame($contents, $bytes->get($other->storage_key));
            self::assertSame('separate named disk object', Storage::disk('files')->get($key));
            self::assertEquals($at, $file->refresh()->bytes_purged_at);

            $untouched = Mockery::mock(FileBytes::class);
            $untouched->shouldNotReceive('delete');
            app()->instance(FileBytes::class, $untouched);
            self::assertSame(0, app(FileBytePurge::class)->purge($at)->purged);

            $this->expectException(DownloadDenied::class);
            $serve->execute($receipt->id, 'school', FixedActor::SECRET);
        });
    }

    public static function storageFailures(): array
    {
        return ['delete throws' => [true], 'object remains' => [false]];
    }

    #[DataProvider('storageFailures')]
    public function test_purge_keeps_bytes_purged_at_null_after_storage_failure(bool $deleteThrows): void
    {
        $school = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $deleteThrows): void {
            $at = CarbonImmutable::now('UTC');
            $file = $this->upload($school, 'expired bytes');
            $file->forceFill(['created_at' => $at->subDays(800)])->save();
            $failure = new RuntimeException('Storage deletion failed.');
            $bytes = Mockery::mock(FileBytes::class);
            $bytes->shouldReceive('delete')->once()->with($file->storage_key)->andReturnUsing(function () use ($file, $deleteThrows, $failure): void {
                self::assertSame(0, DB::transactionLevel());
                self::assertNotNull($file->refresh()->expires_at);
                self::assertNull($file->bytes_purged_at);
                if ($deleteThrows) {
                    throw $failure;
                }
            });
            if ($deleteThrows) {
                $bytes->shouldNotReceive('exists');
            } else {
                $bytes->shouldReceive('exists')->once()->with($file->storage_key)->andReturn(true);
            }
            app()->instance(FileBytes::class, $bytes);

            try {
                app(FileBytePurge::class)->purge($at);
                self::fail('Purge confirmed a failed deletion.');
            } catch (RuntimeException $error) {
                if ($deleteThrows) {
                    self::assertSame($failure, $error);
                } else {
                    self::assertSame('Canonical file byte store failed to delete expired attachment bytes.', $error->getMessage());
                }
            }
            self::assertNull($file->refresh()->bytes_purged_at);
        });
    }

    public function test_legal_hold_and_future_hold_until_preserve_canonical_bytes(): void
    {
        $school = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): void {
            $now = CarbonImmutable::now('UTC');
            $legal = $this->upload($school, 'held bytes');
            $timed = $this->upload($school, 'held bytes');
            foreach ([$legal, $timed] as $file) {
                $file->forceFill(['created_at' => $now->subDays(800)])->save();
            }
            $hold = app(Hold::class);
            $hold->hold(fileId: $legal->id, until: $now->addDay(), reason: 'legal_hold');
            $hold->hold(fileId: $timed->id, until: $now->addDays(10), reason: 'investigation');
            $bytes = app(FileBytes::class);

            $result = app(FileBytePurge::class)->purge($now->addDays(2));
            self::assertSame(0, $result->purged);
            self::assertSame(1, $result->skipped['legal_hold']);
            self::assertSame(1, $result->skipped['investigation']);
            foreach ([$legal, $timed] as $file) {
                self::assertTrue($bytes->exists($file->storage_key));
                self::assertSame('held bytes', $bytes->get($file->storage_key));
                self::assertNull($file->refresh()->bytes_purged_at);
            }
        });
    }

    private function upload(string $school, string $contents): File
    {
        $upload = app(CreateUpload::class)->execute('school', 'proof', 'text/plain', strlen($contents), hash('sha256', $contents), 'school', $school);

        return app(AcceptBytes::class)->execute($upload->id, $contents, 'school');
    }
}

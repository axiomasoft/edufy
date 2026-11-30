<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Files\Application\Downloads\DownloadAuthorization;
use Files\Application\Permissions\CanonicalActor;
use Files\Application\Permissions\ObjectPermission;
use Files\Application\Uploads\AcceptBytes;
use Files\Application\Uploads\CreateUpload;
use Files\Contracts\FileBytes;
use Files\Contracts\ReadableFileBytes;
use Files\Domain\Models\DownloadReceipt;
use Files\Domain\Models\File;
use Files\Infrastructure\Lifecycle\FileBytePurge;
use Files\Infrastructure\Vaulter\VaulterFileBytes;
use Files\Tests\Support\AllowPermission;
use Files\Tests\Support\FixedActor;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DownloadStreamingTest extends ServiceTestCase
{
    private const string SCHOOL = '01920000-0000-7000-8000-0000000000a1';

    private const string SCHOOL_TOKEN = 'files-download-school-test-secret';

    private const string FOREIGN_TOKEN = 'files-download-foreign-test-secret';

    private const string UPLOAD_ONLY_TOKEN = 'files-upload-only-test-secret-32';

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh')->assertSuccessful();
        Storage::fake('files');
        config()->set('files.storage.local_root', storage_path('app/files'));
        CanonicalReferenceDouble::accept();
        config()->set('files.wire.credentials', [
            ['caller' => 'school', 'sha256' => hash('sha256', self::SCHOOL_TOKEN), 'operations' => ['files.downloads.authorize']],
            ['caller' => 'student', 'sha256' => hash('sha256', self::FOREIGN_TOKEN), 'operations' => ['files.downloads.authorize']],
            ['caller' => 'admin', 'sha256' => hash('sha256', self::UPLOAD_ONLY_TOKEN), 'operations' => ['files.uploads.create']],
        ]);
        $this->app->instance(CanonicalActor::class, new FixedActor);
        $this->app->instance(ObjectPermission::class, new AllowPermission);
    }

    public function test_max_size_download_streams_once_and_matches_the_upload_with_bounded_memory(): void
    {
        config()->set('files.storage.accel_redirect', false);
        $size = CreateUpload::MAX_BYTES;
        $bytes = str_repeat("\0stream\xFF", intdiv($size, 8));
        $expectedHash = hash('sha256', $bytes);
        $receipt = $this->uploadAndAuthorize($bytes);
        unset($bytes);

        $key = 'cas/'.$receipt->file_version_id;
        $disk = app(FileBytes::class);
        self::assertInstanceOf(VaulterFileBytes::class, $disk);
        self::assertSame($disk, app(ReadableFileBytes::class));
        $spy = Mockery::mock(ReadableFileBytes::class);
        $spy->shouldReceive('exists')->once()->with($key)->andReturnUsing($disk->exists(...));
        $spy->shouldNotReceive('localAccelPath');
        $input = null;
        $spy->shouldReceive('readStream')->once()->with($key)->andReturnUsing(function (string $key) use ($disk, &$input) {
            return $input = $disk->readStream($key);
        });
        $spy->shouldNotReceive('get')->andThrow(AssertionFailedError::class, 'A streamed download must never use get().');
        $this->app->instance(FileBytes::class, $spy);
        self::assertSame($spy, app(ReadableFileBytes::class));

        $hash = hash_init('sha256');
        $received = 0;
        memory_reset_peak_usage();
        $baseline = memory_get_usage();
        $response = $this->download($receipt);
        $this->assertDownloadHeaders($response, $size);
        $response->assertHeaderMissing('X-Accel-Redirect');
        self::assertInstanceOf(StreamedResponse::class, $response->baseResponse);
        // Preparing the verified stream decrypts bounded segments of the 32 MiB upload.
        self::assertLessThan($size, memory_get_peak_usage() - $baseline);

        // Hash chunks as PHP emits them. Capturing the whole response would distort the memory measurement.
        memory_reset_peak_usage();
        $baseline = memory_get_usage();
        ob_start(static function (string $chunk) use ($hash, &$received): string {
            hash_update($hash, $chunk);
            $received += strlen($chunk);

            return '';
        }, 8192);
        try {
            $response->baseResponse->sendContent();
        } finally {
            ob_end_flush();
        }
        $peakGrowth = memory_get_peak_usage() - $baseline;

        self::assertFalse(is_resource($input), 'The input stream must close after sending the response.');
        self::assertSame($size, $received);
        self::assertSame($expectedHash, hash_final($hash));
        self::assertLessThan(4 * 1024 * 1024, $peakGrowth);
    }

    public function test_reading_the_response_body_keeps_the_http_stream_intact(): void
    {
        config()->set('files.storage.accel_redirect', false);
        $bytes = "\0download\xFF";
        $receipt = $this->uploadAndAuthorize($bytes);

        $response = $this->download($receipt);
        $this->assertDownloadHeaders($response, strlen($bytes));
        $response->assertContent($bytes)->assertStreamedContent($bytes);
    }

    public function test_legacy_local_delivery_redirects_to_the_internal_location_without_reading_bytes(): void
    {
        config()->set('files.storage.accel_redirect', true);
        config()->set('files.storage.accel_root', storage_path('app/files'));
        $key = 'versions/'.Str::uuid7();
        $receipt = $this->authorizeLegacyFile($key, 'accel');
        $disk = app(ReadableFileBytes::class);
        $bytes = Mockery::mock(ReadableFileBytes::class);
        $bytes->shouldReceive('exists')->once()->with($key)->andReturnUsing($disk->exists(...));
        $bytes->shouldReceive('localAccelPath')->once()->with($key)->andReturnUsing($disk->localAccelPath(...));
        $bytes->shouldNotReceive('readStream', 'get');
        $this->app->instance(FileBytes::class, $bytes);

        $response = $this->download($receipt);
        $this->assertDownloadHeaders($response, 5);
        $response->assertHeader('X-Accel-Redirect', '/_internal_files/'.$key)->assertContent('');
    }

    public function test_redirect_encodes_each_database_key_segment_and_ignores_request_paths(): void
    {
        config()->set('files.storage.accel_redirect', true);
        config()->set('files.storage.accel_root', storage_path('app/files'));
        config()->set('files.storage.accel_prefix', '/_internal_files/');
        $key = 'versions/sub folder/пример #%?.png';
        $receipt = $this->authorizeLegacyFile($key, 'accel');

        $response = $this->download($receipt, pathQuery: '?storage_key=client.png&path=client.png');
        $this->assertDownloadHeaders($response, 5);
        $response->assertHeader('X-Accel-Redirect', '/_internal_files/versions/sub%20folder/%D0%BF%D1%80%D0%B8%D0%BC%D0%B5%D1%80%20%23%25%3F.png');
    }

    public function test_local_bytes_stream_when_the_disk_is_outside_the_nginx_alias(): void
    {
        config()->set('files.storage.accel_redirect', true);
        config()->set('files.storage.accel_root', storage_path('app'));
        $receipt = $this->authorizeLegacyFile('versions/'.Str::uuid7(), 'local bytes');

        $response = $this->download($receipt);
        $this->assertDownloadHeaders($response, 11);
        $response->assertHeaderMissing('X-Accel-Redirect')->assertStreamedContent('local bytes');
    }

    public function test_denies_invalid_credentials_and_receipts_before_redirecting_or_streaming(): void
    {
        config()->set('files.storage.accel_redirect', true);
        $receipt = $this->uploadAndAuthorize('accel');
        $key = 'cas/'.$receipt->file_version_id;
        $disk = app(ReadableFileBytes::class);
        $bytes = Mockery::mock(ReadableFileBytes::class);
        $bytes->shouldReceive('exists')->once()->with($key)->andReturnUsing($disk->exists(...));
        $bytes->shouldNotReceive('localAccelPath', 'readStream', 'get');
        $this->app->instance(FileBytes::class, $bytes);

        $this->assertDenied($this->download($receipt, 'invalid'), 401);
        $this->assertDenied($this->download($receipt, self::UPLOAD_ONLY_TOKEN), 403);
        $this->assertDenied($this->download($receipt, self::FOREIGN_TOKEN), 403);
        $this->assertDenied($this->download($receipt, actor: 'another-actor'), 403);

        $receipt->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->assertDenied($this->download($receipt), 403);
        $receipt->forceFill(['expires_at' => now()->addMinute()])->save();

        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), fn () => $disk->delete($key));
        $this->assertDenied($this->download($receipt), 403);
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($receipt, $disk): void {
            File::query()->whereKey($receipt->file_version_id)->update(['created_at' => now()->subYears(3)]);
            $purge = app()->makeWith(FileBytePurge::class, ['bytes' => $disk]);
            self::assertSame(1, $purge->purge(CarbonImmutable::now('UTC'))->purged);
        });
        $this->assertDenied($this->download($receipt), 403);
    }

    public function test_cas_bytes_stream_even_when_the_local_accel_root_matches(): void
    {
        config()->set('files.storage.accel_redirect', true);
        $root = Storage::disk('files')->path('');
        config()->set('files.storage.local_root', $root);
        config()->set('files.storage.accel_root', $root);
        $receipt = $this->uploadAndAuthorize('cas bytes');

        $response = $this->download($receipt);
        $this->assertDownloadHeaders($response, 9);
        $response->assertHeaderMissing('X-Accel-Redirect')->assertStreamedContent('cas bytes');
    }

    public function test_remote_legacy_bytes_stream_even_with_accel_enabled(): void
    {
        config()->set('files.storage.accel_redirect', true);
        $key = 'versions/'.Str::uuid7();
        $receipt = $this->authorizeLegacyFile($key, 'remote bytes');
        $disk = app(ReadableFileBytes::class);
        $remote = Mockery::mock(ReadableFileBytes::class);
        $remote->shouldReceive('exists')->once()->with($key)->andReturnTrue();
        $remote->shouldReceive('localAccelPath')->once()->with($key)->andReturnNull();
        $remote->shouldReceive('readStream')->once()->with($key)->andReturnUsing($disk->readStream(...));
        $remote->shouldNotReceive('get');
        $this->app->instance(FileBytes::class, $remote);

        $response = $this->download($receipt);
        $this->assertDownloadHeaders($response, 12);
        $response->assertHeaderMissing('X-Accel-Redirect')->assertStreamedContent('remote bytes');
    }

    private function authorizeLegacyFile(string $key, string $contents): DownloadReceipt
    {
        app(FileBytes::class)->put($key, $contents);
        $file = app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), fn () => File::factory()->create([
            'school_id' => self::SCHOOL,
            'uploaded_by' => null,
            'disk' => 'files',
            'storage_key' => $key,
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'version_number' => 1,
        ]));

        return $this->authorize($file);
    }

    private function uploadAndAuthorize(string $bytes): DownloadReceipt
    {
        $upload = app(CreateUpload::class)->execute('school', 'proof', 'image/png', strlen($bytes), hash('sha256', $bytes), 'school', self::SCHOOL);

        return $this->authorize(app(AcceptBytes::class)->execute($upload->id, $bytes, 'school'));
    }

    private function authorize(File $file): DownloadReceipt
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($file): DownloadReceipt {
            $file->forceFill(['owner_service' => 'school', 'attachable_type' => 'note', 'attachable_id' => (string) Str::uuid7()])->save();

            return app(DownloadAuthorization::class)->authorize(
                $file, 'school', FixedActor::ACCOUNT, FixedActor::SECRET, 'downloads.authorize', 1, 'school', self::SCHOOL,
            );
        });
    }

    private function download(DownloadReceipt $receipt, string $token = self::SCHOOL_TOKEN, string $actor = FixedActor::SECRET, string $pathQuery = ''): TestResponse
    {
        return $this->get('/internal/v1/downloads/'.$receipt->id.$pathQuery, [
            'Authorization' => 'Bearer '.$token,
            'X-Actor-Credential' => $actor,
        ]);
    }

    private function assertDownloadHeaders(TestResponse $response, int $size): void
    {
        $response->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('Content-Length', (string) $size)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Accel-Buffering', 'no');
    }

    private function assertDenied(TestResponse $response, int $status): void
    {
        $response->assertStatus($status)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeaderMissing('X-Accel-Redirect');
    }
}

<?php

declare(strict_types=1);

namespace Files\Tests\Unit;

use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Files\Contracts\ExactVersion\ExactVersionBindingPort;
use Files\Contracts\FileBytes;
use Files\Infrastructure\Unavailable\Domain\UnavailableExactVersionBinding;
use Files\Infrastructure\Vaulter\VaulterFileBytes;
use Files\Infrastructure\Vaulter\VaulterFileCustody;
use Files\Infrastructure\Vaulter\VaulterQueueHandler;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue as QueueFacade;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tenant\Laravel\Queue\QueueRegistry;
use Vaulter\Drive\Content\ScanWorkReconciler;
use Vaulter\Drive\Jobs\PurgeDriveJob;
use Vaulter\Drive\Jobs\Uploads\ScanFileRevision;
use Vaulter\Drive\Models\Content\ScanObligation;
use Vaulter\Media\Content\ImmutableContentIdentity;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\ValueObjects\Operations\ScopeRef;
use Vaulter\VaulterServiceProvider;

final class VaulterFileCustodyTest extends ServiceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('files');
    }

    public function test_stages_real_vaulter_bytes_and_returns_a_repeatable_identity(): void
    {
        $bytes = "immutable\0file bytes\n";
        $sha256 = hash('sha256', $bytes);
        $scope = new ScopeRef(kind: 'tenant', id: 'school/42');
        $blobScope = BlobScope::tenant($scope->id);
        $key = $this->key($scope->id, $sha256);
        $custody = app(VaulterFileCustody::class);

        $identity = $custody->stageAndVerifyBytes($bytes, $sha256, $scope->id, $key);
        self::assertInstanceOf(ImmutableContentIdentity::class, $identity);
        self::assertSame($scope->kind.':'.$scope->id, $blobScope->key());
        self::assertSame($scope->id, $blobScope->tenantId());
        self::assertSame($blobScope->key(), $identity->scopeKey);
        self::assertSame($key, $identity->storageKey);
        self::assertSame('files', $identity->disk);
        self::assertSame($sha256, $identity->sha256);
        self::assertSame($sha256, $identity->blobId);
        self::assertSame(strlen($bytes), $identity->size);
        self::assertNull($identity->storageVersion);
        self::assertSame($bytes, Storage::disk('files')->get($key));
        $expected = new ImmutableContentIdentity($sha256, $blobScope->key(), 'files', $key, null, $sha256, strlen($bytes));
        self::assertSame($expected->fingerprint(), $identity->fingerprint());
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $identity->fingerprint());
        self::assertSame($identity->fingerprint(), $custody->stageAndVerifyBytes($bytes, $sha256, $scope->id, $key)->fingerprint());

        $otherKey = $this->key('school/43', $sha256);
        $other = $custody->stageAndVerifyBytes($bytes, $sha256, 'school/43', $otherKey);
        self::assertNotSame($key, $other->storageKey);
        self::assertNotSame($identity->fingerprint(), $other->fingerprint());
        self::assertCount(2, Storage::disk('files')->allFiles());
    }

    public function test_rejects_mismatched_sha256_without_promoting_bytes(): void
    {
        $sha256 = hash('sha256', 'expected bytes');
        try {
            app(VaulterFileCustody::class)->stageAndVerifyBytes('different bytes', $sha256, '42', $this->key('42', $sha256));
            self::fail('A mismatched digest was accepted.');
        } catch (DomainException $error) {
            self::assertStringContainsString('Staged file bytes', $error->getMessage());
        }
        self::assertSame([], Storage::disk('files')->allFiles());
    }

    public function test_refuses_io_inside_a_sql_transaction(): void
    {
        $connections = DB::getConnections();
        DB::shouldReceive('getConnections')->andReturn($connections);
        DB::shouldReceive('transactionLevel')->once()->andReturn(1);
        try {
            $sha256 = hash('sha256', 'bytes');
            app(VaulterFileCustody::class)->stageAndVerifyBytes('bytes', $sha256, '42', $this->key('42', $sha256));
            self::fail('File IO ran inside a SQL transaction.');
        } catch (DomainException $error) {
            self::assertStringContainsString('outside a SQL transaction', $error->getMessage());
        }
        self::assertSame([], Storage::disk('files')->allFiles());
    }

    public function test_rejects_a_key_for_another_tenant_without_writing_bytes(): void
    {
        $sha256 = hash('sha256', 'bytes');
        try {
            app(VaulterFileCustody::class)->stageAndVerifyBytes('bytes', $sha256, '42', $this->key('43', $sha256));
            self::fail('A key outside the tenant CAS scope was accepted.');
        } catch (DomainException $error) {
            self::assertStringContainsString('canonical tenant CAS key', $error->getMessage());
        }
        self::assertSame([], Storage::disk('files')->allFiles());
    }

    public function test_refuses_to_issue_an_identity_for_a_corrupt_existing_object(): void
    {
        $sha256 = hash('sha256', 'bytes');
        $key = $this->key('42', $sha256);
        Storage::disk('files')->put($key, 'corrupt');
        try {
            app(VaulterFileCustody::class)->stageAndVerifyBytes('bytes', $sha256, '42', $key);
            self::fail('An existing corrupt object was trusted.');
        } catch (DomainException $error) {
            self::assertStringContainsString('Stored file bytes', $error->getMessage());
        }
        self::assertSame('corrupt', Storage::disk('files')->get($key));
    }

    public function test_accepts_empty_content(): void
    {
        $sha256 = hash('sha256', '');
        $identity = app(VaulterFileCustody::class)->stageAndVerifyBytes('', $sha256, '42', $this->key('42', $sha256));
        self::assertSame(0, $identity->size);
        self::assertSame('', Storage::disk('files')->get($identity->storageKey));
    }

    #[DataProvider('invalidDigests')]
    public function test_rejects_noncanonical_digests(string $sha256): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Expected SHA-256');
        app(VaulterFileCustody::class)->stageAndVerifyBytes('bytes', $sha256, '42', 'unused');
    }

    public static function invalidDigests(): array
    {
        return [[''], [str_repeat('A', 64)], [str_repeat('a', 63)], [str_repeat('a', 64)."\n"]];
    }

    public function test_registration_wires_files_custody_and_loads_vaulter_providers(): void
    {
        self::assertSame(app(VaulterFileCustody::class), app(VaulterFileCustody::class));
        self::assertInstanceOf(VaulterFileBytes::class, app(FileBytes::class));
        self::assertInstanceOf(UnavailableExactVersionBinding::class, app(ExactVersionBindingPort::class));
        self::assertNotNull(app()->getProvider(VaulterServiceProvider::class));
        self::assertNotNull(app()->getProvider(VaulterMediaServiceProvider::class));

        $tenantId = '01920000-0000-7000-8000-0000000000a1';
        $driveId = '01920000-0000-7000-8000-0000000000a2';
        /** @var Queue $queue */
        $queue = app('queue')->connection('database');
        $payload = new \ReflectionMethod(Queue::class, 'createPayload');
        $centralJobs = app(QueueRegistry::class)->centralJobs;
        app(TenantContext::class)->runFor(new TenantKey('school', $tenantId), function () use ($queue, $payload, $centralJobs, $tenantId, $driveId): void {
            $jobs = [new ScanFileRevision('01920000-0000-7000-8000-0000000000a3', 1, $driveId, $tenantId), new PurgeDriveJob($driveId, $tenantId)];
            foreach ($jobs as $job) {
                $data = json_decode($payload->invoke($queue, $job, 'default'), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame(VaulterQueueHandler::class.'@call', $data['job']);
                self::assertContains($data['job'], $centralJobs);
                self::assertSame($job::class, $data['data']['commandName']);
                self::assertSame('school', $data['data']['tenant_type']);
            }
        });
        $unrelated = json_decode($payload->invoke($queue, static fn () => null, 'default'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(CallQueuedHandler::class.'@call', $unrelated['job']);
        self::assertNotContains($unrelated['job'], $centralJobs);
    }

    public function test_scan_work_is_published_to_the_files_queue(): void
    {
        QueueFacade::fake();
        $work = (new ScanObligation)->forceFill([
            'id' => '01920000-0000-7000-8000-0000000000a3',
            'drive_id' => '01920000-0000-7000-8000-0000000000a2',
            'tenant_id' => '01920000-0000-7000-8000-0000000000a1',
            'generation' => 1,
        ]);

        self::assertTrue(app(ScanWorkReconciler::class)->publish($work));
        QueueFacade::assertPushedOn('files', ScanFileRevision::class);
    }

    private function key(string $scopeId, string $sha256): string
    {
        return app(ContentStore::class)->keyFor(BlobScope::tenant($scopeId), $sha256);
    }
}

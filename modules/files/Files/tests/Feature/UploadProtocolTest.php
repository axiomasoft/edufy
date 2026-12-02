<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Files\Application\Downloads\RevokeReceipt;
use Files\Application\Permissions\CanonicalActor;
use Files\Application\Permissions\ObjectPermission;
use Files\Application\Prepare\PrepareAttachments;
use Files\Application\Uploads\AcceptBytes;
use Files\Application\Uploads\CreateUpload;
use Files\Application\Uploads\UploadRejected;
use Files\Contracts\ConditionalFileWrite;
use Files\Contracts\ConditionalWriteResult;
use Files\Contracts\FileVisibility;
use Files\Domain\Models\DownloadReceipt;
use Files\Domain\Models\File;
use Files\Domain\Models\PreparedAttachment;
use Files\Domain\Models\PreparedAttachmentFile;
use Files\Domain\Models\UploadIntent;
use Files\Infrastructure\Clients\HttpObjectPermission;
use Files\Infrastructure\Lifecycle\FileBytePurge;
use Files\Infrastructure\Storage\FilesDisk;
use Files\Tests\Support\AllowPermission;
use Files\Tests\Support\FixedActor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

const FILES_SCHOOL = '01920000-0000-7000-8000-0000000000a1';
const FILES_BEARER = 'files-school-bearer-secret-32b!!';

// Byte storage and actor/owner IO must run outside a business transaction, just as at the HTTP boundary.
uses(ServiceTestCase::class);

function filesBoot(): AllowPermission
{
    config()->set('files.wire.credentials', [[
        'caller' => 'school',
        'sha256' => hash('sha256', FILES_BEARER),
        'operations' => [
            'files.uploads.create', 'files.attachments.prepare', 'files.downloads.authorize',
            'files.attach_file.attach', 'files.replace_attachments.replace', 'files.archive_attachments.archive',
            'files.archive_attachments.archive_file_if_archived', 'files.archive_attachments.release_expired',
            'files.has_attachment.has_attachment',
        ],
        'testing' => true,
    ]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    $permission = new AllowPermission;
    app()->instance(ObjectPermission::class, $permission);
    app()->instance(CanonicalActor::class, new FixedActor);

    return $permission;
}

/** @param array<string, mixed> $payload */
function filesEnvelope(string $purpose, array $payload, ?int $expected = null): array
{
    return [
        'operation_id' => (string) Str::uuid7(),
        'correlation_id' => (string) Str::uuid7(),
        'causation_id' => null,
        'actor_credential' => FixedActor::SECRET,
        'scope' => ['type' => 'school', 'owner' => 'files', 'id' => FILES_SCHOOL, 'purpose' => $purpose],
        'reason' => null,
        'payload' => $payload,
        'expected_revision' => $expected,
    ];
}

/** PostgreSQL jsonb reorders object members. Preserve strict value types and list order when comparing wire JSON. */
function filesCanonicalResponse(array $value): array
{
    if (! array_is_list($value)) {
        ksort($value);
    }

    return array_map(fn (mixed $item): mixed => is_array($item) ? filesCanonicalResponse($item) : $item, $value);
}

beforeEach(function (): void {
    $this->artisan('migrate:fresh')->assertSuccessful();
    // Same explicit canonical double formerly installed by the RefreshDatabase setup hook in this local suite.
    // ContingentExportRuntimeTest separately proves real Identity and Files runtime LOGINs.
    CanonicalReferenceDouble::accept();
    $this->permission = filesBoot();
});

it('installs without the retired scanner schema or endpoint', function (): void {
    expect(Schema::hasColumn('att_files', 'scan_status'))->toBeFalse()
        ->and(Schema::hasColumn('att_files', 'scan_revision'))->toBeFalse()
        ->and(Schema::hasTable('att_scan_verdicts'))->toBeFalse()
        ->and(Schema::hasColumn('att_prepared_attachment_files', 'expected_scan_revision'))->toBeFalse()
        ->and(Schema::hasColumn('att_bindings', 'scan_revision'))->toBeFalse()
        ->and(Schema::hasColumn('att_download_receipts', 'scan_revision'))->toBeFalse();
    $this->withToken(FILES_BEARER)->postJson('/internal/v1/scans/status', [])->assertNotFound();
});

it('retains MIME length, size and hash validation before accepting any upload', function (array $invalid): void {
    $payload = array_replace(['purpose' => 'document', 'content_type' => 'application/pdf', 'size_bytes' => 4, 'sha256' => hash('sha256', 'file')], $invalid);
    $this->withToken(FILES_BEARER)->postJson('/internal/v1/uploads/create', filesEnvelope('uploads.create', $payload))->assertStatus(422);
    expect(UploadIntent::query()->count())->toBe(0);
    app(TenantContext::class)->runFor(new TenantKey('school', FILES_SCHOOL), fn () => expect(File::query()->count())->toBe(0));
})->with([
    'MIME column bound' => [['content_type' => str_repeat('a', 101)]],
    'negative size' => [['size_bytes' => -1]],
    'size ceiling' => [['size_bytes' => CreateUpload::MAX_BYTES + 1]],
    'invalid hash' => [['sha256' => 'invalid']],
]);

it('retains a stable export upload receipt across new kernels and protects pending and used rollback custody', function (): void {
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_10_17_000100_preserve_export_upload_custody.php';
    $migration->down();
    $migration->up();
    $receiptMigration = require dirname(__DIR__, 2).'/database/migrations/2026_10_17_000200_scope_upload_operation_receipts.php';
    $receiptMigration->down();
    $receiptMigration->up();
    $operation = (string) Str::uuid7();
    $args = ['government', 'government.contingent_export', 'text/csv', 4, hash('sha256', 'abcd'), 'school', FILES_SCHOOL, $operation];
    $a = app(CreateUpload::class)->execute(...$args);
    app()->forgetInstance(WireKernel::class);
    $b = app(CreateUpload::class)->execute(...$args);
    expect(Str::isUuid($a->id))->toBeTrue()->and($a->id)->not->toBe($operation)
        ->and($b->id)->toBe($a->id)->and($b->expires_at->toIso8601String())->toBe($a->expires_at->toIso8601String());
    $changed = $args;
    $changed[4] = hash('sha256', 'abce');
    try {
        app(CreateUpload::class)->execute(...$changed);
        test()->fail('Operation ID accepted a changed body.');
    } catch (UploadRejected $error) {
        expect($error->reason)->toBe('idempotency_conflict');
    }
    foreach (['pending', 'used'] as $state) {
        if ($state === 'used') {
            app(AcceptBytes::class)->execute($a->id, 'abcd', 'government');
        }
        try {
            $receiptMigration->down();
            test()->fail('Receipt downgrade discarded '.$state.' custody.');
        } catch (QueryException $error) {
            expect($error->getMessage())->toContain('custody');
        }
        try {
            $migration->down();
            test()->fail('Downgrade discarded '.$state.' export custody.');
        } catch (QueryException $error) {
            expect($error->getMessage())->toContain('custody');
        }
    }
    expect(fn () => UploadIntent::query()->whereKey($a->id)->delete())->toThrow(QueryException::class);
    expect(app(FilesDisk::class)->get('versions/'.$a->id))->toBe('abcd');
});

it('preserves pre-namespace receipts without adopting another callers raw operation UUID', function (): void {
    $operation = (string) Str::uuid7();
    // Exact row shape issued by CreateUpload before the caller namespace repair.
    $legacy = new UploadIntent;
    $legacy->forceFill([
        'id' => $operation, 'caller_service' => 'government', 'purpose' => 'government.contingent_export',
        'content_type' => 'text/plain', 'size_bytes' => 4, 'sha256' => hash('sha256', 'govt'),
        'scope_type' => 'school', 'scope_id' => FILES_SCHOOL, 'expires_at' => now()->addMinutes(15),
    ])->save();
    $args = ['government', 'government.contingent_export', 'text/plain', 4, hash('sha256', 'govt'), 'school', FILES_SCHOOL, $operation];
    $same = app(CreateUpload::class)->execute(...$args);
    expect($same->id)->toBe($legacy->id)->and($same->expires_at->toIso8601String())->toBe($legacy->expires_at->toIso8601String());
    $school = app(CreateUpload::class)->execute('school', 'document', 'text/plain', 4, hash('sha256', 'schl'), 'school', FILES_SCHOOL, $operation);
    expect($school->id)->not->toBe($legacy->id)->and($school->caller_service)->toBe('school');
    $changed = $args;
    $changed[4] = hash('sha256', 'oops');
    try {
        app(CreateUpload::class)->execute(...$changed);
        test()->fail('Legacy receipt accepted a changed body.');
    } catch (UploadRejected $error) {
        expect($error->reason)->toBe('idempotency_conflict');
    }
    $another = app(CreateUpload::class)->execute('school', 'document', 'text/plain', 4, hash('sha256', 'schl'), 'school', FILES_SCHOOL, $school->id);
    expect($another->id)->not->toBe($school->id)->and(UploadIntent::query()->count())->toBe(3);
});

it('does storage IO outside SQL transactions and refuses an ambient transaction before storage', function (): void {
    $disk = new class implements ConditionalFileWrite
    {
        public array $levels = [];

        public function putIfAbsent(string $key, string $bytes, string $expectedSha256): ConditionalWriteResult
        {
            $this->levels[] = DB::transactionLevel();

            return app(FilesDisk::class)->putIfAbsent($key, $bytes, $expectedSha256);
        }
    };
    app()->instance(ConditionalFileWrite::class, $disk);
    $upload = app(CreateUpload::class)->execute('school', 'proof', 'text/plain', 4, hash('sha256', 'abcd'), 'school', FILES_SCHOOL);
    expect(fn () => DB::transaction(fn () => app(AcceptBytes::class)->execute($upload->id, 'abcd', 'school')))->toThrow(LogicException::class);
    expect($disk->levels)->toBe([]);
    app(AcceptBytes::class)->execute($upload->id, 'abcd', 'school');
    expect($disk->levels)->toBe([0]);
    expect(fn () => app(AcceptBytes::class)->execute($upload->id, 'abce', 'school'))->toThrow(UploadRejected::class);
    expect(app(FilesDisk::class)->get('versions/'.$upload->id))->toBe('abcd');
});

it('recovers bytes published before SQL commit and preserves a conflicting object', function (string $published, bool $matches): void {
    $upload = app(CreateUpload::class)->execute('school', 'proof', 'text/plain', 4, hash('sha256', 'abcd'), 'school', FILES_SCHOOL);
    $key = 'versions/'.$upload->id;
    $disk = app(FilesDisk::class);
    $disk->put($key, $published);
    $response = $this->call('POST', '/internal/v1/uploads/'.$upload->id.'/bytes', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.FILES_BEARER,
        'CONTENT_TYPE' => 'application/octet-stream',
    ], 'abcd');

    $response->assertStatus($matches ? 204 : 409);
    expect($disk->get($key))->toBe($published)
        ->and(app(TenantContext::class)->runFor(new TenantKey('school', FILES_SCHOOL),
            fn () => File::query()->whereKey($upload->id)->exists()))->toBe($matches);
})->with([['abcd', true], ['other bytes', false]]);

it('keeps no version when declared bytes do not match and rejects a second different write', function (): void {
    $bytes = 'abcd';
    $hash = hash('sha256', $bytes);
    $created = $this->withToken(FILES_BEARER)->postJson('/internal/v1/uploads/create', filesEnvelope('uploads.create', [
        'purpose' => 'proof',
        'content_type' => 'application/pdf',
        'size_bytes' => strlen($bytes),
        'sha256' => $hash,
    ]));
    $created->assertOk();
    $uploadId = $created->json('data.result.upload_id');
    expect($uploadId)->toBeString()
        ->and(app(TenantContext::class)->runFor(new TenantKey('school', FILES_SCHOOL), fn () => File::query()->find($uploadId)))->toBeNull()
        ->and(UploadIntent::query()->find($uploadId))->not->toBeNull();

    $mismatch = $this->call('POST', '/internal/v1/uploads/'.$uploadId.'/bytes', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.FILES_BEARER,
        'CONTENT_TYPE' => 'application/octet-stream',
    ], 'abce');
    expect($mismatch->getStatusCode())->toBe(422)
        ->and(app(TenantContext::class)->runFor(new TenantKey('school', FILES_SCHOOL), fn () => File::query()->find($uploadId)))->toBeNull()
        ->and(app(FilesDisk::class)->exists('versions/'.$uploadId))->toBeFalse();

    $ok = $this->call('POST', '/internal/v1/uploads/'.$uploadId.'/bytes', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.FILES_BEARER,
        'CONTENT_TYPE' => 'application/octet-stream',
    ], $bytes);
    expect($ok->getStatusCode())->toBe(204);
    $file = app(TenantContext::class)->runFor(new TenantKey('school', FILES_SCHOOL), fn () => File::query()->find($uploadId));
    expect($file)->not->toBeNull()
        ->and($file->id)->toBe($uploadId)
        ->and($file->sha256)->toBe($hash)
        ->and((int) $file->version_number)->toBe(1)
        ->and(app(FilesDisk::class)->get('versions/'.$uploadId))->toBe($bytes);

    $again = $this->call('POST', '/internal/v1/uploads/'.$uploadId.'/bytes', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.FILES_BEARER,
        'CONTENT_TYPE' => 'application/octet-stream',
    ], 'zzzz');
    expect($again->getStatusCode())->toBe(409)
        ->and(app(FilesDisk::class)->get('versions/'.$uploadId))->toBe($bytes)
        ->and(app(TenantContext::class)->runFor(new TenantKey('school', FILES_SCHOOL), fn () => File::query()->find($uploadId)?->sha256))->toBe($hash);

    $same = $this->call('POST', '/internal/v1/uploads/'.$uploadId.'/bytes', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.FILES_BEARER,
        'CONTENT_TYPE' => 'application/octet-stream',
    ], $bytes);
    expect($same->getStatusCode())->toBe(204)
        ->and(app(TenantContext::class)->runFor(new TenantKey('school', FILES_SCHOOL), fn () => File::query()->whereKey($uploadId)->count()))->toBe(1);
});

it('blocks unbound and expired bytes and does not let public visibility skip permission', function (): void {
    $uploadId = uploadBytes($this, 'file');
    expect(authorize($this, $uploadId)->json('data.result'))->toBeNull();
    $this->withToken(FILES_BEARER)->postJson('/internal/v1/attach-file/attach', filesEnvelope('attach_file.attach', [
        'file_id' => $uploadId, 'attachable_type' => 'note', 'attachable_id' => (string) Str::uuid7(),
    ]))->assertOk();
    expect(authorize($this, $uploadId)->json('data.result'))->toBeArray();
    $this->permission->allow = false;
    app(TenantContext::class)->runFor(new TenantKey('school', FILES_SCHOOL), function () use ($uploadId): void {
        File::query()->findOrFail($uploadId)->forceFill(['visibility' => FileVisibility::Public])->save();
    });
    expect(authorize($this, $uploadId)->json('data.result'))->toBeNull();
    $this->permission->allow = true;
    config()->set('filesystems.disks.files', ['driver' => 'local', 'root' => storage_path('app/files'), 'throw' => true]);
    app(TenantContext::class)->runFor(new TenantKey('school', FILES_SCHOOL), function () use ($uploadId): void {
        File::query()->whereKey($uploadId)->update(['created_at' => now()->subYears(3)]);
        app(FileBytePurge::class)->purge(CarbonImmutable::now()->subSecond());
    });
    expect(authorize($this, $uploadId)->json('data.result'))->toBeNull();
});

it('authorizes an accepted file, hides a foreign school, and denies a stale revision, revoked permission, and revoked receipt', function (): void {
    $uploadId = uploadBytes($this, 'clean');
    $object = '01920000-0000-7000-8000-0000000000b1';
    $attached = $this->withToken(FILES_BEARER)->postJson('/internal/v1/attach-file/attach', filesEnvelope('attach_file.attach', [
        'file_id' => $uploadId,
        'attachable_type' => 'note',
        'attachable_id' => $object,
    ]));
    $attached->assertOk();
    expect($attached->json('data.result.storage_key'))->toBe($uploadId)
        ->and($attached->json('data.result.storage_key'))->not->toContain('/');

    $ok = authorize($this, $uploadId);
    $ok->assertOk();
    $receipt = $ok->json('data.result.storage_key');
    expect($receipt)->toBeString()->and($receipt)->not->toContain('versions')
        ->and($ok->json('data.result.visibility'))->toBe('private');
    $ok->assertJsonMissingPath('data.result.scan_status');

    $bytes = $this->call('GET', '/internal/v1/downloads/'.$receipt, [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.FILES_BEARER,
        'HTTP_X_ACTOR_CREDENTIAL' => FixedActor::SECRET,
    ]);
    expect($bytes->getStatusCode())->toBe(200)->and($bytes->getContent())->toBe('clean');

    $stale = authorize($this, $uploadId, 0);
    expect($stale->getStatusCode())->toBe(409)->and($stale->json('code'))->toBe('stale_revision');

    $this->permission->allow = false;
    expect(authorize($this, $uploadId)->json('data.result'))->toBeNull();
    $revokedBytes = $this->call('GET', '/internal/v1/downloads/'.$receipt, [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.FILES_BEARER,
        'HTTP_X_ACTOR_CREDENTIAL' => FixedActor::SECRET,
    ]);
    expect($revokedBytes->getStatusCode())->toBe(403);

    $this->permission->allow = true;
    DownloadReceipt::query()->whereKey($receipt)->update(['expires_at' => now()->subMinute()]);
    $expired = $this->call('GET', '/internal/v1/downloads/'.$receipt, [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.FILES_BEARER,
        'HTTP_X_ACTOR_CREDENTIAL' => FixedActor::SECRET,
    ]);
    expect($expired->getStatusCode())->toBe(403);
    DownloadReceipt::query()->whereKey($receipt)->update(['expires_at' => now()->addMinutes(10)]);
    app(RevokeReceipt::class)->execute($receipt);
    $after = $this->call('GET', '/internal/v1/downloads/'.$receipt, [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.FILES_BEARER,
        'HTTP_X_ACTOR_CREDENTIAL' => FixedActor::SECRET,
    ]);
    expect($after->getStatusCode())->toBe(403);

    $other = '01920000-0000-7000-8000-0000000000c1';
    $envelope = filesEnvelope('downloads.authorize', ['file_id' => $uploadId, 'actor_id' => FixedActor::ACCOUNT]);
    $envelope['scope']['id'] = $other;
    $foreign = $this->withToken(FILES_BEARER)->postJson('/internal/v1/downloads/authorize', $envelope);
    expect($foreign->json('data.result'))->toBeNull();
});

it('reauthorizes a prepared response for its current actor without repeating the mutation', function (): void {
    $actors = new class implements CanonicalActor
    {
        public ?string $account = FixedActor::ACCOUNT;

        public bool $available = true;

        public function accountId(?string $credential): ?string
        {
            if (! $this->available) {
                throw new RuntimeException('Identity unavailable');
            }

            return in_array($credential, [FixedActor::SECRET, 'refreshed-credential'], true) ? $this->account : null;
        }
    };
    app()->instance(CanonicalActor::class, $actors);
    $uploadId = uploadBytes($this, 'prepared-replay');
    $envelope = filesEnvelope('attachments.prepare', [
        'file_version_ids' => [$uploadId],
        'target_type' => 'note',
        'target_id' => '01920000-0000-7000-8000-0000000000d1',
    ]);
    $post = fn () => $this->withToken(FILES_BEARER)->postJson('/internal/v1/attachments/prepare', $envelope);
    $first = $post();
    $first->assertOk();
    $envelope['actor_credential'] = 'refreshed-credential';
    $replay = $this->withToken(FILES_BEARER)->postJson('/internal/v1/attachments/prepare', $envelope);
    $replay->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect(filesCanonicalResponse($replay->json()))->toBe(filesCanonicalResponse($first->json()));

    $actors->account = '01920000-0000-7000-8000-00000000aa02';
    $post()->assertForbidden()->assertJsonMissingPath('data');
    $actors->account = FixedActor::ACCOUNT;
    $this->permission->allow = false;
    $post()->assertForbidden()->assertJsonMissingPath('data');
    $this->permission->allow = true;
    $actors->account = null;
    $post()->assertForbidden()->assertJsonMissingPath('data');
    $actors->account = FixedActor::ACCOUNT;
    $actors->available = false;
    $post()->assertStatus(503)->assertJsonMissingPath('data');
    $actors->available = true;
    $recovered = $post();
    $recovered->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect(filesCanonicalResponse($recovered->json()))->toBe(filesCanonicalResponse($first->json()));
    // A fresh kernel still cannot adopt another actor's durable command outcome or owning prepare row.
    app()->forgetInstance(WireKernel::class);
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    $actors->account = '01920000-0000-7000-8000-00000000aa02';
    $post()->assertForbidden()->assertJsonMissingPath('data');
    $actors->account = FixedActor::ACCOUNT;
    app()->forgetInstance(WireKernel::class);
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    $post()->assertOk();
    app(TenantContext::class)->runFor(new TenantKey('school', FILES_SCHOOL), function (): void {
        expect(PreparedAttachment::query()->count())->toBe(1)
            ->and(PreparedAttachmentFile::query()->count())->toBe(1);
    });
});

it('prepares an exact set without binding it and denies an owner with no visibility check', function (): void {
    $uploadId = uploadBytes($this, 'prep');
    $object = '01920000-0000-7000-8000-0000000000d1';
    $prepared = $this->withToken(FILES_BEARER)->postJson('/internal/v1/attachments/prepare', filesEnvelope('attachments.prepare', [
        'file_version_ids' => [$uploadId],
        'target_type' => 'note',
        'target_id' => $object,
    ]));
    $prepared->assertOk();
    $operation = $prepared->json('data.result.prepared_operation_id');
    expect($operation)->toBeString();
    app(TenantContext::class)->runFor(new TenantKey('school', FILES_SCHOOL), function () use ($uploadId, $operation): void {
        $file = File::query()->findOrFail($uploadId);
        expect($file->attachable_id)->toBeNull();
        $row = PreparedAttachment::query()->where('operation_id', $operation)->first();
        expect($row)->not->toBeNull()
            ->and($row->actor_account_id)->toBe(FixedActor::ACCOUNT)
            ->and($row->caller_service)->toBe('school')
            ->and(PreparedAttachmentFile::query()->where('prepared_id', $row->id)->value('expected_version_number'))->toBe(1);
    });

    $permission = app(HttpObjectPermission::class);
    expect($permission->allows('government', 'note', $object, FixedActor::ACCOUNT, null, 'downloads.authorize', 1))->toBeFalse();
});

it('does not let a conflicting first wire retry poison pre-registry upload or prepare custody', function (): void {
    $upload = filesEnvelope('uploads.create', ['purpose' => 'document', 'content_type' => 'text/plain', 'size_bytes' => 4, 'sha256' => hash('sha256', 'abcd')]);
    $legacy = app(CreateUpload::class)->execute('school', 'document', 'text/plain', 4, hash('sha256', 'abcd'), 'school', FILES_SCHOOL, $upload['operation_id']);
    $changed = $upload;
    $changed['payload']['sha256'] = hash('sha256', 'changed');
    $this->withToken(FILES_BEARER)->postJson('/internal/v1/uploads/create', $changed)->assertStatus(409);
    expect(DB::table('att_wire_commands')->where('operation_id', $upload['operation_id'])->count())->toBe(0);
    $this->withToken(FILES_BEARER)->postJson('/internal/v1/uploads/create', $upload)->assertOk()->assertJsonPath('data.result.upload_id', $legacy->id);

    $file = uploadBytes($this, 'legacy-prepare');
    $prepare = filesEnvelope('attachments.prepare', ['target_type' => 'note', 'target_id' => (string) Str::uuid7(), 'file_version_ids' => [$file]]);
    app(PrepareAttachments::class)->execute($prepare['operation_id'], 'school', 'note', $prepare['payload']['target_id'], FixedActor::ACCOUNT,
        [$file], null, 'attachments.prepare', FixedActor::SECRET, 'school', FILES_SCHOOL);
    $changed = $prepare;
    $changed['payload']['file_version_ids'] = [];
    $this->withToken(FILES_BEARER)->postJson('/internal/v1/attachments/prepare', $changed)->assertStatus(409);
    expect(DB::table('att_wire_commands')->where('operation_id', $prepare['operation_id'])->count())->toBe(0);
    $this->withToken(FILES_BEARER)->postJson('/internal/v1/attachments/prepare', $prepare)->assertOk()->assertJsonPath('data.result.prepared_operation_id', $prepare['operation_id']);
});

function uploadBytes(object $test, string $bytes): string
{
    $created = $test->withToken(FILES_BEARER)->postJson('/internal/v1/uploads/create', filesEnvelope('uploads.create', [
        'purpose' => 'proof',
        'content_type' => 'text/plain',
        'size_bytes' => strlen($bytes),
        'sha256' => hash('sha256', $bytes),
    ]));
    $created->assertOk();
    $id = $created->json('data.result.upload_id');
    $written = $test->call('POST', '/internal/v1/uploads/'.$id.'/bytes', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.FILES_BEARER,
        'CONTENT_TYPE' => 'application/octet-stream',
    ], $bytes);
    expect($written->getStatusCode())->toBe(204);

    return $id;
}

function authorize(object $test, string $fileId, ?int $expected = null): TestResponse
{
    return $test->withToken(FILES_BEARER)->postJson('/internal/v1/downloads/authorize', filesEnvelope('downloads.authorize', [
        'file_id' => $fileId,
        'actor_id' => FixedActor::ACCOUNT,
    ], $expected));
}

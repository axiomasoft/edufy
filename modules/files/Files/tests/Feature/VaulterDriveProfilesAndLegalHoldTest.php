<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Closure;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Testing\ServiceTestCase;
use Files\Application\Permissions\CanonicalActor;
use Files\Infrastructure\Composition\FilesRunDatabase;
use Files\Infrastructure\Vaulter\EncryptedDocumentStreamGrantService;
use Files\Infrastructure\Vaulter\LegalHoldLockService;
use Files\Infrastructure\Vaulter\S3DirectContentUrlSigner;
use Files\Tests\Support\FixedActor;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\Context\ScopeRequired;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Actions\Drives\DeleteDriveAction;
use Vaulter\Drive\Actions\Drives\PurgeDriveStepAction;
use Vaulter\Drive\Actions\Files\DeleteFileRevisionAction;
use Vaulter\Drive\Actions\Trash\PurgeNodeAction;
use Vaulter\Drive\Actions\Trash\TrashNodeAction;
use Vaulter\Drive\Configuration\DownloadsOptions;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Configuration\DriveOptionsValidator;
use Vaulter\Drive\Content\ContentDelivery;
use Vaulter\Drive\Contracts\Deletion\DriveContext as DeletionContext;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Data\Trash\PurgeNodeInput;
use Vaulter\Drive\Data\Trash\TrashNodeInput;
use Vaulter\Drive\Data\UploadOptions;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;
use Vaulter\Drive\Jobs\PurgeDriveJob;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Profiles\ProfileRegistry;
use Vaulter\Drive\Vaulter;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\Events\EventCatalog;
use Vaulter\Media\Content\ImmutableContentIdentity;
use Vaulter\Media\Content\ScanInput;
use Vaulter\Media\Content\ScanResult;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\ValueObjects\Access\Actor;

final class VaulterFixtureOwner extends User
{
    protected $table = 'p33_vaulter_owners';

    protected $keyType = 'string';

    public $incrementing = false;
}

/** Shared fixtures keep the guard and the concurrency tests on the same real entry points. */
abstract class VaulterDrivePostgresCase extends ServiceTestCase
{
    protected const string SCHOOL = '01920000-0000-7000-8000-0000000000a1';

    protected const string FOREIGN = '01920000-0000-7000-8000-0000000000b2';

    protected const string PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        self::assertTrue(FilesRunDatabase::admits(DB::connection()));
        if (DB::selectOne("SELECT to_regclass('files.att_legal_holds') AS installed")->installed === null) {
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        }
        config(['queue.default' => 'database']);
        DB::table('jobs')->where('queue', 'files')->delete();
        Storage::fake('files');
        Bus::fake([PurgeDriveJob::class]);
    }

    protected function database(): VaulterDatabase
    {
        return app(VaulterDatabase::class);
    }

    protected function within(Closure $operation, string $tenant = self::SCHOOL): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $tenant), fn () => $this->database()->transaction($operation));
    }

    protected static function user(): User
    {
        $user = new User;
        $user->setKeyType('string');
        $user->setIncrementing(false);
        $user->forceFill(['id' => FixedActor::ACCOUNT]);

        return $user;
    }

    protected function fixture(string $profile = 'billing-legal-docs', string $tenant = self::SCHOOL): array
    {
        $fixture = $this->within(function () use ($profile, $tenant): array {
            DB::statement('CREATE TEMPORARY TABLE IF NOT EXISTS p33_vaulter_owners (id uuid PRIMARY KEY, tenant_id uuid NOT NULL)');
            $ownerId = (string) Str::uuid7();
            DB::table('p33_vaulter_owners')->insert(['id' => $ownerId, 'tenant_id' => $tenant]);
            $owner = VaulterFixtureOwner::query()->findOrFail($ownerId);
            $system = app(Vaulter::class)->drive($owner, $profile)->asSystem('P3.3 fixture');
            $system->access()->grant($system->root()->id, new GrantInput(new Subject('user', FixedActor::ACCOUNT), RoleRegistry::OWNER));
            $drive = $system->actingAs(self::user());
            $parent = $drive->folders()->create($profile === 'crm-school-vault' ? 'leads' : 'accounting');
            $file = $drive->files()->upload(UploadSource::fromString(self::PDF, 'document.pdf'), new UploadOptions(parent: $parent, declaredMimeType: 'application/pdf'));
            $node = Node::findOrFail($file->id);
            $aggregate = $node->file()->firstOrFail();
            $revision = $aggregate->currentRevision()->firstOrFail();
            $drive->files()->addRevision($file, UploadSource::fromString(self::PDF."% v2\n", 'document.pdf'));

            return [
                'tenant' => $tenant, 'drive' => (string) $drive->model()->id, 'parent' => $parent->id,
                'node' => $file->id, 'file' => (string) $aggregate->id, 'revision' => (string) $revision->id,
                'blob' => (string) $revision->blob_id,
            ];
        }, $tenant);
        // Upload and addRevision each publish one scan after commit.
        for ($revision = 0; $revision < 2; $revision++) {
            $job = Queue::connection('database')->pop('files');
            self::assertNotNull($job);
            $job->fire();
            self::assertFalse($job->hasFailed());
        }

        return $fixture;
    }

    protected function handle(array $fixture): DriveHandle
    {
        return app(Vaulter::class)->drive(Drive::findOrFail($fixture['drive']))->actingAs(self::user());
    }

    protected function issue(array $fixture, int $ttl = 60): array
    {
        return $this->within(function () use ($fixture, $ttl): array {
            $context = DriveContext::for(Drive::findOrFail($fixture['drive']), Actor::user(self::user()), (string) Str::ulid());

            return app(EncryptedDocumentStreamGrantService::class)->issue(
                $context, Node::findOrFail($fixture['node']), FileRevision::findOrFail($fixture['revision']),
                FixedActor::ACCOUNT, 'school', $ttl, 'document_read',
            );
        }, $fixture['tenant']);
    }

    protected function apply(array $fixture, string $kind, ?string $operation = null, ?DateTimeImmutable $until = null): array
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $fixture['tenant']), static fn (): array => self::holdTarget(
            $fixture, $kind, $operation ?? (string) Str::uuid7(), $until,
        ));
    }

    protected static function holdTarget(array $fixture, string $kind, string $operation, ?DateTimeImmutable $until = null): array
    {
        return app(LegalHoldLockService::class)->applyOrExtend(
            $fixture['tenant'], $fixture['drive'], $kind, $fixture[$kind === 'subtree' ? 'parent' : $kind],
            'statutory_accounting_402fz', 'invoice', 2026, $until, FixedActor::ACCOUNT, $operation,
        );
    }

    protected static function deleteTarget(array $fixture, string $action): mixed
    {
        $drive = Drive::findOrFail($fixture['drive']);
        $context = DriveContext::system($drive, OperationGuard::PURGE_REASON);
        $node = Node::findOrFail($fixture['node']);

        return match ($action) {
            'trash_node' => app(TrashNodeAction::class)->execute($context, new TrashNodeInput($node)),
            'purge_node' => app(PurgeNodeAction::class)->execute($context, new PurgeNodeInput($node, bypassTrashRequirement: true)),
            'delete_drive' => app(DeleteDriveAction::class)->execute($context),
            'purge_drive_finish' => (new ReflectionMethod(PurgeDriveStepAction::class, 'finish'))
                ->invoke(app(PurgeDriveStepAction::class), $context, $drive->rootNode()->first(), $fixture['tenant']),
            'delete_file_revision' => app(DeleteFileRevisionAction::class)->execute($context, $node, $fixture['revision']),
            default => throw new InvalidArgumentException('Unknown test action.'),
        };
    }
}

final class VaulterDriveProfilesAndLegalHoldTest extends VaulterDrivePostgresCase
{
    private const string CALLER_TOKEN = 'files-p33-test-caller-credential-v1';

    private const string RESTRICTED_CALLER_TOKEN = 'files-p33-restricted-caller-credential';

    public function test_scanner_sees_committed_lease_inside_its_tenant_context(): void
    {
        $delegate = app(ContentScanner::class);
        $scanner = Mockery::mock(ContentScanner::class);
        $this->app->bind(ContentScanner::class, static fn () => $scanner);
        $scanner->allows('key')->andReturn($delegate->key());
        $scanner->allows('version')->andReturn($delegate->version());
        $observations = [];
        $scanner->expects('scan')->twice()->andReturnUsing(function (ScanInput $input) use (&$observations, $delegate): ScanResult {
            $level = $this->database()->connection()->transactionLevel();
            $key = app(TenantContext::class)->key();
            $work = $this->database()->transaction(fn () => DB::table('v_scan_obligations')
                ->where('revision_id', $input->revisionId)->firstOrFail());
            $observations[] = [$level, $key->type, $key->id, $work->state, (int) $work->attempt, $work->lease_token !== null];

            return $delegate->scan($input);
        });

        $this->fixture();
        self::assertSame(array_fill(0, 2, [0, 'school', self::SCHOOL, 'leased', 1, true]), $observations);
        self::assertEmpty(DB::scalar("SELECT current_setting('vaulter.tenant_id', true)"));
    }

    public function test_provider_registry_ownership_and_real_sql_tenant_boundaries(): void
    {
        self::assertNotNull($this->app->getProvider(VaulterDriveServiceProvider::class));
        self::assertNotNull($this->app->getProvider(VaulterDocumentsServiceProvider::class));
        self::assertFalse(config('packman.schema.auto_load_migrations'));
        $options = DriveOptions::fromArray(config('vaulter-drive'));
        app(DriveOptionsValidator::class)->validate($options, $this->app);
        $profiles = app(ProfileRegistry::class);
        self::assertEqualsCanonicalizing(['billing-legal-docs', 'crm-school-vault', 'school-materials'], array_keys($profiles->all()));
        self::assertSame('school-materials', $profiles->default()->getKey());
        self::assertSame(365, $profiles->get('billing-legal-docs')->getTrashRetentionDays());
        self::assertSame(['vaulter/rich-text', 'vaulter/markdown', 'vaulter/spreadsheet'], $profiles->default()->getDocumentTypes());

        $ownership = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/data-ownership.json'), true, flags: JSON_THROW_ON_ERROR);
        $tracked = array_column(array_filter($ownership['objects'], static fn (array $row): bool => $row['owner_service'] === 'files' && $row['kind'] === 'table'
            && (str_starts_with($row['name'], 'v_') || in_array($row['name'], ['att_legal_holds', 'att_document_stream_grants', 'att_retiring_permission_scopes'], true))), 'name');
        $actual = array_column(DB::select(<<<'SQL'
            SELECT tablename FROM pg_catalog.pg_tables WHERE schemaname = 'files'
            AND (starts_with(tablename, 'v_') OR tablename IN ('att_legal_holds', 'att_document_stream_grants', 'att_retiring_permission_scopes'))
            SQL), 'tablename');
        $policies = array_keys(app(TenantSqlCarrierPolicies::class)->snapshot()['rules']);
        self::assertCount(87, $tracked);
        self::assertEqualsCanonicalizing($tracked, $actual);
        self::assertEqualsCanonicalizing($tracked, array_intersect($policies, $tracked));
        self::assertNotContains('v_webhook_endpoints', $actual);
        self::assertNotContains('v_webhook_deliveries', $actual);

        $fixture = $this->fixture();
        $foreign = $this->fixture(tenant: self::FOREIGN);
        $this->within(function () use ($fixture, $foreign): void {
            DB::statement('SET LOCAL ROLE pg_read_all_data');
            self::assertSame([$fixture['drive']], DB::table('v_drives')
                ->whereIn('id', [$fixture['drive'], $foreign['drive']])->pluck('id')->all());
            $this->assertThrows(fn () => DB::table('v_file_revision_blobs')->count(), LogicException::class);
            $references = DB::table('v_file_revision_blobs')
                ->join('v_file_revisions', 'v_file_revisions.id', '=', 'v_file_revision_blobs.file_revision_id');
            self::assertFalse((clone $references)->where('file_revision_id', $foreign['revision'])->exists());
            self::assertTrue($references->where('file_revision_id', $fixture['revision'])->exists());
            $this->assertThrows(fn () => DB::table('v_outbox_consumers')->count(), LogicException::class);
        });
        $this->assertThrows(fn () => DB::table('v_drives')->count(), LogicException::class);
        $this->assertThrows(fn () => $this->database()->transaction(fn () => DB::table('v_drives')->count()), ScopeRequired::class);

        app(TenantRuntime::class)->run(Selection::central(new ProfileRef('laravel-scoped', 1)), new Purpose('files:test'), function () use ($fixture): void {
            $this->database()->transaction(function () use ($fixture): void {
                DB::statement('SET LOCAL ROLE pg_read_all_data');
                self::assertFalse(DB::table('v_drives')->where('id', $fixture['drive'])->exists());
            });
        });
    }

    public function test_unknown_deletion_operation_is_locked(): void
    {
        $fixture = $this->fixture();
        $this->within(function () use ($fixture): void {
            $this->assertThrows(
                fn () => app(NodeDeletionGuard::class)->assertCanDelete(new DeletionContext(
                    self::SCHOOL, $fixture['drive'], [$fixture['node']], 'node.unknown',
                )),
                static fn (\Throwable $error): bool => $error instanceof NodeDeletionBlockedException && $error->httpStatus() === 423
                    && str_contains($error->getMessage(), 'unknown_deletion_operation'),
            );
        });
    }

    public static function holdKinds(): iterable
    {
        foreach (['drive', 'subtree', 'node', 'file', 'revision'] as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('holdKinds')]
    public function test_each_hold_kind_blocks_all_five_deletion_operations(string $kind): void
    {
        $fixture = $this->fixture();
        $operation = (string) Str::uuid7();
        $deadline = new DateTimeImmutable('2032-01-01T00:00:00Z');
        $hold = $this->apply($fixture, $kind, $operation, $deadline);
        self::assertSame('2032-01-01T00:00:00.000000Z', $hold['statutory_floor_until']);
        self::assertSame($hold, $this->apply($fixture, $kind, $operation, new DateTimeImmutable('2032-01-01T04:00:00+04:00')));
        $this->assertThrows(
            fn () => $this->apply($fixture, $kind, $operation, $deadline->modify('+1 day')),
            fn (\Throwable $error): bool => $error instanceof ConflictHttpException && $error->getMessage() === 'files.legal_hold.operation_id_conflict',
        );
        $this->within(function () use ($hold): void {
            $row = DB::table('att_legal_holds')->where('id', $hold['legal_hold_id'])->first();
            self::assertEquals(new DateTimeImmutable('2032-01-01T00:00:00Z'), new DateTimeImmutable($row->hold_until));
            self::assertSame('invoice', $row->document_category);
            self::assertSame(2026, (int) $row->reporting_year);
            self::assertNotNull($row->created_at);
            self::assertSame($row->created_at, $row->updated_at);
        });

        foreach (['trash_node', 'purge_node', 'delete_drive', 'purge_drive_finish', 'delete_file_revision'] as $action) {
            $this->assertThrows(function () use ($fixture, $action): void {
                $this->within(function () use ($fixture, $action): void {
                    if ($action === 'purge_drive_finish') {
                        // In production the hold also prevents the transition to deleting.
                        DB::table('v_drives')->where('id', $fixture['drive'])->update(['status' => 'deleting']);
                    }
                    self::deleteTarget($fixture, $action);
                });
            }, static function (\Throwable $error): bool {
                return $error instanceof NodeDeletionBlockedException && $error->httpStatus() === 423 && $error->problemCode() === 'node_deletion_blocked'
                    && str_contains($error->getMessage(), 'statutory_accounting_402fz');
            });
        }
        $this->within(function () use ($fixture): void {
            self::assertTrue(DB::table('v_blobs')->where('id', $fixture['blob'])->exists());
            self::assertTrue(DB::table('v_file_revisions')->where('id', $fixture['revision'])->exists());
            $stream = $this->handle($fixture)->files()->read($fixture['node'], $fixture['revision']);
            try {
                self::assertSame(self::PDF, stream_get_contents($stream->stream));
            } finally {
                fclose($stream->stream);
            }
        });
    }

    public static function lawfulPurgeActions(): iterable
    {
        yield 'revision' => ['delete_file_revision'];
        yield 'node' => ['purge_node'];
    }

    #[DataProvider('lawfulPurgeActions')]
    public function test_invalid_drive_target_and_released_hold_surviving_lawful_purge(string $action): void
    {
        $fixture = $this->fixture();
        $this->within(function () use ($fixture): void {
            $this->assertThrows(fn () => app(LegalHoldLockService::class)->applyOrExtend(
                self::SCHOOL, $fixture['drive'], 'drive', $fixture['node'], 'litigation_hold', 'general', null, null,
                FixedActor::ACCOUNT, (string) Str::uuid7(),
            ), UnprocessableEntityHttpException::class);
        });
        $hold = $this->within(fn () => app(LegalHoldLockService::class)->applyOrExtend(
            self::SCHOOL, $fixture['drive'], 'revision', $fixture['revision'], 'litigation_hold', 'general', null, null,
            FixedActor::ACCOUNT, (string) Str::uuid7(),
        ));
        $grant = $this->issue($fixture);
        $this->within(function () use ($fixture, $hold, $grant, $action): void {
            self::assertSame(1, DB::table('att_legal_holds')->where('id', $hold['legal_hold_id'])
                ->whereRaw('statutory_floor_until <= clock_timestamp()')->update([
                    'status' => 'released', 'released_at' => DB::raw('clock_timestamp()'), 'released_by' => FixedActor::ACCOUNT,
                ]));
            DB::table('att_document_stream_grants')->where('token_hash', hash('sha256', basename($grant['stream_url'])))
                ->update(['expires_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
            self::deleteTarget($fixture, $action);
            self::assertFalse(DB::table('att_document_stream_grants')->where('revision_id', $fixture['revision'])->exists());
            self::assertFalse(DB::table('v_file_revisions')->where('id', $fixture['revision'])->exists());
            self::assertSame('released', DB::table('att_legal_holds')->where('id', $hold['legal_hold_id'])->value('status'));
        });
    }

    public function test_encrypted_grants_recheck_scan_acl_caller_actor_tenant_expiry_and_revocation(): void
    {
        $fixture = $this->fixture();
        $this->app->instance(CanonicalActor::class, new FixedActor);
        config(['files.wire.credentials' => [
            [
                'caller' => 'school', 'sha256' => hash('sha256', self::CALLER_TOKEN),
                'operations' => ['files.documents.issue_read_grant'], 'testing' => true,
            ],
            [
                'caller' => 'school', 'sha256' => hash('sha256', self::RESTRICTED_CALLER_TOKEN),
                'operations' => ['files.downloads.authorize'], 'testing' => true,
            ],
        ]]);
        $this->within(function () use ($fixture): void {
            $context = DriveContext::for(Drive::findOrFail($fixture['drive']), Actor::user(self::user()), (string) Str::ulid());
            $node = Node::findOrFail($fixture['node']);
            $revision = FileRevision::findOrFail($fixture['revision']);
            self::assertNotNull(DB::table('v_blobs')->where('id', $fixture['blob'])->value('wrapped_dek'));
            $delivery = app()->makeWith(ContentDelivery::class, ['downloads' => new DownloadsOptions(deliveryMode: 'direct_signed', directTtlSeconds: 300)]);
            $this->assertThrows(fn () => $delivery->directUrl($context, $node, $revision, 60), ProfileRestrictionException::class);
        });
        foreach ([0, 301] as $invalid) {
            $this->assertThrows(fn () => $this->issue($fixture, $invalid), InvalidArgumentException::class);
        }
        $identity = new ImmutableContentIdentity($fixture['blob'], 'test', 'files', 'sealed', null, hash('sha256', self::PDF), strlen(self::PDF));
        foreach (['-1 second', '+301 seconds'] as $invalid) {
            $this->assertThrows(fn () => app(S3DirectContentUrlSigner::class)->sign($identity, new DateTimeImmutable($invalid)), InvalidArgumentException::class);
        }
        $grant = $this->issue($fixture, 300);
        self::assertSame($fixture['revision'], $grant['revision_id']);
        self::assertSame($fixture['blob'], $grant['blob_ref']);
        $credential = ['Authorization' => 'Bearer '.self::CALLER_TOKEN, 'X-Actor-Credential' => FixedActor::SECRET];
        $this->get($grant['stream_url'], ['Authorization' => 'Bearer '.self::RESTRICTED_CALLER_TOKEN] + $credential)->assertForbidden();
        $this->get($grant['stream_url'], $credential)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertStreamedContent(self::PDF);
        $this->get($grant['stream_url'], ['Authorization' => $credential['Authorization']])->assertForbidden();
        $this->within(fn () => $this->get($grant['stream_url'], $credential)->assertForbidden(), self::FOREIGN);

        $this->within(fn () => DB::table('v_file_revisions')->where('id', $fixture['revision'])->update(['scan_status' => 'pending']));
        $this->assertThrows(fn () => $this->issue($fixture), AccessDeniedHttpException::class);
        $this->get($grant['stream_url'], $credential)->assertForbidden();
        $this->within(fn () => DB::table('v_file_revisions')->where('id', $fixture['revision'])->update(['scan_status' => 'clean']));
        $expired = $this->issue($fixture, 1);
        $this->within(fn () => DB::table('att_document_stream_grants')->where('token_hash', hash('sha256', basename($expired['stream_url'])))
            ->update(['expires_at' => DB::raw("clock_timestamp() - interval '1 second'")]));
        $this->get($expired['stream_url'], $credential)->assertForbidden();

        self::assertTrue(app(EncryptedDocumentStreamGrantService::class)->revoke(basename($grant['stream_url']), FixedActor::ACCOUNT, 'school'));
        $this->get($grant['stream_url'], $credential)->assertForbidden();
        $fresh = $this->issue($fixture);
        $this->within(function () use ($fixture): void {
            $drive = $this->handle($fixture)->asSystem('P3.3 ACL revocation');
            $root = $drive->root()->id;
            $drive->access()->revoke($root, $drive->access()->grants($root)[0]);
        });
        $this->get($fresh['stream_url'], $credential)->assertForbidden();
    }

    public function test_crm_lead_tree_and_download_activity(): void
    {
        $fixture = $this->fixture('crm-school-vault');
        $this->within(function () use ($fixture): void {
            $drive = $this->handle($fixture);
            $leadId = (string) Str::uuid7();
            $this->assertSame('leads', Node::findOrFail($fixture['parent'])->name);
            $lead = $drive->folders()->create($leadId, $fixture['parent']);
            $drive->nodes()->setProperties($lead, 'crm', ['lead_id' => $leadId]);
            self::assertSame(['lead_id' => $leadId], Node::findOrFail($lead->id)->properties['crm']);
        });
        self::assertNotNull(app(EventCatalog::class)->resolve('document.downloaded'));
        $grant = $this->issue($fixture);
        $opened = app(EncryptedDocumentStreamGrantService::class)->open(basename($grant['stream_url']), FixedActor::ACCOUNT, 'school');
        fclose($opened['stream']->stream);
        $this->within(function () use ($fixture): void {
            self::assertSame(FixedActor::ACCOUNT, DB::table('v_activity')->where([
                'drive_id' => $fixture['drive'], 'target_id' => $fixture['node'], 'verb' => 'document.downloaded',
            ])->value('actor_id'));
        });
    }
}

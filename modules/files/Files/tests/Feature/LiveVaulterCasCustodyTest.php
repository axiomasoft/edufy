<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Http\TenantHttpKernelBoundary;
use Edufy\Runtime\Tenancy\EdufyHierarchyExtensionDecoder;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Files\Application\Downloads\DownloadAuthorization;
use Files\Application\Downloads\DownloadDenied;
use Files\Application\Downloads\ServeReceipt;
use Files\Application\Hold;
use Files\Application\Permissions\CanonicalActor;
use Files\Application\Permissions\ObjectPermission;
use Files\Application\Prepare\PrepareAttachments;
use Files\Application\Prepare\PrepareRejected;
use Files\Application\Uploads\AcceptBytes;
use Files\Application\Uploads\CreateUpload;
use Files\Contracts\FileBytes;
use Files\Domain\Models\File;
use Files\Domain\Models\UploadIntent;
use Files\FilesServiceProvider;
use Files\Infrastructure\Lifecycle\SubjectFileTombstone;
use Files\Infrastructure\Vaulter\DeterministicTestScanner;
use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;
use Files\Tests\Support\AllowPermission;
use Files\Tests\Support\FixedActor;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use LogicException;
use PDO;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;
use Tenant\Data\Context\ContextReference;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Laravel\Queue\ContextDispatcher;
use Tenant\Laravel\Queue\ScalarJob;
use Vaulter\Configuration\VaulterOptions;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Encryption\KeyManagementPort;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\VaulterServiceProvider;

final class CustodyQueueProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('edufy.queue.handlers', ['files:accept' => [
            'producer' => 'files:test', 'purposes' => ['files:upload'], 'extensions' => [EdufyHierarchyExtensionDecoder::type().'/1'],
            'admit' => static fn (array $data) => Assert::assertSame($data['tenant'], app(EdufyVaulterTenantResolver::class)->current()),
            'handle' => static function (array $data): void {
                Assert::assertSame($data['tenant'], app(EdufyVaulterTenantResolver::class)->current());
                app(AcceptBytes::class)->execute($data['upload'], 'same', 'school');
            },
        ]]);
    }
}

final class LiveVaulterCasCustodyTest extends ServiceTestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-0000000000a1';

    private const TOKEN = 'files-vaulter-test-caller-credential';

    private const HISTORICAL = '01920000-0000-7000-8000-0000000000f1';

    private const HISTORICAL_RECEIPT = '01920000-0000-7000-8000-0000000000f2';

    private static array $roles = [];

    private PDO $admin;

    public function createApplication(): Application
    {
        // Tenant freezes the signed queue registry while booting providers.
        RegisterProviders::merge([CustodyQueueProvider::class]);

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $db = DB::connection();
        $this->admin = $db->getPdo();
        if (self::$roles === []) {
            $this->install($db->getConfig());
        }
        config([
            'database.connections.pgsql.username' => 'files_runtime',
            'database.connections.pgsql.password' => self::$roles['files_runtime'],
            'database.connections.pgsql.search_path' => 'files',
            'files.storage.local_root' => storage_path('app/files'),
            'files.wire.credentials' => [[
                'caller' => 'school', 'sha256' => hash('sha256', self::TOKEN),
                'operations' => ['files.uploads.create', 'files.downloads.authorize'], 'testing' => true,
            ]],
        ]);
        DB::purge('pgsql');
        Storage::fake('files');
        $this->app->instance(CanonicalActor::class, new FixedActor);
        $this->app->instance(ObjectPermission::class, new AllowPermission);
    }

    /** Install with the real LOGIN roles only in the suite's dedicated, marked PostgreSQL cluster. */
    private function install(array $config): void
    {
        $run = getenv('TEST_RUN_ID');
        $name = $this->admin->query('SELECT current_database()')->fetchColumn();
        $marker = $this->admin->query("SELECT shobj_description(oid, 'pg_database') FROM pg_database WHERE datname=current_database()")->fetchColumn();
        if (! $run || $name !== 'edufy_'.$run.'_test' || $marker !== 'edufy-test-run:'.$run
            || $this->admin->query("SELECT count(*) FROM pg_database WHERE NOT datistemplate AND datname NOT IN ('postgres',current_database())")->fetchColumn() > 0) {
            throw new LogicException('Files role fixture requires the dedicated run-owned PostgreSQL database.');
        }
        $root = dirname(__DIR__, 5);
        $env = [
            'EDUFY_DB_DATABASE' => $name, 'EDUFY_DB_HOST' => $config['host'], 'EDUFY_DB_PORT' => (string) $config['port'],
            'EDUFY_DB_ADMIN_USER' => $config['username'], 'EDUFY_DB_ADMIN_PASSWORD' => $config['password'],
        ];
        $runDb = static function (string ...$args) use ($root, &$env): string {
            return (new Process([PHP_BINARY, $root.'/tools/bin/db', ...$args], $root, $env, timeout: 180))->mustRun()->getOutput();
        };
        $roles = [];
        foreach (json_decode($runDb('roles'), true, flags: JSON_THROW_ON_ERROR)['roles'] as $role) {
            if ($role['login']) {
                $roles[$role['role']] = $env['EDUFY_DB_PASSWORD_'.strtoupper($role['role'])] = bin2hex(random_bytes(24));
            }
        }
        // Preserve the suite's owner login across the guarded clean-install exercise.
        if (getenv('EDUFY_TEST_OWNER_RUNTIME') === 'files_runtime' && getenv('EDUFY_TEST_OWNER_PASSWORD')) {
            $roles['files_runtime'] = $env['EDUFY_DB_PASSWORD_FILES_RUNTIME'] = getenv('EDUFY_TEST_OWNER_PASSWORD');
        }
        $env['EDUFY_DB_DISPOSABLE'] = '1';
        $runDb('reset', 'files');
        $runDb('migrate', 'identity');
        $runDb('migrate', 'files');
        // Roll back Drive and Documents first, then exercise the CAS cutover with a historical file.
        $rollback = static fn (array $env, int $steps = 1): Process => new Process(
            [PHP_BINARY, 'artisan', 'migrate:rollback', '--step='.$steps, '--force'], $root.'/apps/files',
            $env + ['DB_USERNAME' => 'files_maintenance', 'DB_PASSWORD' => $roles['files_maintenance'],
                'DB_DATABASE' => $name, 'DB_SCHEMA' => 'files', 'DB_CONNECTION' => 'pgsql',
                'TEST_RUN_ID' => $run, 'EDUFY_DB_DISPOSABLE' => '1'],
        );
        self::assertCount(84, $this->vaulterTables());
        // Undo index_pending_carrier_outbox, status hash, retiring scopes, hold deadline, satellites and Drive before CAS.
        try {
            $rollback([], 6)->mustRun();
            self::assertEqualsCanonicalizing(
                ['v_outbox', 'v_outbox_consumers', 'v_outbox_deliveries', 'v_idempotency_keys', 'v_blobs', 'v_blob_references'],
                $this->vaulterTables(),
            );
            $assertRefused = static function (array $env) use ($rollback): void {
                $process = $rollback($env);
                self::assertNotSame(0, $process->run());
                self::assertStringContainsString('Vaulter schema teardown is forbidden', $process->getOutput().$process->getErrorOutput());
            };
            $assertRefused(['EDUFY_DB_DISPOSABLE' => false]);
            $assertRefused(['TEST_RUN_ID' => 'invalid!']);
            $assertRefused(['DB_USERNAME' => 'files_migrator', 'DB_PASSWORD' => $roles['files_migrator']]);
            $database = '"'.str_replace('"', '""', $name).'"';
            $this->admin->exec("COMMENT ON DATABASE {$database} IS NULL");
            try {
                $assertRefused([]);
                $otherRun = $run === 'other' ? 'another' : 'other';
                $this->admin->exec("COMMENT ON DATABASE {$database} IS ".$this->admin->quote('edufy-test-run:'.$otherRun));
                $assertRefused([]); // Correct database name, foreign marker.
                $assertRefused(['TEST_RUN_ID' => $otherRun]); // Matching marker, foreign database name.
            } finally {
                $this->admin->exec("COMMENT ON DATABASE {$database} IS ".$this->admin->quote($marker));
            }
            $rollback([])->mustRun();
            self::assertSame([], $this->vaulterTables());
            OwnerRuntimeFixture::seedIdentityUser($this->admin, FixedActor::ACCOUNT, 'CAS', 'cas@example.test', 'fixture', onConflictDoNothing: true);
            // K1 checks the session login, including for historical attachment rows.
            $runtime = new PDO("pgsql:host={$config['host']};port={$config['port']};dbname={$name}", 'files_runtime', $roles['files_runtime']);
            $runtime->prepare("INSERT INTO files.att_files (id,school_id,uploaded_by,disk,storage_key,original_name,mime,size_bytes,kind,visibility,sha256,owner_service,attachable_type,attachable_id)
                VALUES (?,?,?,'files','historical/file','old','text/plain',3,'document','private',?,'school','document',?)")
                ->execute([self::HISTORICAL, self::SCHOOL, FixedActor::ACCOUNT, hash('sha256', 'old'), (string) Str::uuid7()]);
            $runtime->prepare("INSERT INTO files.att_download_receipts
                (id,file_version_id,caller_service,owner_service,actor_account_id,version_number,sha256,object_type,object_id,scope_type,scope_id,purpose,expires_at)
                SELECT ?,id,'school','school',uploaded_by,version_number,sha256,attachable_type,attachable_id,'school',school_id::text,'downloads.authorize',now()+interval '15 minutes'
                FROM files.att_files WHERE id=?")->execute([self::HISTORICAL_RECEIPT, self::HISTORICAL]);
        } finally {
            $runDb('migrate', 'files');
        }
        self::$roles = $roles;
    }

    private function vaulterTables(): array
    {
        return $this->admin->query("SELECT tablename FROM pg_tables WHERE schemaname='files' AND starts_with(tablename,'v_')")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    public function test_managed_schema_options_and_module_graph(): void
    {
        foreach ([FilesServiceProvider::class, VaulterServiceProvider::class, VaulterMediaServiceProvider::class] as $provider) {
            self::assertNotNull(app()->getProvider($provider));
        }
        self::assertFalse(config('packman.schema.auto_load_migrations'));
        foreach (app('migrator')->paths() as $path) {
            self::assertStringNotContainsString('vaulter', strtolower($path));
        }
        $options = app(VaulterOptions::class);
        self::assertTrue($options->tenancy->enabled && $options->tenancy->rls && $options->database->writeGuard);
        self::assertSame('uuid7', $options->ids->strategy);
        self::assertSame('uuid', $options->ids->hostKeys);
        self::assertSame('tenant', app(MediaOptions::class)->dedupScope->value);
        self::assertSame('files', app(MediaOptions::class)->disk());
        self::assertCount(84, $this->vaulterTables());
        self::assertSame(['uuid', 'uuid'], $this->admin->query("SELECT data_type FROM information_schema.columns
            WHERE table_schema='files' AND table_name='v_blobs' AND column_name IN ('id','tenant_id')")->fetchAll(PDO::FETCH_COLUMN));
        $this->expectException(ScopeRequired::class);
        app(EdufyVaulterTenantResolver::class)->current();
    }

    public function test_http_and_signed_job_restore_the_host_uuid_before_accepting_bytes(): void
    {
        $profile = new ProfileRef('laravel-scoped', 1);
        $purpose = new Purpose('files:upload');
        $resolver = app(EdufyVaulterTenantResolver::class);
        $firstBlob = null;
        foreach ([['school', self::SCHOOL], ['school', self::SCHOOL], ['school', (string) Str::uuid7()],
            ['ministry', (string) Str::uuid7()], ['platform', null]] as $index => [$type, $id]) {
            $intent = $this->intent('same', $type, $id);
            $uuid = $id ?? config('files.vaulter.edufy_platform_tenant_uuid');
            $extensions = $type === 'ministry' ? [new ExtensionRef(EdufyHierarchyExtensionDecoder::type(), 1, true, [
                'ministryId' => $id, 'networkId' => $id, 'schoolId' => self::SCHOOL, 'regionId' => $id,
                'portalId' => 'edu', 'ownershipKind' => 'public_regional',
                'billingMode' => 'ministry_delegated', 'serviceContext' => 'school_lesson',
            ])] : [];
            $selection = $id === null ? Selection::central($profile) : Selection::tenant(new IsolationIdentity($type, $id), $profile, $extensions);
            $this->app->instance(TenantHttpKernelBoundary::REQUEST_SELECTION_RESOLVER, fn () => $selection);
            $path = '/test/files-custody/'.$intent->id;
            $this->app['router']->post($path, function () use ($resolver, $uuid, $intent, $id, $type, $extensions, $purpose) {
                self::assertSame($uuid, $resolver->current());
                $dispatcher = app(ContextDispatcher::class);
                $dispatch = $id === null ? $dispatcher->freezeCentral($purpose) : $dispatcher->freezeTenant(new ContextReference([
                    'schema' => 'tenant.context/1', 'mode' => 'tenant', 'namespace' => $type, 'isolationId' => $id,
                    'profileId' => 'laravel-scoped', 'profileVersion' => 1, 'resourceRef' => 'edufy:scoped', 'incarnation' => '1', 'routeRevision' => '1',
                    'extensions' => array_map(fn ($e) => ['type' => $e->type, 'version' => 1, 'required' => true, 'refs' => $e->refs], $extensions),
                ]), $purpose);
                $dispatcher->enqueue($dispatch, new ScalarJob('files:test', 'files:accept', ['tenant' => $uuid, 'upload' => $intent->id], 'sync'));

                return response()->noContent();
            });
            $response = app(TenantHttpKernelBoundary::class)->handle(Request::create($path, 'POST'));
            self::assertSame(204, $response->getStatusCode());
            $row = $this->row('SELECT b.*, f.scan_status, f.scanner_key FROM files.att_files f JOIN files.v_blobs b ON b.id=f.vaulter_blob_id WHERE f.id=?', $intent->id);
            self::assertSame($uuid, $row->tenant_id);
            self::assertSame('clean', $row->scan_status);
            self::assertSame('deterministic-test', $row->scanner_key);
            self::assertNotEmpty($row->wrapped_dek);
            self::assertNotSame('same', Storage::disk($row->disk)->get($row->storage_key));
            self::assertTrue(Str::isUuid($row->encryption_key_id));
            $firstBlob ??= $row->id;
            if ($index === 1) {
                self::assertSame($firstBlob, $row->id);
                self::assertSame(2, (int) $this->row('SELECT count(*) AS n FROM files.v_blob_references WHERE blob_id=?', $firstBlob)->n);
                $this->commitK2($intent->id);
            } elseif ($index > 1) {
                self::assertNotSame($firstBlob, $row->id);
            }
        }
    }

    private function commitK2(string $fileId): void
    {
        $operation = (string) Str::uuid7();
        $object = (string) Str::uuid7();
        app(PrepareAttachments::class)->store($operation, 'school', 'document', $object, FixedActor::ACCOUNT,
            [$fileId], 1, 'attachments.prepare', 'school', self::SCHOOL);
        $config = config('database.connections.pgsql');
        $pdo = new PDO("pgsql:host={$config['host']};port={$config['port']};dbname={$config['database']}", 'school_runtime', self::$roles['school_runtime']);
        $pdo->beginTransaction();
        $set = $pdo->prepare('SELECT set_config(?, ?, true)');
        foreach (['actor' => FixedActor::ACCOUNT, 'object_type' => 'document', 'object_id' => $object, 'scope_type' => 'school',
            'scope_id' => self::SCHOOL, 'request_hash' => hash('sha256', $operation)] as $name => $value) {
            $set->execute(['edufy.k2_'.$name, $value]);
        }
        $pdo->prepare('SELECT files.commit_binding_v1(?::uuid, 1)')->execute([$operation]);
        $pdo->commit();
        self::assertSame(1, (int) $this->row('SELECT count(*) AS n FROM files.att_bindings WHERE file_version_id=?', $fileId)->n);
    }

    public function test_infected_and_unavailable_uploads_never_become_versions(): void
    {
        $scanner = app(ContentScanner::class);
        self::assertInstanceOf(DeterministicTestScanner::class, $scanner);
        foreach (['EICAR-STANDARD-ANTIVIRUS-TEST-FILE' => 422, 'scanner down' => 503] as $bytes => $status) {
            $scanner->simulateUnavailable($status === 503);
            $intent = $this->intent($bytes);
            $before = glob(sys_get_temp_dir().'/vaulter_cas_*');
            $this->call('POST', '/internal/v1/uploads/'.$intent->id.'/bytes', server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN], content: $bytes)->assertStatus($status);
            self::assertSame($before, glob(sys_get_temp_dir().'/vaulter_cas_*'));
            self::assertSame(0, (int) $this->row('SELECT count(*) AS n FROM files.att_files WHERE id=?', $intent->id)->n);
            self::assertSame($status === 422 ? 'virus_detected' : null, $intent->fresh()->rejection_reason);
            try {
                app(PrepareAttachments::class)->store((string) Str::uuid7(), 'school', 'document', (string) Str::uuid7(),
                    FixedActor::ACCOUNT, [$intent->id], 1, 'attachments.prepare', 'school', self::SCHOOL);
                self::fail('Rejected upload entered prepare.');
            } catch (PrepareRejected $error) {
                self::assertSame('missing_version', $error->reason);
            }
        }
    }

    public function test_scan_status_blocks_new_and_existing_receipts_and_prepares(): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function (): void {
            $file = $this->upload('scan policy');
            $receipt = $this->authorize($file);
            foreach (['pending', 'infected', 'failed'] as $status) {
                $file->forceFill(['scan_status' => $status])->save();
                try {
                    app(PrepareAttachments::class)->store((string) Str::uuid7(), 'school', 'document', (string) Str::uuid7(), FixedActor::ACCOUNT,
                        [$file->id], 1, 'attachments.prepare', 'school', self::SCHOOL);
                    self::fail('Unclean file prepared.');
                } catch (PrepareRejected $error) {
                    self::assertSame('file_scan_not_clean', $error->reason);
                }
                foreach ([fn () => $this->authorize($file), fn () => app(ServeReceipt::class)->execute($receipt, 'school', FixedActor::SECRET)] as $operation) {
                    try {
                        $operation();
                        self::fail('Unclean version admitted.');
                    } catch (DownloadDenied $error) {
                        self::assertSame('file_scan_not_clean', $error->reason);
                    }
                }
                $this->withToken(self::TOKEN)->postJson('/internal/v1/downloads/authorize', [
                    'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
                    'actor_credential' => FixedActor::SECRET, 'reason' => null, 'expected_revision' => 1,
                    'scope' => ['type' => 'school', 'id' => self::SCHOOL, 'owner' => 'files', 'purpose' => 'downloads.authorize'],
                    'payload' => ['actor_id' => FixedActor::ACCOUNT, 'file_id' => $file->id],
                ])->assertOk()->assertJsonPath('data.result', null);
                $this->withToken(self::TOKEN)->withHeader('X-Actor-Credential', FixedActor::SECRET)
                    ->get('/internal/v1/downloads/'.$receipt)->assertForbidden()->assertContent('file_scan_not_clean');
            }
        });
    }

    public function test_fake_scanner_is_forbidden_in_production_and_historical_keks_unwrap(): void
    {
        $keys = app(KeyManagementPort::class);
        $dek = random_bytes(32);
        $envelope = $keys->wrap($dek);
        config(['app.previous_keys' => [config('app.key')], 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        self::assertNotSame($envelope['key_id'], $keys->wrap($dek)['key_id']);
        self::assertSame($dek, $keys->unwrap($envelope['key_id'], $envelope['wrapped_dek']));
        $this->app->forgetInstance(DeterministicTestScanner::class);
        $this->app->instance('env', 'production');
        $this->expectException(CapabilityUnavailable::class);
        $this->expectExceptionMessage('production_fake_forbidden');
        app(DeterministicTestScanner::class);
    }

    public function test_historic_bytes_and_shared_cas_pins_follow_subject_erasure_and_hold(): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function (): void {
            $legacy = File::query()->findOrFail(self::HISTORICAL);
            self::assertNull($legacy->vaulter_blob_id);
            self::assertSame('legacy_grandfathered', $legacy->scan_status);
            app(FileBytes::class)->put($legacy->storage_key, 'old');
            self::assertSame('old', app(ServeReceipt::class)->execute(self::HISTORICAL_RECEIPT, 'school', FixedActor::SECRET));
            $one = $this->upload('shared');
            $held = $this->upload('shared');
            foreach ([$one, $held] as $file) {
                $file->forceFill(['uploaded_by' => FixedActor::ACCOUNT])->save();
            }
            foreach ([[$legacy, 'old'], [$one, 'shared']] as [$file, $expected]) {
                self::assertSame($expected, app(ServeReceipt::class)->execute($this->authorize($file), 'school', FixedActor::SECRET));
            }
            app(Hold::class)->hold($held->id, now()->addDay(), 'legal_hold');
            app(SubjectFileTombstone::class)->erase(FixedActor::ACCOUNT);
            self::assertFalse(app(FileBytes::class)->exists($legacy->storage_key));
            self::assertNotNull($one->refresh()->bytes_purged_at);
            self::assertNull($held->refresh()->bytes_purged_at);
            $pin = $this->row('SELECT owner_type, reference_key FROM files.v_blob_references WHERE blob_id=?', $one->vaulter_blob_id);
            self::assertSame('files.att_file', $pin->owner_type);
            self::assertSame($held->id, $pin->reference_key);
            self::assertSame(1, (int) $this->row('SELECT count(*) AS n FROM files.v_blob_references WHERE blob_id=?', $one->vaulter_blob_id)->n);
        });
    }

    private function authorize(File $file): string
    {
        return app(DownloadAuthorization::class)->authorize($file, 'school', FixedActor::ACCOUNT, FixedActor::SECRET,
            'downloads.authorize', 1, 'school', self::SCHOOL)->id;
    }

    private function upload(string $bytes): File
    {
        $file = app(AcceptBytes::class)->execute($this->intent($bytes)->id, $bytes, 'school');
        $file->forceFill(['owner_service' => 'school', 'attachable_type' => 'document', 'attachable_id' => (string) Str::uuid7()])->save();

        return $file;
    }

    private function intent(string $bytes, string $type = 'school', ?string $id = self::SCHOOL): UploadIntent
    {
        return app(CreateUpload::class)->execute('school', 'document', 'text/plain', strlen($bytes), hash('sha256', $bytes), $type, $id);
    }

    private function row(string $sql, string $id): object
    {
        $statement = $this->admin->prepare($sql);
        $statement->execute([$id]);

        return $statement->fetchObject();
    }
}

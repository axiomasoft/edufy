<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Application\Permissions\CanonicalActor;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Vaulter\Collaboration\Revocation\PermissionVersions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Actions\Drives\DeleteDriveAction;
use Vaulter\Drive\Actions\Trash\PurgeNodeAction;
use Vaulter\Drive\Data\Trash\PurgeNodeInput;
use Vaulter\Drive\Data\UploadOptions;
use Vaulter\Drive\Data\UploadSource;
use Vaulter\Drive\Exceptions\Security\NodeDeletionBlockedException;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Vaulter;

function requireProof(bool $passed, string $message): void
{
    if (! $passed) {
        throw new RuntimeException($message);
    }
}

function requiredEnv(string $name): string
{
    $value = getenv($name);
    requireProof(is_string($value) && $value !== '', "{$name} must be set");

    return $value;
}

function purge(DriveContext $context, string $node): void
{
    app(PurgeNodeAction::class)->execute($context, new PurgeNodeInput(Node::findOrFail($node), bypassTrashRequirement: true));
}

function blocked(Closure $delete, DateTimeImmutable $floor): int
{
    try {
        $delete();
    } catch (NodeDeletionBlockedException $error) {
        requireProof($error->httpStatus() === 423 && $error->reason === 'statutory_accounting_402fz'
            && $error->holdUntil == $floor, 'Deletion was blocked for the wrong reason or retention term');

        return $error->httpStatus();
    }

    throw new RuntimeException('Legal hold failed to block deletion');
}

try {
    $options = getopt('', ['out:'], $rest);
    requireProof($rest === $argc && is_string($options['out'] ?? null) && $options['out'] !== '', 'Usage: --out=<file>');
    $run = requiredEnv('TEST_RUN_ID');
    requireProof(preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $run) === 1, 'Invalid TEST_RUN_ID');
    $database = requiredEnv('EDUFY_DB_DATABASE');
    requireProof($database === "edufy_clean_{$run}" && getenv('EDUFY_DB_DISPOSABLE') === '1', 'Expected the disposable clean-install database');
    $host = requiredEnv('EDUFY_DB_HOST');
    $port = requiredEnv('EDUFY_DB_PORT');
    requireProof(! str_contains($host, ';') && ctype_digit($port), 'Invalid PostgreSQL endpoint');
    $dsn = "pgsql:host={$host};port={$port};dbname={$database}";
    $admin = new PDO($dsn, requiredEnv('EDUFY_DB_ADMIN_USER'), requiredEnv('EDUFY_DB_ADMIN_PASSWORD'));
    $identity = $admin->query(<<<'SQL'
        SELECT current_database() AS database, current_setting('server_version_num')::int AS version,
               shobj_description(d.oid, 'pg_database') AS marker, pg_get_userbyid(d.datdba) AS owner, session_user AS login
        FROM pg_database d WHERE d.datname = current_database()
        SQL)->fetch(PDO::FETCH_ASSOC);
    requireProof($identity['database'] === $database && $identity['marker'] === "edufy-test-run:{$run}"
        && $identity['version'] >= 190000 && $identity['owner'] === $identity['login'], 'Expected a run-owned PostgreSQL 19+ database');

    $acl = $admin->query(<<<'SQL'
        SELECT NOT r.rolcanlogin AND p.prosecdef AND p.proowner = r.oid
        FROM pg_roles r JOIN pg_proc p ON p.oid = 'files.commit_binding_v1(uuid, integer)'::regprocedure
        WHERE r.rolname = 'files_k2'
        SQL)->fetchColumn();
    requireProof($acl === true, 'files_k2 must be NOLOGIN and own the K2 security definer');
    $admin->beginTransaction();
    try {
        $admin->exec('SET LOCAL ROLE files_k2');
        requireProof($admin->query('SELECT current_user')->fetchColumn() === 'files_k2', 'K2 role was not selected');
        try {
            $admin->exec('DELETE FROM files.v_nodes WHERE false');
            throw new RuntimeException('files_k2 has direct Vaulter DELETE access');
        } catch (PDOException $error) {
            requireProof($error->getCode() === '42501', 'K2 restriction check did not return insufficient_privilege');
        }
    } finally {
        $admin->rollBack();
    }

    $root = dirname(__DIR__, 2);
    $scratch = sys_get_temp_dir().'/p94-vaulter-'.bin2hex(random_bytes(12));
    requireProof(mkdir($scratch, 0700), 'Cannot create probe storage');
    register_shutdown_function(static function () use ($scratch): void {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($scratch);
    });
    foreach ([
        'APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        'APP_CONFIG_CACHE' => $scratch.'/config.php', 'APP_SERVICES_CACHE' => $scratch.'/services.php',
        'APP_PACKAGES_CACHE' => $scratch.'/packages.php',
        'DB_CONNECTION' => 'pgsql', 'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_SCHEMA' => 'files',
        'DB_DATABASE' => $database, 'DB_USERNAME' => 'files_runtime', 'DB_PASSWORD' => requiredEnv('EDUFY_DB_PASSWORD_FILES_RUNTIME'),
        'QUEUE_CONNECTION' => 'database', 'FILES_STORAGE_DRIVER' => 'local', 'FILES_STORAGE_LOCAL_ROOT' => $scratch.'/objects',
    ] as $name => $value) {
        putenv("{$name}={$value}");
        $_SERVER[$name] = $_ENV[$name] = $value;
    }
    foreach (['DB_URL', 'DATABASE_URL'] as $name) {
        putenv($name);
        unset($_SERVER[$name], $_ENV[$name]);
    }
    require $root.'/apps/files/vendor/autoload.php';
    $app = require $root.'/apps/files/bootstrap/app.php';
    $app->useStoragePath($scratch);
    $app->useEnvironmentPath($scratch);
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    config([
        'queue.default' => 'database',
        'filesystems.disks.files' => ['driver' => 'local', 'root' => $scratch.'/objects', 'throw' => true],
    ]);
    $runtime = DB::selectOne('SELECT current_database() AS database, current_user AS role, session_user AS login');
    requireProof($runtime->database === $database && $runtime->role === 'files_runtime' && $runtime->login === 'files_runtime',
        'Vaulter must use the actual files_runtime LOGIN');

    $tenant = (string) Str::uuid7();
    $account = (string) Str::uuid7();
    $actorSecret = bin2hex(random_bytes(32));
    $callerSecret = bin2hex(random_bytes(32));
    $app->instance(CanonicalActor::class, new class($account, $actorSecret) implements CanonicalActor
    {
        public function __construct(private string $account, private string $secret) {}

        public function accountId(?string $credential): ?string
        {
            return $credential !== null && hash_equals($this->secret, $credential) ? $this->account : null;
        }
    });
    $operations = ['files.documents.store_immutable', 'files.documents.issue_read_grant', 'files.documents.apply_legal_hold'];
    config(['files.wire.credentials' => [[
        'caller' => 'commerce', 'sha256' => hash('sha256', $callerSecret), 'testing' => true, 'operations' => $operations,
    ]]]);
    $wire = static function (string $id, array $payload) use ($tenant, $actorSecret, $callerSecret): array {
        $catalog = app(ContractCatalog::class);
        $op = $catalog->operation($id);
        $ctx = new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'school', 'owner' => 'files', 'id' => $tenant, 'purpose' => substr($id, 6).'.test'], $actorSecret);
        $body = json_encode($ctx->envelope($payload, $op->isCommand()), JSON_THROW_ON_ERROR);
        $violations = $catalog->validator()->validate(json_decode($body, flags: JSON_THROW_ON_ERROR), $op->requestSchemaId);
        requireProof($violations === [], "{$id} request failed schema validation: ".json_encode($violations, JSON_THROW_ON_ERROR));
        $response = app(WireKernel::class)->handle($op->method, $op->path, ['authorization' => 'Bearer '.$callerSecret], $body);
        if ($response->status !== 200) {
            $details = json_encode([$response->body['code'], $response->body['details'] ?? []], JSON_THROW_ON_ERROR);
            throw new RuntimeException("{$id} failed with HTTP {$response->status} ({$details})");
        }

        return json_decode($response->json(), true, flags: JSON_THROW_ON_ERROR)['data']['result'];
    };
    $bytes = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    $sha = hash('sha256', $bytes);
    $year = (int) gmdate('Y');
    $floor = new DateTimeImmutable(($year + 6).'-01-01T00:00:00Z');
    $withinTenant = static fn (Closure $work): mixed =>
        app(TenantContext::class)->runFor(new TenantKey('school', $tenant), $work);
    $transaction = static fn (Closure $work): mixed =>
        $withinTenant(fn () => app(VaulterDatabase::class)->transaction($work));
    try {
        $transaction(static function () use ($tenant): void {
            // Exercise the runtime login's SQL privileges directly, without the Laravel carrier.
            DB::connection()->getPdo()->prepare('INSERT INTO files.att_retiring_permission_scopes
                (transaction_id, tenant_id, scope_key) VALUES (pg_current_xact_id(), ?, ?)')->execute([$tenant, 'global']);
            throw new RuntimeException('Runtime login forged a retiring permission scope');
        });
    } catch (PDOException $error) {
        requireProof($error->getCode() === '42501', 'Retiring scope write failed for an unexpected reason');
    }
    $stored = $wire('files.documents.store_immutable', [
        'drive_profile' => 'billing-legal-docs', 'folder_path' => "/test/invoice/{$year}", 'filename' => 'invoice.pdf',
        'content_type' => 'application/pdf', 'document_category' => 'invoice', 'reporting_year' => $year,
        'legal_hold' => ['reason' => 'statutory_accounting_402fz', 'requested_until' => $floor->format(DATE_ATOM)],
        'properties' => ['owner_ref' => 'billing_account:'.$account, 'environment' => 'test'],
        'content_base64' => base64_encode($bytes), 'expected_sha256' => $sha,
    ]);
    $blobId = substr($stored['blob_ref'], strlen('vaulter:'));
    requireProof($stored['encrypted'] === true && $stored['scan_status'] === 'clean' && $stored['sha256'] === $sha
        && $transaction(fn () => ! empty(DB::table('v_blobs')->where('id', $blobId)->soleValue('wrapped_dek'))),
        'Immutable store did not retain encrypted content with a wrapped DEK');
    $grant = $wire('files.documents.issue_read_grant', [
        'node_id' => $stored['node_id'], 'revision_id' => $stored['revision_id'], 'blob_ref' => $stored['blob_ref'],
        'actor_id' => $account, 'ttl_seconds' => 60, 'purpose' => 'document_read',
    ]);
    requireProof($grant['delivery_mode'] === 'stream_grant', 'Unexpected document delivery mode');
    $request = Request::create($grant['stream_url'], server: [
        'HTTP_AUTHORIZATION' => 'Bearer '.$callerSecret, 'HTTP_X_ACTOR_CREDENTIAL' => $actorSecret,
    ]);
    $kernel = $app->make(HttpKernel::class);
    $response = $withinTenant(fn () => $kernel->handle($request));
    requireProof($response instanceof StreamedResponse && $response->getStatusCode() === 200, 'Decrypting stream URL did not return 200');
    ob_start();
    try {
        $response->sendContent();
        $actualSha = hash('sha256', (string) ob_get_contents());
    } finally {
        ob_end_clean();
    }
    $kernel->terminate($request, $response);
    requireProof($actualSha === $sha, 'Decrypted byte digest mismatch');

    [$drive, $folder, $unlocked] = $transaction(function () use ($stored, $account, $bytes): array {
        $drive = Drive::findOrFail($stored['drive_id']);
        $folder = Node::findOrFail($stored['node_id'])->parent_id;
        $user = new User;
        $user->setKeyType('string');
        $user->setIncrementing(false);
        $user->forceFill(['id' => $account]);
        $handle = app(Vaulter::class)->drive($drive)->actingAs($user);
        $unlocked = $handle->files()->upload(UploadSource::fromString($bytes."% separate disposable object\n", 'disposable.pdf'),
            new UploadOptions(declaredMimeType: 'application/pdf'));

        return [$drive, $folder, $unlocked];
    });
    $hold = $wire('files.documents.apply_legal_hold', [
        'drive_id' => $stored['drive_id'], 'target_kind' => 'subtree', 'target_id' => $folder,
        'document_category' => 'invoice', 'reporting_year' => $year, 'reason' => 'statutory_accounting_402fz',
        'requested_until' => $floor->format(DATE_ATOM),
    ]);
    requireProof(new DateTimeImmutable($hold['statutory_floor_until']) == $floor, 'Incorrect five-year statutory floor');
    $purgeContext = DriveContext::system($drive, OperationGuard::PURGE_REASON);
    $statuses = [
        'file' => blocked(fn () => $transaction(fn () => purge($purgeContext, $stored['node_id'])), $floor),
        'folder' => blocked(fn () => $transaction(fn () => purge($purgeContext, $folder)), $floor),
        'drive' => blocked(fn () => $transaction(fn () => app(DeleteDriveAction::class)->execute($purgeContext)), $floor),
    ];
    $transaction(function () use ($purgeContext, $unlocked, $stored, $blobId): void {
        $node = Node::findOrFail($unlocked->id);
        $revision = $node->file()->firstOrFail()->currentRevision()->firstOrFail();
        $versions = app(PermissionVersions::class);
        $scope = PermissionVersions::nodeKey($unlocked->id);
        $before = $versions->of($scope);
        purge($purgeContext, $unlocked->id);
        requireProof($versions->of($scope) === $before + 1, 'Purge did not advance the node permission version');
        requireProof(! Node::query()->whereKey($unlocked->id)->exists()
            && ! DB::table('v_file_revisions')->where('id', $revision->id)->exists(), 'Unlocked file and revision survived purge');
        requireProof(Node::query()->whereKey($stored['node_id'])->exists() && DB::table('v_blobs')->where('id', $blobId)->exists(),
            'Held file or its encrypted content was removed');
    });
    $transaction(function () use ($unlocked): void {
        requireProof(app(PermissionVersions::class)->of(PermissionVersions::nodeKey($unlocked->id)) === 0,
            'Deleted node permission scope remained visible after commit');
    });
    $receipt = json_encode([
        'ok' => true, 'database' => $runtime->database, 'server_version_num' => (int) $identity['version'],
        'runtime_role' => $runtime->role, 'k2_role' => 'files_k2', 'k2_direct_delete_denied' => true,
        'encrypted' => true, 'source_sha256' => $sha, 'stream_sha256' => $actualSha,
        'reporting_year' => $year, 'statutory_floor_until' => $hold['statutory_floor_until'],
        'hold_blocked_delete' => true, 'delete_statuses' => $statuses, 'unlocked_purged' => true,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
    requireProof(file_put_contents($options['out'], $receipt, LOCK_EX) === strlen($receipt), 'Cannot write Vaulter receipt');
} catch (Throwable $error) {
    fwrite(STDERR, 'Vaulter runtime probe: '.$error->getMessage()."\n");
    exit(1);
}

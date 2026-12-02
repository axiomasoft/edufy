<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Ports\Identity\ActorPrincipal;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Platform\ErasureReviewSource;
use AiCore\Application\Ports\School\SchoolMembershipData;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Application\Run\RunDataAdmission;
use AiCore\Contracts\AgentDefinition;
use AiCore\Contracts\AgentRegistry;
use AiCore\Contracts\AgentRunHandle;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Contracts\Enums\AgentAutonomy;
use AiCore\Contracts\Enums\AgentContour;
use AiCore\Contracts\Enums\AgentSideEffect;
use AiCore\Contracts\ProfileWriteAdmission;
use AiCore\Presentation\Internal\RunRequestsHandlers;
use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Government\Application\Ports\Files\PreparedAttachments;
use Government\Application\Ports\Identity\AccountReader;
use Government\Application\Ports\Identity\ReviewerPrincipalValidator;
use Government\Application\Ports\Moderation\CurrentPrescreen;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Vetting\ReviewerActorContext;
use Government\Application\Vetting\ReviewerAdmission;
use Government\Application\Vetting\ReviewerCommandRegistry;
use Government\Application\Vetting\ReviewerPreparation;
use Government\Application\Vetting\VettingOwnerReads;
use Government\Contracts\VettingOwnerFacts;
use Government\Domain\Fsm\Guards\MinistryVettingGuard;
use Government\Domain\Fsm\Policies\MinistryVettingPolicy;
use Government\Domain\Models\VettingApprovalIntent;
use Government\Infrastructure\Time\SystemVettingClock;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Moderation\Application\Boundary\CommandAdmission;
use PHPUnit\TextUI\Application as PHPUnit;
use Platform\Application\Lifecycle\PolicyDestructiveIntents;
use Platform\Application\Settings\SettingsCatalog;
use Platform\Domain\Settings\SettingsScopeRegistry;
use Platform\Presentation\Internal\PolicyIntentHandlers;

$root = dirname(__DIR__, 2);
// Read-only Composer dependencies may be supplied by another checkout. The probe always loads this checkout's sources.
require getenv('EDUFY_TEST_AUTOLOAD') ?: $root.'/tools/vendor/autoload.php';
$source = new ClassLoader;
foreach (['Edufy\\Wire\\Tests' => 'packages/wire/tests', 'Edufy\\Wire' => 'packages/wire/src',
    'Edufy\\Kernel' => 'packages/kernel/src', 'Edufy\\Runtime' => 'packages/runtime/src',
    'Government' => 'modules/government/Government/src', 'Moderation' => 'modules/moderation/Moderation/src',
    'Platform' => 'modules/platform/Platform/src', 'AiCore' => 'modules/ai/AiCore/src'] as $prefix => $path) {
    $source->addPsr4($prefix.'\\', $root.'/'.$path);
}
$source->register(true);

function verifyFingerprint(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

/** Keep the wire admission/authorization/revalidation real; the runner only records the task it would queue. */
function aiPhases(Connection $db, PostgresIdempotencyRegistry $registry, string $actor, string $code): RunRequestsHandlers
{
    $db->statement('CREATE TEMP TABLE ai_tasks (id uuid, school_id uuid, operation_id uuid, initiated_by uuid, request_hash text, status text)');
    $tenant = new TenantContextResolver;
    app()->instance(TenantContext::class, $tenant);
    $principal = Mockery::mock(ActorPrincipal::class);
    $principal->allows('accountId')->andReturn($actor);
    $membership = Mockery::mock(SchoolMembershipReader::class);
    $membership->allows('inSchool')->andReturn(new SchoolMembershipData(false, false, ['teacher'], []));
    $agents = Mockery::mock(AgentRegistry::class);
    $definition = new AgentDefinition($code, AgentAutonomy::Assist, false, AgentSideEffect::Read, $code, $code,
        AgentContour::Confirmable, [], false, $code, '', true);
    $agents->allows(['all' => [$definition], 'get' => $definition]);
    $entitlements = Mockery::mock(EntitlementPort::class);
    $entitlements->allows('isAgentEnabled')->andReturn(true);
    app()->instance(EntitlementPort::class, $entitlements);
    app()->instance(RunDataAdmission::class, new RunDataAdmission(Mockery::mock(ConsentService::class),
        Mockery::mock(ErasureReviewSource::class), Mockery::mock(ProfileWriteAdmission::class), $tenant));
    $runner = Mockery::mock(AgentRunner::class);
    $runner->expects('run')->once()->andReturnUsing(static function (AgentRunRequest $run) use ($db): AgentRunHandle {
        $id = CallContext::uuid();
        $db->table('ai_tasks')->insert(['id' => $id, 'school_id' => $run->schoolId, 'operation_id' => $run->operationId,
            'initiated_by' => $run->initiatedBy, 'request_hash' => $run->requestHash(), 'status' => 'queued']);

        return new AgentRunHandle($id, 'queued');
    });

    return new RunRequestsHandlers($tenant, $principal, $membership, $agents, $runner, $registry);
}

/** Exercise the real Government prepare and replay phases with local substitutes for remote facts and Files IO. */
function reviewerPhases(Connection $db, object $envelope, string $accountId): array
{
    $db->statement('CREATE TEMP TABLE org_ministries (id uuid primary key)');
    $db->statement('CREATE TEMP TABLE idt_ministry_staff_verifications (id uuid primary key, ministry_id uuid, user_id uuid,
        status text, basis_revision int, basis_file_id uuid, prescreen_completed boolean, basis_kind text,
        basis_reference text, requested_until date)');
    $db->table('org_ministries')->insert(['id' => $envelope->scope->id]);
    $db->table('idt_ministry_staff_verifications')->insert([
        'id' => $envelope->payload->verification_id, 'ministry_id' => $envelope->scope->id, 'user_id' => CallContext::uuid(),
        'status' => 'in_review', 'basis_revision' => $envelope->expected_revision, 'basis_file_id' => CallContext::uuid(),
        'prescreen_completed' => true, 'basis_kind' => 'order', 'basis_reference' => 'test', 'requested_until' => gmdate('Y-m-d', time() + 86400),
    ]);
    $principal = Mockery::mock(ReviewerPrincipalValidator::class);
    $principal->allows('validate')->andReturn(['account_id' => $accountId, 'principal_revision' => 1, 'expires_at' => gmdate('c', time() + 3600)]);
    $accounts = Mockery::mock(AccountReader::class);
    $accounts->allows(['isPlatformAdministrator' => true, 'exists' => true]);
    $tenant = Mockery::mock(TenantContext::class);
    $tenant->allows('isPlatform')->andReturn(true);
    $policy = new MinistryVettingPolicy($accounts, $tenant);
    $admission = new ReviewerAdmission($principal, $policy, $accounts, $tenant, new SystemVettingClock);
    $prescreen = Mockery::mock(CurrentPrescreen::class);
    $prescreen->allows('current')->andReturn(['verdict' => 'allow']);
    $settings = Mockery::mock(SettingsPort::class);
    $settings->allows('resolve')->andReturn(12);
    $files = Mockery::mock(PreparedAttachments::class);
    $files->expects('prepare')->once()->andReturnUsing(static fn (VettingApprovalIntent $intent) => [
        'prepared_operation_id' => $intent->prepared_operation_id, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
    ]);
    $preparation = new ReviewerPreparation($admission, $files, new MinistryVettingGuard($settings, $accounts), $policy, $prescreen);
    $context = new ReviewerActorContext($envelope->actor_credential, 'files-test');
    $phase = static fn (OperationRequest $r) => $admission->observe($r, $context);

    return [
        static fn (OperationRequest $r, string $hash) => $preparation->prepare($r, $context, $phase($r), $hash),
        static fn (OperationRequest $r, string $hash) => $preparation->observeReplay($r, $context, $phase($r), $hash),
    ];
}

/** Use only session-local tables cloned from the migrated owners, including their actual T10 CHECK predicates. */
function verifyFingerprintDatabase(PDO $pdo, string $root): void
{
    $app = new Application($root.'/apps/government');
    $app->instance('request', Request::create('/', 'POST'));
    $capsule = new Manager;
    $capsule->addConnection(['driver' => 'pgsql', 'database' => 'postgres']);
    $db = $capsule->getConnection();
    $db->setPdo($pdo);
    $db->statement("SET TIME ZONE 'UTC'");
    $capsule->bootEloquent();
    Facade::setFacadeApplication($app);
    $app->instance('db', $capsule->getDatabaseManager());
    $app->instance(VettingOwnerFacts::class, new VettingOwnerReads);
    $version = (int) $db->selectOne("select current_setting('server_version_num') as version")->version;
    verifyFingerprint(intdiv($version, 10000) === 19, 'PostgreSQL 19 required');
    $catalog = new ContractCatalog($root.'/contracts');
    $cases = [
        ['ai.runs.request', 'ai_wire_commands', 'ai_run_request_admissions', 'school'],
        ['moderation.reports.submit', 'mod_wire_commands', 'mod_wire_admissions', 'community'],
        ['platform.policy_intents.acquire', 'platform_wire_commands', null, 'notifications'],
        ['government.vetting.approve', 'gov_vetting_commands', 'gov_vetting_approval_intents', 'identity'],
    ];
    foreach ($cases as [$operationId, $table, $admissions, $caller]) {
        $op = $catalog->operation($operationId);
        foreach (array_filter([$table, $admissions]) as $name) {
            $db->statement("CREATE TEMP TABLE {$name} (LIKE {$op->owner}.{$name} INCLUDING ALL)");
        }
        $registry = new PostgresIdempotencyRegistry($db->select(...), $pdo->inTransaction(...), $db->transaction(...), $table, $op->owner);
        $envelope = clone $op->examples['request'];
        $envelope->operation_id = CallContext::uuid();
        $json = json_encode($envelope, JSON_THROW_ON_ERROR);
        $accountId = CallContext::uuid();
        $binding = 'actor:'.$accountId;
        $app->setBasePath($root.'/apps/'.$op->owner);
        $authorize = static fn () => $binding;
        $prepare = $observe = $revalidate = null;
        $example = $op->examples['response'];
        $handle = static fn () => new HandlerResult((array) $example->data, $example->status, $example->revision);
        if ($op->owner === 'government') {
            $registry = new ReviewerCommandRegistry;
            [$prepare, $observe] = reviewerPhases($db, $envelope, $accountId);
        } elseif ($op->owner === 'platform') {
            // A retained business intent can predate its wire receipt. Re-enter the
            // production admission check with each stored receipt format.
            $db->statement('CREATE TEMP TABLE retention_policy_intents (operation_id uuid, school_id uuid,
                policy_key text, batch_hash text, caller_service text)');
            $db->table('retention_policy_intents')->insert([
                'operation_id' => $envelope->operation_id, 'school_id' => $envelope->scope->id,
                'policy_key' => $envelope->payload->policy_key, 'batch_hash' => $envelope->payload->batch_hash, 'caller_service' => $caller,
            ]);
            $tenant = new TenantContextResolver;
            $app->instance(TenantContext::class, $tenant);
            $intents = new PolicyDestructiveIntents($tenant, Mockery::mock(Platform\Contracts\SettingsPort::class),
                new SettingsCatalog($catalog), new SettingsScopeRegistry);
            $prepare = $observe = (new PolicyIntentHandlers($tenant, $intents, $registry))->prepareAcquire(...);
        } elseif ($op->owner === 'moderation') {
            $prepare = $observe = (new CommandAdmission)->admit(...);
        } elseif ($op->owner === 'ai') {
            $owner = aiPhases($db, $registry, $accountId, $envelope->payload->request->agent_code);
            $authorize = $owner->authorize(...);
            $prepare = $owner->prepare(...);
            $handle = $owner->request(...);
            // The provider performs replay observation during authorization.
            $revalidate = $owner->revalidate(...);
        }
        $calls = 0;
        $handlers = new HandlerRegistry($catalog, $op->owner);
        $handlers->bind($op->id, static function (OperationRequest $request) use ($handle, &$calls): HandlerResult {
            $calls++;

            return $handle($request);
        }, $authorize, $prepare, $revalidate, $observe);
        $token = bin2hex(random_bytes(24));
        $credentials = new CredentialStore($op->owner, [
            ['caller' => $caller, 'sha256' => hash('sha256', $token), 'operations' => [$op->id]],
        ], production: false);
        $kernel = new WireKernel($catalog, $op->owner, $credentials, $handlers, $registry,
            static fn (string $event, array $context) => fwrite(STDERR, $event.' '.json_encode($context).PHP_EOL));
        $post = static fn () => $kernel->handle('POST', $op->path, ['authorization' => 'Bearer '.$token], $json);
        $fresh = $post();
        verifyFingerprint($fresh->status === $op->successStatus, "{$op->id} fresh: ".json_encode($fresh->body));
        $versioned = $registry->find($caller, $envelope->operation_id)->inputHash;
        verifyFingerprint(preg_match('/^jcs-sha256-v1:[0-9a-f]{64}$/D', $versioned) === 1, "{$op->id} writer");
        $legacy = WireKernel::inputHash($op, json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        $receipt = $db->table('pg_temp.'.$table)->where('operation_id', $envelope->operation_id);
        $admission = $admissions === null ? null : $db->table('pg_temp.'.$admissions)->where('operation_id', $envelope->operation_id);
        $versionedAdmission = $versioned;
        $legacyAdmission = $legacy;
        if ($op->owner === 'government') {
            $versionedAdmission = 'jcs-sha256-v1:'.hash('sha256', $accountId."\0".$versioned);
            $legacyAdmission = hash('sha256', $accountId."\0".$legacy);
        }
        if ($admission !== null) {
            verifyFingerprint((clone $admission)->value('input_hash') === $versionedAdmission, "{$admissions} writer");
        }
        if ($op->owner === 'ai') {
            // Both input shapes are schema-valid and reach the same associative PHP payload.
            $envelope->payload->request->input = (object) [];
            $changed = $kernel->handle('POST', $op->path, ['authorization' => 'Bearer '.$token], json_encode($envelope, JSON_THROW_ON_ERROR));
            verifyFingerprint($changed->status === 409 && $changed->body['code'] === 'idempotency_conflict', 'JCS lost {} vs []');
        }
        // Receipt and admission versions can differ after crash recovery during rollout.
        $formats = [[$versioned, $versionedAdmission], [$legacy, $legacyAdmission]];
        if ($admission !== null) {
            $formats[] = [$versioned, $legacyAdmission];
            $formats[] = [$legacy, $versionedAdmission];
        }
        $expectedBody = json_decode(json_encode($fresh->body, JSON_THROW_ON_ERROR));
        foreach ($formats as [$stored, $storedAdmission]) {
            $receipt->update(['input_hash' => $stored]);
            $admission?->update(['input_hash' => $storedAdmission]);
            $replay = $post();
            verifyFingerprint($replay->status === $fresh->status && json_decode(json_encode($replay->body, JSON_THROW_ON_ERROR)) == $expectedBody
                && ($replay->headers['Edufy-Idempotent-Replay'] ?? null) === 'true' && $calls === 1,
                "{$op->id} replay: ".json_encode($replay->body));
            verifyFingerprint((clone $receipt)->value('input_hash') === $stored
                && ($admission === null || (clone $admission)->value('input_hash') === $storedAdmission), 'Replay rewrote custody');
        }
        if ($admission !== null) {
            $admission->update(['input_hash' => hash('sha256', 'unrelated legacy input')]);
            $conflict = $post();
            verifyFingerprint($conflict->status === 409 && $conflict->body['code'] === 'idempotency_conflict' && $calls === 1,
                "{$op->id} adopted another admission");
        }
        $count = count($formats);
        echo "PASS {$op->id} JCS write, {$count} replay format combinations, HTTP {$fresh->status}, one handler call\n";
    }
    Mockery::close();
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        $rc = (new PHPUnit)->run(['phpunit', '--no-configuration', '--do-not-record-test-run-history', '--fail-on-empty-test-suite',
            '--fail-on-skipped', '--fail-on-risky', $root.'/packages/wire/tests/CanonicalFingerprintTest.php', $root.'/packages/wire/tests/KernelTest.php']);
        if ($rc !== 0) {
            exit($rc);
        }
        $database = getenv('EDUFY_DB_DATABASE') ?: throw new RuntimeException('Set EDUFY_DB_DATABASE to a migrated disposable database.');
        $host = getenv('EDUFY_DB_HOST') ?: '127.0.0.1';
        $port = getenv('EDUFY_DB_PORT') ?: '5432';
        verifyFingerprintDatabase(new PDO("pgsql:host={$host};port={$port};dbname={$database}",
            getenv('EDUFY_DB_ADMIN_USER') ?: null, getenv('EDUFY_DB_ADMIN_PASSWORD') ?: null), $root);
    } catch (Throwable $error) {
        fwrite(STDERR, 'wire-fingerprint-compatibility: '.$error->getMessage().PHP_EOL);
        exit(1);
    }
}

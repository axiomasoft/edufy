<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Edufy\Wire\Contracts\ContractCatalog;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Reporting\ContingentExportPublisher;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovContingentExport;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Tests\Fixtures\ExportSettings;
use GuzzleHttp\Client;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Real Government, Files and Identity HTTP apps. Explicit source/configuration and scanner fixtures are named below. */
final class ContingentExportRuntimeTest extends ServiceTestCase
{
    private ?OwnerApplications $owners = null;

    private array $environment = [];

    private string $school;

    private string $account;

    private string $ministry;

    private string $credential;

    private string $filesUrl;

    private string $filesSecret;

    private WireClient $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->app->instance(SettingsPort::class, new ExportSettings);
        $accounts = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $this->account = $accounts[0];
        $this->school = (string) Str::uuid7();
        $verification = MinistryStaffVerification::factory()->approved()->create([
            'user_id' => $this->account, 'submitted_by' => $this->account, 'reviewed_by' => $accounts[1],
        ]);
        $this->ministry = $verification->ministry_id;
        MinistryStaff::factory()->create(['user_id' => $this->account, 'verification_id' => $verification->id, 'ministry_id' => $this->ministry]);
        $this->inSchool(fn () => app(ChangeSchoolJurisdiction::class)->execute($this->school, $this->ministry, $this->account, '2026-01-01'));
        // Explicit already-approved immutable source fixture, not an assertion about availability of School producers.
        $meta = ['completeness' => 'complete', 'revision' => 'sha256:'.str_repeat('a', 64),
            'as_of' => '2026-06-30T00:00:00.000+00:00', 'computed_at' => '2026-06-30T01:00:00.000+00:00', 'generation' => 1];
        $this->inSchool(fn () => GovSchoolContingentSnapshot::factory()->create([
            'school_id' => $this->school, 'ministry_id' => $this->ministry, 'snapshot_date' => '2026-06-30',
            'completeness' => 'complete', 'source_provenance' => ['contingent_counts' => $meta, 'report_counts' => $meta],
        ]));
        $this->owners = new OwnerApplications;
        // The runner already issued this process's Government runtime LOGIN; use the same one in a separate HTTP app.
        $runtimes = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR);
        $runtimes['government'] = ['username' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'password' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'database_owner' => getenv('DB_USERNAME')];
        $this->env('EDUFY_TEST_RUNTIME_APPS', json_encode($runtimes, JSON_THROW_ON_ERROR));
        $callbackSecret = bin2hex(random_bytes(24));
        $government = $this->owners->serve('government', [['caller' => 'files', 'sha256' => hash('sha256', $callbackSecret),
            'testing' => true, 'operations' => ['government.visibility.check']]]);
        $identitySecret = bin2hex(random_bytes(24));
        $identity = $this->owners->serve('identity', [['caller' => 'files', 'sha256' => hash('sha256', $identitySecret),
            'testing' => true, 'operations' => ['identity.principals.validate']]]);
        $issued = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/government-export-actor.php', ['account' => $this->account]);
        $this->assertSame('identity_runtime', $issued['login']);
        $this->credential = $issued['actor_credential'];
        $this->filesSecret = bin2hex(random_bytes(24));
        $this->filesUrl = $this->owners->serve('files', [['caller' => 'government', 'sha256' => hash('sha256', $this->filesSecret),
            'testing' => true, 'operations' => ['files.uploads.create', 'files.scans.status', 'files.attach_file.attach', 'files.downloads.authorize']]], [
                'FILES_WIRE_GOVERNMENT_URL' => $government, 'FILES_WIRE_GOVERNMENT_CREDENTIAL' => $callbackSecret,
                'FILES_WIRE_IDENTITY_URL' => $identity, 'FILES_WIRE_IDENTITY_CREDENTIAL' => $identitySecret,
            ]);
        $this->env('GOVERNMENT_FILES_URL', $this->filesUrl);
        $this->env('GOVERNMENT_FILES_CREDENTIAL', $this->filesSecret);
        $this->files = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('government', 'files', $this->filesUrl, $this->filesSecret, true));
        $this->assertFalse(class_exists('Files\\Domain\\Models\\File'));
    }

    protected function tearDown(): void
    {
        $this->owners?->stop();
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_real_pending_clean_callback_exact_binding_and_current_revocation(): void
    {
        $pending = $this->publish('release');
        $this->assertSame(['scan', 'pending'], [$pending->phase, $pending->outcome]);
        $this->assertNull($this->download($pending));
        $this->assertFalse($this->attach($pending, $pending->file_id)->ok(), 'pending scan cannot attach');
        $this->scan($pending);
        $ready = $this->publish('release');
        $this->assertSame([$pending->id, $pending->file_id, 'ready'], [$ready->id, $ready->file_id, $ready->phase]);
        $this->assertNotSame($ready->operation_ids['upload'], $ready->file_id, 'Government persists the returned UUID, not an operation-ID assumption');
        $receipt = $this->download($ready);
        $this->assertIsArray($receipt);
        $this->assertSame('clean', $receipt['scan_status']);
        $bytes = $this->getBytes($receipt['storage_key']);
        $this->assertSame(200, $bytes->getStatusCode());
        $this->assertSame($ready->sha256, hash('sha256', (string) $bytes->getBody()));
        $this->assertSame($ready->id, $this->publish('release')->id);
        $inspection = $this->inspect();
        $this->assertSame('files_runtime', $inspection['login']);
        $this->assertCount(1, $inspection['files']);
        $this->assertSame(1, $inspection['uploads']);
        $this->assertSame($ready->id, $inspection['files'][0]['object']);
        $this->assertSame([$ready->file_id, $ready->sha256, $ready->sha256],
            [$inspection['files'][0]['id'], $inspection['files'][0]['sha256'], $inspection['files'][0]['bytes_sha256']]);
        $this->recordRecovery('binding', ['government' => ['id' => $ready->id, 'file_id' => $ready->file_id,
            'sha256' => $ready->sha256, 'phase' => $ready->phase, 'operation_ids' => $ready->operation_ids], 'files' => $inspection]);
        $other = $this->publish('another-request');
        $this->scan($other);
        $this->assertFalse($this->attach($ready, $other->file_id)->ok(), 'another clean file cannot adopt this export');
        $wrong = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/government-export-actor.php',
            ['account' => json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true)[1]]);
        $this->assertFalse($this->attach($ready, $ready->file_id, $wrong['actor_credential'])->ok(), 'same-account binding');
        $this->assertFalse($this->attach($ready, $ready->file_id, 'forged')->ok());
        $this->assertSame(403, $this->getBytes($receipt['storage_key'], $wrong['actor_credential'])->getStatusCode());
        $this->assertSame(403, $this->getBytes($receipt['storage_key'], 'forged')->getStatusCode());

        // Explicit current-authority fact fixture under government_runtime; F08 vetting admission is separate.
        // Both HTTP callback and LocalMinistryAuthorization read the real revoked owner row afterwards.
        $revoke = DB::connection()->getPdo()->prepare('UPDATE idt_ministry_staff SET is_active = false, revoked_at = ? WHERE user_id = ?');
        $revoke->execute([now('UTC')->toDateString(), $this->account]);
        $this->assertNull($this->download($ready));
        $this->assertSame(403, $this->getBytes($receipt['storage_key'])->getStatusCode());
    }

    public function test_jurisdiction_revoke_denies_existing_receipt_and_new_download(): void
    {
        $export = $this->publish('jurisdiction');
        $this->scan($export);
        $export = $this->publish('jurisdiction');
        $receipt = $this->download($export);
        $this->assertIsArray($receipt);
        $other = Ministry::factory()->create()->id;
        $this->inSchool(fn () => app(ChangeSchoolJurisdiction::class)->execute($this->school, $other, $this->account, now('UTC')->toDateString()));
        $this->assertNull($this->download($export));
        $this->assertSame(403, $this->getBytes($receipt['storage_key'])->getStatusCode());
    }

    public function test_kill_after_each_external_stage_resumes_the_same_intent_and_operation_ids(): void
    {
        foreach (['upload', 'bytes', 'scan', 'attach'] as $phase) {
            $key = 'kill-'.$phase;
            if (in_array($phase, ['scan', 'attach'], true)) {
                $export = $this->publish($key);
                $this->scan($export);
            }
            $worker = $this->worker($key, $phase);
            try {
                $worker->run();
            } catch (ProcessSignaledException $error) {
                $this->assertSame(SIGKILL, $error->getProcess()->getTermSignal());
            }
            $this->assertTrue($worker->hasBeenSignaled(), $worker->getErrorOutput().$worker->getOutput());
            $export = $this->row($key);
            $this->assertSame([$phase, 'unknown'], [$export->phase, $export->outcome]);
            $ids = $export->operation_ids;
            $before = $this->inspect()['uploads'];
            $receipts = array_values(array_filter($this->recovery(['school' => $this->school])['intents'],
                fn (array $intent): bool => $intent['operation'] === $export->operation_ids['upload']));
            $this->assertCount(1, $receipts);
            $this->assertNull($this->download($export, $receipts[0]['id']), 'kill before ready cannot release bytes');
            $this->assertSame($export->id, $this->publish($key)->id, 'live lease does not duplicate work');
            $this->inSchool(fn () => GovContingentExport::query()->where('gov_contingent_exports.school_id', $this->school)->whereKey($export->id)
                ->update(['lease_until' => now()->subSecond()]));
            $resumed = $this->publish($key);
            if ($resumed->phase === 'scan') {
                $this->scan($resumed);
                $resumed = $this->publish($key);
            }
            $this->assertSame('ready', $resumed->phase);
            $this->assertSame([$export->id, $ids], [$resumed->id, $resumed->operation_ids]);
            if ($phase === 'upload') {
                $this->assertNull($export->file_id, 'lost create receipt has not yet bound a File');
                $bound = array_values(array_filter($this->inspect()['files'], fn (array $file): bool => $file['id'] === $resumed->file_id));
                $this->assertCount(1, $bound);
                $this->assertSame($resumed->sha256, $bound[0]['sha256']);
            } else {
                $this->assertSame($export->file_id, $resumed->file_id);
            }
            $this->assertSame($before, $this->inspect()['uploads']);
        }
    }

    public function test_upload_operation_is_scoped_to_authenticated_caller_across_kernels_and_processes(): void
    {
        $secrets = ['school' => bin2hex(random_bytes(24)), 'government' => bin2hex(random_bytes(24))];
        $credentials = [];
        foreach ($secrets as $caller => $secret) {
            $credentials[] = ['caller' => $caller, 'sha256' => hash('sha256', $secret), 'testing' => true, 'operations' => ['files.uploads.create']];
        }
        $evidence = [];
        foreach ([['school', 'government'], ['government', 'school']] as $order) {
            $operation = (string) Str::uuid7();
            $ids = [];
            foreach ($order as $caller) {
                $sharedBody = $order[0] === 'school';
                $payload = ['purpose' => $sharedBody || $caller === 'government' ? 'government.contingent_export' : 'school.document',
                    'content_type' => 'text/plain', 'size_bytes' => 4, 'sha256' => hash('sha256', $sharedBody ? 'same' : ($caller === 'government' ? 'govt' : 'schl'))];
                $changed = array_replace($payload, ['sha256' => hash('sha256', 'oops')]);
                $call = ['bearer' => $secrets[$caller], 'payload' => $payload];
                $input = ['school' => $this->school, 'operation' => $operation, 'calls' => [
                    $call, $call, array_replace($call, ['payload' => $changed]),
                    $call + ['new_kernel' => true], array_replace($call, ['payload' => $changed, 'new_kernel' => true]),
                ]];
                $env = ['EDUFY_TEST_WIRE_CREDENTIALS' => json_encode($credentials, JSON_THROW_ON_ERROR)];
                $first = $this->recovery($input, $env);
                $restart = $this->recovery(['school' => $this->school, 'operation' => $operation, 'calls' => [$call, array_replace($call, ['payload' => $changed])]], $env);
                $evidence[] = ['caller' => $caller, 'operation' => $operation, 'first' => $first, 'restart' => $restart];
                $this->recordRecovery('caller-namespace', $evidence);
                $this->assertSame('files_runtime', $first['login']);
                $this->assertNotSame($first['pid'], $restart['pid']);
                $this->assertSame([200, 200, 409, 200, 409], array_column($first['responses'], 'status'));
                $this->assertSame([200, 409], array_column($restart['responses'], 'status'));
                $id = $first['responses'][0]['body']['data']['result']['upload_id'];
                $this->assertTrue(Str::isUuid($id));
                foreach ([$first['responses'][1], $first['responses'][3], $restart['responses'][0]] as $replay) {
                    $this->assertSame($first['responses'][0]['body']['data'], $replay['body']['data']);
                }
                foreach ([$first['responses'][2], $first['responses'][4], $restart['responses'][1]] as $conflict) {
                    $this->assertSame('idempotency_conflict', $conflict['body']['code']);
                }
                $ids[] = $id;
            }
            $this->assertNotSame($ids[0], $ids[1]);
        }
    }

    public function test_killed_create_resumes_after_upload_expiry_as_durable_non_success_without_replacement(): void
    {
        $worker = $this->worker('expired', 'upload');
        try {
            $worker->run();
        } catch (ProcessSignaledException $error) {
            $this->assertSame(SIGKILL, $error->getProcess()->getTermSignal());
        }
        $this->assertTrue($worker->hasBeenSignaled());
        $before = $this->recovery(['school' => $this->school]);
        $export = $this->row('expired');
        $this->assertSame(['upload', 'unknown'], [$export->phase, $export->outcome]);
        $this->assertCount(1, $before['intents']);
        $this->assertSame([], $before['files']);
        $expiredAt = (new \DateTimeImmutable($before['intents'][0]['expires_at']))->modify('+1 second')->format(DATE_ATOM);
        $this->filesUrl = $this->recoveryFiles(['EDUFY_F11_CLOCK' => $expiredAt]);
        $this->inSchool(fn () => GovContingentExport::query()->where('gov_contingent_exports.school_id', $this->school)->whereKey($export->id)
            ->update(['lease_until' => now()->subSecond()]));
        $resume = $this->worker('expired', null);
        $resume->run();
        $after = $this->recovery(['school' => $this->school]);
        $this->recordRecovery('expired', ['clock' => $expiredAt, 'before' => $before, 'after' => $after,
            'resume_exit' => $resume->getExitCode(), 'resume_output' => $resume->getOutput(), 'resume_error' => $resume->getErrorOutput()]);
        $this->assertSame(0, $resume->getExitCode(), $resume->getErrorOutput());
        $rejected = $this->row('expired');
        $this->recordRecovery('expired', ['clock' => $expiredAt, 'before' => $before, 'after' => $after,
            'phase' => $rejected->phase, 'outcome' => $rejected->outcome, 'file_id' => $rejected->file_id,
            'operation_ids' => $rejected->operation_ids, 'sha256' => $rejected->sha256,
            'resume_exit' => $resume->getExitCode()]);
        $this->assertSame(['bytes', 'rejected', null, null], [$rejected->phase, $rejected->outcome, $rejected->lease_token, $rejected->lease_until]);
        $this->assertSame([$export->id, $export->operation_ids, $export->sha256], [$rejected->id, $rejected->operation_ids, $rejected->sha256]);
        $this->assertSame($before['intents'][0]['id'], $rejected->file_id);
        $this->assertSame($before['intents'], $after['intents'], 'expiry never renews or replaces the original upload');
        $this->assertSame([], $after['files']);
        $this->assertSame([], $after['jobs']);
        $receiptMigration = require dirname(__DIR__, 3).'/database/migrations/2026_10_17_000200_bind_export_upload_receipts.php';
        try {
            $receiptMigration->down();
            $this->fail('Downgrade discarded terminal expired-upload custody.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('rollback_safe', $error->getMessage());
        }
        // Even an unreachable Files owner cannot turn this terminal intent into retryable unknown or another create.
        $this->filesUrl = 'http://127.0.0.1:1';
        $again = $this->worker('expired', null);
        $again->run();
        $this->assertSame(0, $again->getExitCode(), $again->getErrorOutput());
        $this->assertSame(['bytes', 'rejected', $rejected->file_id], [$this->row('expired')->phase, $this->row('expired')->outcome, $this->row('expired')->file_id]);
        $this->assertNull($this->download($rejected));
    }

    public function test_pending_byte_retry_recovers_commit_before_enqueue_with_the_actual_files_queue(): void
    {
        $this->filesUrl = $this->recoveryFiles(['TEST_QUEUE_MODE' => 'database', 'EDUFY_F11_KILL_BEFORE_ENQUEUE' => '1']);
        $worker = $this->worker('enqueue', null);
        $worker->run();
        $this->assertNotSame(0, $worker->getExitCode(), 'Files process died after File commit, before queue insertion');
        $export = $this->row('enqueue');
        $this->assertSame(['bytes', 'unknown'], [$export->phase, $export->outcome]);
        $before = $this->recovery(['school' => $this->school]);
        $this->assertCount(1, $before['intents']);
        $this->assertCount(1, $before['files']);
        $this->assertSame(['pending', null], [$before['files'][0]['scan'], $before['files'][0]['verdict']]);
        $this->assertSame([], $before['jobs']);
        $this->filesUrl = $this->recoveryFiles(['TEST_QUEUE_MODE' => 'database']);
        $resume = $this->worker('enqueue', null);
        $resume->run();
        $this->assertSame(0, $resume->getExitCode(), $resume->getErrorOutput());
        $queued = $this->recovery(['school' => $this->school]);
        $this->assertSame($before['intents'], $queued['intents']);
        $this->assertSame($before['files'], $queued['files']);
        $this->assertCount(1, $queued['jobs']);
        $this->assertSame('files', $queued['jobs'][0]['queue']);
        $this->assertStringContainsString($export->file_id, $queued['jobs'][0]['command']);
        $worked = $this->recovery(['school' => $this->school, 'work_queue' => true], ['TEST_QUEUE_MODE' => 'database']);
        $this->recordRecovery('enqueue', ['before' => $before, 'queued' => $queued, 'worked' => $worked]);
        $this->assertSame([], $worked['jobs']);
        $this->assertSame($before['files'], $worked['files'], 'real PendingByDefaultScanner cannot invent a clean verdict');
        $resumed = $this->row('enqueue');
        $this->assertSame(['scan', 'pending', $export->operation_ids, $export->file_id], [$resumed->phase, $resumed->outcome, $resumed->operation_ids, $resumed->file_id]);
        $this->assertNull($this->download($resumed));
        $this->assertFalse($this->attach($resumed, $resumed->file_id)->ok());
    }

    public function test_receipt_binding_requires_the_live_upload_transition_and_cannot_be_replaced(): void
    {
        $worker = $this->worker('binding', 'upload');
        try {
            $worker->run();
        } catch (ProcessSignaledException $error) {
            $this->assertSame(SIGKILL, $error->getProcess()->getTermSignal());
        }
        $unbound = $this->row('binding');
        $this->assertNull($unbound->file_id);
        $receiptMigration = require dirname(__DIR__, 3).'/database/migrations/2026_10_17_000200_bind_export_upload_receipts.php';
        try {
            $receiptMigration->down();
            $this->fail('Downgrade discarded an unbound pending upload.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('rollback_safe', $error->getMessage());
        }
        $query = fn () => GovContingentExport::query()->where('gov_contingent_exports.school_id', $this->school)->whereKey($unbound->id);
        foreach ([
            ['file_id' => (string) Str::uuid7()],
            ['phase' => 'bytes', 'outcome' => 'not_applied', 'file_id' => (string) Str::uuid7(), 'lease_token' => (string) Str::uuid7()],
            ['phase' => 'bytes', 'outcome' => 'not_applied', 'file_id' => (string) Str::uuid7(), 'sha256' => str_repeat('0', 64)],
        ] as $change) {
            try {
                $this->inSchool(fn () => $query()->update($change));
                $this->fail('Invalid upload receipt transition was accepted.');
            } catch (QueryException $error) {
                $this->assertStringContainsString('immutable export intent', $error->getMessage());
            }
        }
        $this->inSchool(fn () => $query()->update(['lease_until' => now()->subSecond()]));
        try {
            $this->inSchool(fn () => $query()->update(['phase' => 'bytes', 'outcome' => 'not_applied', 'file_id' => (string) Str::uuid7()]));
            $this->fail('An expired lease bound a receipt.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('immutable export intent', $error->getMessage());
        }
        $bound = $this->publish('binding');
        $this->assertSame('scan', $bound->phase);
        $this->assertSame($this->recovery(['school' => $this->school])['intents'][0]['id'], $bound->file_id);
        foreach ([(string) Str::uuid7(), null] as $replacement) {
            try {
                $this->inSchool(fn () => $query()->update(['file_id' => $replacement, 'phase' => 'upload']));
                $this->fail('Bound receipt was changed or reset.');
            } catch (QueryException $error) {
                $this->assertStringContainsString('immutable export intent', $error->getMessage());
            }
        }
    }

    public function test_ambient_transaction_changed_body_and_pending_used_rollback_custody(): void
    {
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_17_000000_durable_contingent_exports.php';
        $receiptMigration = require dirname(__DIR__, 3).'/database/migrations/2026_10_17_000200_bind_export_upload_receipts.php';
        // Empty downgrade/up is safe, then pending and used intents must each refuse downgrade.
        OwnerRuntimeFixture::restore();
        $receiptMigration->down();
        $migration->down();
        $migration->up();
        $receiptMigration->up();
        OwnerRuntimeFixture::connect();
        try {
            DB::transaction(fn () => $this->publish('ambient'));
            $this->fail('Ambient transaction was accepted.');
        } catch (LogicException $error) {
            $this->assertStringContainsString('ambient', $error->getMessage());
        }
        $this->assertSame(0, $this->inspect()['uploads']);
        $export = $this->publish('custody');
        $this->assertSame('scan', $export->phase);
        foreach (['pending', 'used'] as $state) {
            if ($state === 'used') {
                $this->scan($export);
                $export = $this->publish('custody');
            }
            try {
                $receiptMigration->down();
                $this->fail('Receipt downgrade discarded '.$state.' custody.');
            } catch (QueryException $error) {
                $this->assertStringContainsString('rollback_safe', $error->getMessage());
            }
            try {
                $migration->down();
                $this->fail('Downgrade discarded '.$state.' custody.');
            } catch (QueryException $error) {
                $this->assertStringContainsString('custody', $error->getMessage());
            }
        }
        try {
            $this->inSchool(fn () => GovContingentExport::query()->where('gov_contingent_exports.school_id', $this->school)->whereKey($export->id)->update(['sha256' => str_repeat('0', 64)]));
            $this->fail('Immutable request body was changed.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('immutable export intent', $error->getMessage());
        }
        try {
            app(ContingentExportPublisher::class)->publish($this->school, $this->account, (string) Str::uuid7(), $this->credential, 'custody');
            $this->fail('Reused key accepted another ministry.');
        } catch (LogicException $error) {
            $this->assertStringContainsString('conflict', $error->getMessage());
        }
    }

    public function test_lost_response_after_each_real_external_stage_reuses_ids_without_another_upload(): void
    {
        foreach (['upload', 'bytes', 'scan', 'attach'] as $phase) {
            $key = 'lost-'.$phase;
            if (in_array($phase, ['scan', 'attach'], true)) {
                $export = $this->publish($key);
                $this->scan($export);
            }
            $worker = $this->worker($key, 'lost_'.$phase);
            $worker->run();
            $this->assertNotSame(0, $worker->getExitCode(), 'injected loss must fail the call');
            $export = $this->row($key);
            $this->assertSame([$phase, 'unknown', null], [$export->phase, $export->outcome, $export->lease_token]);
            $before = $this->inspect()['uploads'];
            $resumed = $this->publish($key);
            if ($resumed->phase === 'scan') {
                $this->scan($resumed);
                $resumed = $this->publish($key);
            }
            $this->assertSame(['ready', $export->id, $export->operation_ids], [$resumed->phase, $resumed->id, $resumed->operation_ids]);
            $this->assertSame($before, $this->inspect()['uploads']);
        }
    }

    public function test_concurrent_publish_and_stale_worker_cannot_overwrite_a_takeover(): void
    {
        $a = $this->worker('concurrent', null);
        $b = $this->worker('concurrent', null);
        $a->start();
        $b->start();
        $a->wait();
        $b->wait();
        $this->assertSame(0, $a->getExitCode(), $a->getOutput().$a->getErrorOutput());
        $this->assertSame(0, $b->getExitCode(), $b->getOutput().$b->getErrorOutput());
        $this->assertSame(json_decode($a->getOutput(), true)['id'], json_decode($b->getOutput(), true)['id']);
        $this->assertSame(1, $this->inspect()['uploads']);

        $stale = $this->worker('takeover', 'pause_upload');
        $stale->start();
        try {
            $stale->waitUntil(fn ($type, $output): bool => str_contains($output, 'F11 paused'));
            $export = $this->row('takeover');
            $this->inSchool(fn () => GovContingentExport::query()->where('gov_contingent_exports.school_id', $this->school)->whereKey($export->id)
                ->update(['lease_until' => now()->subSecond()]));
            $taken = $this->publish('takeover');
            $this->assertSame('scan', $taken->phase);
            $stale->signal(SIGCONT);
            $stale->wait();
            $this->assertNotSame(0, $stale->getExitCode());
            $this->assertStringContainsString('Stale export lease or phase', $stale->getOutput().$stale->getErrorOutput());
            $this->assertSame(['scan', $taken->operation_ids], [$this->row('takeover')->phase, $this->row('takeover')->operation_ids]);
        } finally {
            if ($stale->isRunning()) {
                $stale->signal(SIGKILL);
                $stale->wait();
            }
        }
    }

    public function test_fixed_snapshot_basis_excludes_later_rows_and_detects_changed_original_content(): void
    {
        $export = $this->publish('basis');
        $original = $this->inSchool(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->school)->firstOrFail());
        $this->inSchool(fn () => GovSchoolContingentSnapshot::factory()->create([
            'school_id' => $this->school, 'ministry_id' => $this->ministry, 'snapshot_date' => '2026-07-31',
            'completeness' => 'complete', 'source_provenance' => $original->source_provenance,
        ]));
        $resumed = $this->publish('basis');
        $this->assertSame([$export->id, $export->sha256, [$original->id]], [$resumed->id, $resumed->sha256, $resumed->basis_ids]);
        // Adversarial source fixture mutation: even if a source were changed outside the official annual builder,
        // it must never cause the existing intent to send different bytes under its stable upload ID.
        $this->inSchool(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->school)
            ->whereKey($original->id)->update(['students_total' => $original->students_total + 1]));
        $this->expectExceptionMessage('Export request content conflict');
        $this->publish('basis');
    }

    private function publish(string $key): GovContingentExport
    {
        return app(ContingentExportPublisher::class)->publish($this->school, $this->account, $this->ministry, $this->credential, $key);
    }

    private function row(string $key): GovContingentExport
    {
        return $this->inSchool(fn () => GovContingentExport::query()->where('gov_contingent_exports.school_id', $this->school)
            ->where('request_key', hash('sha256', $key))->firstOrFail());
    }

    private function scan(GovContingentExport $export): void
    {
        $result = $this->owners->run('files', 'modules/files/Files/tests/Fixtures/government-export.php',
            ['school' => $this->school, 'file' => $export->file_id, 'action' => 'scan_fixture']);
        $this->assertSame('files_runtime', $result['login']);
    }

    private function inspect(): array
    {
        return $this->owners->run('files', 'modules/files/Files/tests/Fixtures/government-export.php', ['school' => $this->school]);
    }

    private function recovery(array $input, array $env = []): array
    {
        return $this->owners->run('files', 'modules/files/Files/tests/Fixtures/upload-recovery.php', $input, $env);
    }

    private function recoveryFiles(array $env): string
    {
        return $this->owners->serve('files', [['caller' => 'government', 'sha256' => hash('sha256', $this->filesSecret),
            'testing' => true, 'operations' => ['files.uploads.create', 'files.scans.status']]], $env + [
                'EDUFY_TEST_PROVIDERS' => dirname(base_path(), 2).'/modules/files/Files/tests/Fixtures/UploadRecoveryProvider.php',
            ]);
    }

    private function recordRecovery(string $name, array $evidence): void
    {
        $path = dirname(base_path(), 2).'/storage/hybrid/f11-upload-recovery';
        if (! is_dir($path)) {
            mkdir($path, 0775, true);
        }
        file_put_contents($path.'/'.$name.'-'.getenv('TEST_RUN_ID').'.json', json_encode($evidence, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    private function attach(GovContingentExport $export, string $file, ?string $credential = null): WireResult
    {
        return $this->files->call('files.attach_file.attach', ['file_id' => $file, 'attachable_type' => 'contingent_export', 'attachable_id' => $export->id],
            $this->context('attach_file.attach', $credential));
    }

    private function download(GovContingentExport $export, ?string $fileId = null): ?array
    {
        $result = $this->files->call('files.downloads.authorize', ['file_id' => $fileId ?? $export->file_id, 'actor_id' => $this->account], $this->context('downloads.authorize'));
        $this->assertTrue($result->ok(), json_encode($result));

        return $result->data['result'];
    }

    private function getBytes(string $receipt, ?string $credential = null): ResponseInterface
    {
        return (new Client(['http_errors' => false]))->get($this->filesUrl.'/internal/v1/downloads/'.$receipt,
            ['headers' => ['Authorization' => 'Bearer '.$this->filesSecret, 'X-Actor-Credential' => $credential ?? $this->credential]]);
    }

    private function context(string $purpose, ?string $credential = null): CallContext
    {
        return new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'files', 'id' => $this->school, 'purpose' => $purpose], $credential ?? $this->credential);
    }

    private function worker(string $key, ?string $cut): Process
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/Fixtures/government-export-worker.php'], env: [
            'DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'),
            'EDUFY_TEST_DB_OWNER' => getenv('DB_USERNAME'),
            'GOVERNMENT_FILES_URL' => $this->filesUrl, 'GOVERNMENT_FILES_CREDENTIAL' => $this->filesSecret,
            'EDUFY_TEST_PROVIDERS' => '', 'EDUFY_TEST_APP' => base_path(),
        ], input: json_encode(['school' => $this->school, 'account' => $this->account, 'ministry' => $this->ministry,
            'credential' => $this->credential, 'key' => $key, 'cut' => $cut], JSON_THROW_ON_ERROR));
        $process->setTimeout(30);

        return $process;
    }

    private function inSchool(\Closure $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }

    private function env(string $key, string $value): void
    {
        $this->environment[$key] = getenv($key);
        putenv($key.'='.$value);
    }
}

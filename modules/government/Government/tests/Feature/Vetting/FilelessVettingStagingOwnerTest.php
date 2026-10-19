<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Vetting;

use Closure;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Government\Application\Ports\Files\ReplaceAttachments;
use Government\Application\Ports\Identity\AccountReader;
use Government\Application\Ports\Identity\PlatformAdministratorDirectory;
use Government\Contracts\MinistryVettingProcess;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Infrastructure\Clients\Files\HttpFilesReplaceAttachments;
use Government\Infrastructure\Clients\Identity\HttpIdentityAccountReader;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Trusted local actorId seam, real Government/Identity LOGINs and Identity HTTP; no applicant HTTP admission claim. */
final class FilelessVettingStagingOwnerTest extends ServiceTestCase
{
    private ?OwnerApplications $owners = null;

    private array $environment = [];

    private string $candidate;

    private string $reviewer;

    private array $basis;

    private int $filesResolutions = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->assertSame(0, DB::transactionLevel());
        [$this->reviewer, $this->candidate] = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $this->owners = new OwnerApplications;
        $runtimes = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR);
        $runtimes['government'] = ['username' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'password' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'database_owner' => getenv('DB_USERNAME')];
        $this->env('EDUFY_TEST_RUNTIME_APPS', json_encode($runtimes, JSON_THROW_ON_ERROR));
        // Owner-local fixture sets only current administrator facts. No actor credential or interactive session is issued.
        $setup = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/government-reviewer-admission.php',
            ['action' => 'setup', 'account' => $this->reviewer]);
        $this->assertSame('identity_runtime', $setup['login']);
        $bearer = bin2hex(random_bytes(24));
        $url = $this->owners->serve('identity', [['caller' => 'government', 'sha256' => hash('sha256', $bearer), 'testing' => true,
            'operations' => ['identity.account_reader.exists', 'identity.account_reader.is_platform_administrator',
                'identity.platform_administrator_directory.administrator_ids']]]);
        $this->env('GOVERNMENT_IDENTITY_URL', $url);
        $this->env('GOVERNMENT_IDENTITY_CREDENTIAL', $bearer);
        $this->env('GOVERNMENT_FILES_URL', '');
        $this->env('GOVERNMENT_FILES_CREDENTIAL', '');
        $this->assertInstanceOf(HttpIdentityAccountReader::class, app(AccountReader::class));
        $this->assertInstanceOf(HttpIdentityAccountReader::class, app(PlatformAdministratorDirectory::class));
        $this->assertInstanceOf(HttpFilesReplaceAttachments::class, app(ReplaceAttachments::class));
        // Keep the production binding. Its context and transport cannot be called without resolving the adapter.
        $this->app->resolving(ReplaceAttachments::class, function (): void {
            $this->filesResolutions++;
        });
        $this->basis = ['user_id' => $this->candidate, 'ministry_id' => Ministry::factory()->create()->id,
            'basis_kind' => 'order', 'basis_reference' => 'Fileless order', 'basis_file_id' => null,
            'requested_until' => today()->addMonth()->toDateString(), 'position' => 'Representative'];
        $this->assertFalse(class_exists('Identity\\Domain\\Models\\User'));
    }

    protected function tearDown(): void
    {
        $this->owners?->stop();
        DB::purge('fileless_probe');
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_fileless_submit_and_resubmit_commit_without_files_replacement(): void
    {
        $this->platform(function (): void {
            // These are actual Identity wire reads with the production adapters and the narrow test pair allowlist.
            $this->assertTrue(app(AccountReader::class)->exists($this->candidate));
            $this->assertTrue(app(AccountReader::class)->isPlatformAdministrator($this->reviewer));
            $this->assertContains($this->reviewer, app(PlatformAdministratorDirectory::class)->administratorIds());
            $before = $this->counts();
            $id = $this->process()->submit($this->basis, $this->candidate);
            $submitted = $this->snapshot($id);
            $this->assertSame('submitted', $submitted['status']);
            $this->assertSame(0, $submitted['basis_revision']);
            $this->assertSame($this->candidate, $submitted['submitted_by']);
            $this->assertNotNull($submitted['submitted_at']);
            $this->assertNull($submitted['basis_file_id']);
            $this->assertGreaterThan($before[0], $this->counts()[0]);
            $this->assertGreaterThan($before[1], $this->counts()[1]);
            $this->changesRequestedFixture($id);
            // Historical reviewer facts are local fixtures, not evidence of Moderation completion or approval.
            MinistryStaffVerification::query()->findOrFail($id)->update(['case_id' => CallContext::uuid(),
                'prescreen_completed' => true, 'reviewed_by' => $this->reviewer, 'basis_verified_at' => now(),
                'basis_verified_offline' => true, 'review_notes' => 'Historical fixture']);
            $changed = [...$this->basis, 'basis_reference' => 'Changed fileless order', 'position' => 'Updated position', 'basis_revision' => 99];
            $this->assertSame('submitted', $this->process()->fire('gov_vetting.resubmit', $id, $changed, $this->candidate));
            $current = $this->snapshot($id);
            $this->assertSame(1, $current['basis_revision']);
            $this->assertSame($changed['basis_reference'], $current['basis_reference']);
            $this->assertSame($changed['position'], $current['position']);
            $this->assertSame($changed['requested_until'], $current['requested_until']);
            foreach (['basis_file_id', 'request_id', 'case_id', 'reviewed_by', 'basis_verified_at', 'review_notes'] as $field) {
                $this->assertNull($current[$field], $field);
            }
            $this->assertFalse($current['prescreen_completed']);
            $this->assertFalse($current['basis_verified_offline']);
            $this->assertSame(0, $this->filesResolutions);
            $this->assertSame(0, MinistryStaff::query()->count());
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.resubmit', $id, $changed, $this->candidate));
            $this->assertSame($current, $this->snapshot($id));
        });
    }

    public function test_invalid_basis_unknown_account_forbidden_actor_and_school_scope_leave_no_effects(): void
    {
        $this->platform(function (): void {
            $before = $this->counts();
            foreach ([['basis_reference' => ' '], ['basis_kind' => 'invented'], ['basis_file_id' => 'invalid'],
                ['requested_until' => today()->subDay()->toDateString()], ['user_id' => CallContext::uuid()]] as $invalid) {
                $this->assertDenied(fn () => $this->process()->submit(array_replace($this->basis, $invalid), $this->candidate));
                $this->assertSame($before, $this->counts());
                $this->assertSame(0, MinistryStaffVerification::query()->count());
            }
            // Even the actual platform administrator has no applicant authority for another account here.
            $this->assertDenied(fn () => $this->process()->submit($this->basis, $this->reviewer));
            app(TenantContext::class)->runFor(new TenantKey('school', CallContext::uuid()), function (): void {
                $this->assertDenied(fn () => $this->process()->submit($this->basis, $this->candidate));
            });
            $this->assertSame($before, $this->counts());
            $this->assertSame(0, MinistryStaffVerification::query()->count());
            $id = $this->process()->submit($this->basis, $this->candidate);
            $this->changesRequestedFixture($id);
            $snapshot = $this->snapshot($id);
            $before = $this->counts();
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.resubmit', $id, $this->basis, $this->reviewer));
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.resubmit', $id, [...$this->basis, 'basis_reference' => ' '], $this->candidate));
            app(TenantContext::class)->runFor(new TenantKey('school', CallContext::uuid()), function () use ($id): void {
                $this->assertDenied(fn () => $this->process()->fire('gov_vetting.resubmit', $id, $this->basis, $this->candidate));
            });
            $this->assertSame($snapshot, $this->snapshot($id));
            $this->assertSame($before, $this->counts());
            $this->assertSame(0, $this->filesResolutions);
        });
    }

    public function test_identity_failure_and_ambient_transactions_refuse_before_local_effects(): void
    {
        $this->platform(function (): void {
            $before = $this->counts();
            $credential = getenv('GOVERNMENT_IDENTITY_CREDENTIAL');
            $this->env('GOVERNMENT_IDENTITY_CREDENTIAL', str_repeat('x', 48));
            $this->assertDenied(fn () => $this->process()->submit($this->basis, $this->candidate));
            $this->assertSame(0, MinistryStaffVerification::query()->count());
            $this->assertSame($before, $this->counts());
            $this->env('GOVERNMENT_IDENTITY_CREDENTIAL', $credential);
            $id = $this->process()->submit($this->basis, $this->candidate);
            $this->changesRequestedFixture($id);
            $before = $this->counts();
            $snapshot = $this->snapshot($id);
            // If owner IO ran, the invalid pair would produce CapabilityUnavailable instead of this exact guard.
            $this->env('GOVERNMENT_IDENTITY_CREDENTIAL', str_repeat('x', 48));
            foreach ([fn () => $this->process()->submit($this->basis, $this->candidate),
                fn () => $this->process()->fire('gov_vetting.resubmit', $id, $this->basis, $this->candidate)] as $command) {
                $this->assertDenied(fn () => DB::transaction($command), 'outside a caller transaction');
            }
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.resubmit', $id, $this->basis, $this->candidate));
            $this->assertSame($snapshot, $this->snapshot($id));
            $this->assertSame($before, $this->counts());
            $this->assertSame(0, $this->filesResolutions);
        });
    }

    public function test_documentary_submit_and_all_documentary_resubmit_directions_remain_fail_closed(): void
    {
        $this->platform(function (): void {
            $before = $this->counts();
            $this->assertDenied(fn () => $this->process()->submit([...$this->basis, 'basis_file_id' => CallContext::uuid()], $this->candidate),
                'Files replacement HTTP requires a call outside a transaction.');
            $this->assertSame(0, MinistryStaffVerification::query()->count());
            $this->assertSame($before, $this->counts());
            foreach ([[null, CallContext::uuid()], [CallContext::uuid(), null], [CallContext::uuid(), CallContext::uuid()]] as [$old, $new]) {
                // Existing documentary snapshots are committed owner fixtures; documentary staging is still parent OPEN.
                $id = $old === null ? $this->process()->submit($this->basis, $this->candidate)
                    : MinistryStaffVerification::factory()->create([...$this->basis, 'submitted_by' => $this->candidate,
                        'status' => 'submitted', 'basis_file_id' => $old])->id;
                $this->changesRequestedFixture($id);
                $snapshot = $this->snapshot($id);
                $before = $this->counts();
                $resolutions = $this->filesResolutions;
                $this->assertDenied(fn () => $this->process()->fire('gov_vetting.resubmit', $id,
                    [...$this->basis, 'basis_reference' => 'Documentary change', 'basis_file_id' => $new], $this->candidate),
                    'Files replacement HTTP requires a call outside a transaction.');
                $this->assertSame($resolutions + 1, $this->filesResolutions);
                $this->assertSame($snapshot, $this->snapshot($id));
                $this->assertSame($before, $this->counts());
                $this->process()->fire('gov_vetting.withdraw', $id, [], $this->candidate);
            }
            $this->assertSame(0, MinistryStaff::query()->count());
        });
    }

    public function test_local_publication_failure_rolls_back_fileless_submit_and_resubmit(): void
    {
        $this->platform(function (): void {
            $real = app(EventBus::class);
            $events = $this->createMock(EventBus::class);
            $events->method('publish')->willReturnCallback(function ($event) use ($real): never {
                $this->assertGreaterThan(0, DB::transactionLevel());
                $real->publish($event);
                throw new RuntimeException('Fileless fixture failure after durable publication');
            });
            $before = $this->counts();
            $this->app->instance(EventBus::class, $events);
            $this->assertDenied(fn () => $this->process()->submit($this->basis, $this->candidate), 'Fileless fixture failure');
            $this->assertSame(0, MinistryStaffVerification::query()->count());
            $this->assertSame($before, $this->counts());
            $this->app->instance(EventBus::class, $real);
            $id = $this->process()->submit($this->basis, $this->candidate);
            $this->changesRequestedFixture($id);
            $snapshot = $this->snapshot($id);
            $before = $this->counts();
            $this->app->instance(EventBus::class, $events);
            $changed = [...$this->basis, 'basis_reference' => 'Rolled back fileless order'];
            $this->assertDenied(fn () => $this->process()->fire('gov_vetting.resubmit', $id, $changed, $this->candidate), 'Fileless fixture failure');
            $this->assertSame($snapshot, $this->snapshot($id));
            $this->assertSame($before, $this->counts());
            $this->assertSame(0, MinistryStaff::query()->count());
            $this->assertSame(0, $this->filesResolutions);
            $this->app->instance(EventBus::class, $real);
            $this->assertSame('submitted', $this->process()->fire('gov_vetting.resubmit', $id, $changed, $this->candidate));
            $this->assertSame(1, $this->snapshot($id)['basis_revision']);
        });
    }

    public function test_independent_runtime_commands_serialize_duplicate_submit_and_competing_resubmit(): void
    {
        $this->platform(function (): void {
            $before = $this->counts();
            $submitted = $this->race('submit');
            $id = $submitted['result'];
            $this->assertSame(1, MinistryStaffVerification::query()->count());
            $afterSubmit = $this->counts();
            $this->assertSame(1, $afterSubmit[0] - $before[0]);
            // Verification event, two addressed notifications, and the existing owner.audit.recorded event.
            $this->assertSame(4, $afterSubmit[1] - $before[1]);
            $this->changesRequestedFixture($id);
            $before = $this->counts();
            $resubmitted = $this->race('resubmit', $id);
            $this->assertSame('submitted', $resubmitted['result']);
            $snapshot = $this->snapshot($id);
            $this->assertSame(1, $snapshot['basis_revision']);
            $this->assertSame('Concurrent fileless order', $snapshot['basis_reference']);
            $this->assertNull($snapshot['request_id']);
            $this->assertSame(1, MinistryStaffVerification::query()->count());
            $afterResubmit = $this->counts();
            $this->assertSame(1, $afterResubmit[0] - $before[0]);
            $this->assertSame(4, $afterResubmit[1] - $before[1]);
            $this->assertSame(0, MinistryStaff::query()->count());
        });
    }

    /** Barrier is after both owner observations and before the first serialization lock, in separate PHP processes. */
    private function race(string $command, ?string $id = null): array
    {
        $root = dirname(base_path(), 2);
        $code = <<<'PHP'
require $argv[1].'/tools/testing/OwnerApplications.php';
\Edufy\Tools\Testing\OwnerApplications::boot('government');
$input = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
$login = \Illuminate\Support\Facades\DB::selectOne('SELECT session_user AS login')->login;
$ready = false;
\Illuminate\Support\Facades\DB::connection()->beforeExecuting(function ($sql) use ($input, $login, &$ready): void {
    $lock = $input['command'] === 'submit' ? str_contains($sql, 'pg_advisory_xact_lock') : str_contains(strtolower($sql), 'for update');
    if ($lock && ! $ready) {
        $ready = true;
        echo json_encode(['ready' => $login])."\n";
        flush();
        if (trim(fgets(STDIN)) !== 'go') { throw new \RuntimeException('Missing race barrier release'); }
    }
});
try {
    $result = app(\Edufy\Kernel\Tenancy\TenantContext::class)->runFor(\Edufy\Kernel\Tenancy\TenantKey::platform(), function () use ($input) {
        $process = app(\Government\Contracts\MinistryVettingProcess::class);
        return $input['command'] === 'submit' ? $process->submit($input['basis'], $input['actor'])
            : $process->fire('gov_vetting.resubmit', $input['id'], $input['basis'], $input['actor']);
    });
    echo json_encode(['outcome' => 'committed', 'result' => $result])."\n";
} catch (\LogicException|\RuntimeException $error) {
    echo json_encode(['outcome' => 'denied', 'reason' => $error->getMessage()])."\n";
}
PHP;
        $runtime = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR)['government'];
        $input = ['command' => $command, 'id' => $id, 'basis' => [...$this->basis, 'basis_reference' => 'Concurrent fileless order'], 'actor' => $this->candidate];
        $workers = [];
        try {
            for ($i = 0; $i < 2; $i++) {
                $stream = new InputStream;
                $process = new Process([PHP_BINARY, '-r', $code, $root, json_encode($input, JSON_THROW_ON_ERROR)], $root,
                    ['EDUFY_TEST_APP' => $root.'/apps/government', 'EDUFY_TEST_PROVIDERS' => '', 'EDUFY_TEST_DATABASE' => 'guarded',
                        'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'], 'DB_SCHEMA' => 'government',
                        'EDUFY_TEST_DB_OWNER' => $runtime['database_owner'],
                        'GOVERNMENT_IDENTITY_URL' => getenv('GOVERNMENT_IDENTITY_URL'),
                        'GOVERNMENT_IDENTITY_CREDENTIAL' => getenv('GOVERNMENT_IDENTITY_CREDENTIAL'),
                        'GOVERNMENT_FILES_URL' => '', 'GOVERNMENT_FILES_CREDENTIAL' => '']);
                $process->setTimeout(30);
                $process->setInput($stream);
                $process->start();
                $workers[] = [$process, $stream];
            }
            foreach ($workers as [$process]) {
                // Poll buffered output: waitUntil can consume an already emitted marker before installing its callback.
                $deadline = microtime(true) + 10;
                while (! str_contains($process->getOutput(), '"ready"') && $process->isRunning() && microtime(true) < $deadline) {
                    usleep(1000);
                }
                $this->assertStringContainsString('"ready":"government_runtime"', $process->getOutput(),
                    'Worker did not reach observed snapshot barrier: '.$process->getOutput().$process->getErrorOutput());
            }
            foreach ($workers as [, $stream]) {
                $stream->write("go\n");
                $stream->close();
            }
            $outcomes = [];
            foreach ($workers as [$process]) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                $lines = explode("\n", trim($process->getOutput()));
                $outcomes[] = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
            }
            $committed = array_values(array_filter($outcomes, fn ($r) => $r['outcome'] === 'committed'));
            $denied = array_values(array_filter($outcomes, fn ($r) => $r['outcome'] === 'denied'));
            $this->assertCount(1, $committed, json_encode($outcomes));
            $this->assertCount(1, $denied, json_encode($outcomes));
            $this->assertStringContainsString($command === 'submit' ? 'nonterminal verification already exists' : 'changed after owner observation: basis_revision', $denied[0]['reason']);

            return $committed[0];
        } finally {
            foreach ($workers as [$process, $stream]) {
                $stream->close();
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
    }

    /** Named local FSM setup only: no call to Moderation and no claim about current human review. */
    private function changesRequestedFixture(string $id): void
    {
        $machines = app(StateMachinePort::class);
        $generation = CallContext::uuid();
        $this->assertSame('prescreen', $machines->fire(edge: 'gov_vetting.start_prescreen', subjectType: 'gov_vetting', subjectId: $id,
            payload: ['request_id' => $generation]));
        $revision = MinistryStaffVerification::query()->findOrFail($id)->basis_revision;
        $this->assertSame('changes_requested', $machines->fire(edge: 'gov_vetting.prescreen_reject', subjectType: 'gov_vetting', subjectId: $id,
            payload: ['verdict' => 'reject', '_expected_request_id' => $generation, '_expected_basis_revision' => $revision]));
    }

    private function snapshot(string $id): array
    {
        config()->set('database.connections.fileless_probe', config('database.connections.pgsql'));
        $probe = DB::connection('fileless_probe');
        try {
            $this->assertSame('government_runtime', $probe->selectOne('SELECT session_user AS login')->login);
            $this->assertSame(0, $probe->transactionLevel());

            return MinistryStaffVerification::on('fileless_probe')->findOrFail($id)->attributesToArray();
        } finally {
            DB::purge('fileless_probe');
        }
    }

    private function counts(): array
    {
        return array_map(function (string $table): int {
            $model = new class extends Model {};

            $query = $model->setTable($table)->newQuery();

            return $table === 'carrier_audit'
                ? $query->whereNull($table.'.school_id')->count()
                : $query->where('origin_scope_type', 'platform')->whereNull('origin_scope_id')->count();
        }, ['carrier_audit', 'carrier_outbox']);
    }

    private function process(): MinistryVettingProcess
    {
        return app(MinistryVettingProcess::class);
    }

    private function platform(Closure $run): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), operation: $run);
    }

    private function assertDenied(Closure $run, ?string $message = null): void
    {
        try {
            $run();
        } catch (LogicException|RuntimeException $error) {
            if ($message !== null) {
                $this->assertStringContainsString($message, $error->getMessage());
            } else {
                $this->addToAssertionCount(1);
            }

            return;
        }
        $this->fail('Expected fileless vetting command to be denied.');
    }

    private function env(string $key, string $value): void
    {
        if (! array_key_exists($key, $this->environment)) {
            $this->environment[$key] = getenv($key);
        }
        putenv($key.'='.$value);
    }
}

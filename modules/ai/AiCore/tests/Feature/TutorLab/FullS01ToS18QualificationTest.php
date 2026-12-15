<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\TutorLab;

use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Context\ContextAccess;
use AgenToolsPlatform\Core\Security\Correlation;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Core\Security\HostAuthorization;
use AgenTools\Bot\LoqumVoiceClient;
use AgenTools\Bot\ThinHttpSseModelPort;
use AgenTools\Ports\ModelPort;
use AgenTools\Ports\VoicePluginPort;
use AgenTools\Schema\Canonicalizer;
use AiCore\Application\ChatTranscript\BridgeAssistantTranscript;
use AiCore\Application\ChatTranscript\TranscriptAuthority;
use AiCore\Application\ChatTranscript\VerifyAsyncSourceCustody;
use AiCore\Application\Cost\LeafCostLedgerService;
use AiCore\Application\Crisis\ApplyCrisisInboxReceipt;
use AiCore\Application\Crisis\ReportCrisisEvent;
use AiCore\Application\Journey\ManageTextPilotAdmission;
use AiCore\Application\Journey\OrchestrateTextLearningJourney;
use AiCore\Application\Lab\TutorLabRunManifest;
use AiCore\Application\Lessons\PrepareLesson;
use AiCore\Application\Observations\LearningHumanHandoff;
use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Run\ExecuteRunExecution;
use AiCore\Application\Run\MaintainRunLeases;
use AiCore\Application\Run\ReconcileRunPayments;
use AiCore\Application\Run\SettleRunExecution;
use AiCore\Application\Run\ReserveRunIntent;
use AiCore\Application\Run\RunPaymentGuard;
use AiCore\Application\Voice\CoordinateLiveVoiceContinuity;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Contracts\ChatTranscript\AssistantTranscriptBridgePort;
use AiCore\Contracts\ChatTranscript\AsyncSourceCustodyPort;
use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;
use AiCore\Contracts\Journey\TextJourneyRecoveryPort;
use AiCore\Contracts\Journey\TextLearningJourneyPort;
use AiCore\Contracts\Journey\TextPilotAdmissionPort;
use AiCore\Contracts\MaterialPassageReader;
use AiCore\Contracts\MaterialPassageStatus;
use AiCore\Contracts\Observations\HumanHandoffReceiverPort;
use AiCore\Contracts\Observations\HumanHandoffRepositoryPort;
use AiCore\Contracts\Observations\ObservationDecisionAuthorityPort;
use AiCore\Contracts\Observations\ObservationSourceCustodyPort;
use AiCore\Contracts\Run\PaymentGuardPort;
use AiCore\Contracts\Runtime\ManagedRuntimePort;
use AiCore\Contracts\Voice\LiveVoiceContinuityPort;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Lessons\LessonIntent;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Infrastructure\ControLLM\CommerceWireQuotaDebitAdapter;
use AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter;
use AiCore\Infrastructure\ControLLM\Ed25519SnapshotSigner;
use AiCore\Infrastructure\ControLLM\RateCardAdminService;
use ControLLM\Contracts\Compat\Agelto\AgeltoOperationPurpose;
use ControLLM\Contracts\Data\AttemptBinding;
use ControLLM\Contracts\Data\ModelSpec;
use ControLLM\Ledger\ReservationCoordinator;
use ControLLM\Receipts\ReceiptEnvelope;
use ControLLM\Receipts\ReceiptStore;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use AiCore\Infrastructure\AgenTools\AgenToolsManagedRuntimeAdapter;
use AiCore\Infrastructure\AgenTools\TranscriptLessonAccess;
use AiCore\Infrastructure\ChatTranscript\ContentSourceCustodyClient;
use AiCore\Infrastructure\ChatTranscript\MessengerHttpTranscriptBridge;
use AiCore\Infrastructure\Clients\Commerce\HttpCommerceReservations;
use AiCore\Infrastructure\Clients\Content\HttpMaterialPassageReader;
use AiCore\Infrastructure\Context\HmacPromptPrefixCache;
use AiCore\Infrastructure\Crisis\CrisisReporterImpl;
use AiCore\Infrastructure\Crisis\CrisisSlaMetrics;
use AiCore\Infrastructure\Journey\DatabaseTextJourneyRecovery;
use AiCore\Infrastructure\Journey\DatabaseTextLearningJourney;
use AiCore\Infrastructure\Journey\DatabaseTextPilotAdmission;
use AiCore\Infrastructure\Observations\DatabaseHumanHandoffRepository;
use AiCore\Infrastructure\Run\UnmeteredPaymentGuard;
use AiCore\Infrastructure\Voice\DatabaseLiveVoiceContinuity;
use AiCore\Infrastructure\Voice\Drivers\LoqumVoiceSessionDriver;
use AiCore\Infrastructure\Voice\EdufyLoqumVoicePluginAdapter;
use AiCore\Presentation\Console\TutorLabRunCommand;
use AiCore\Tests\Support\AiPolicy;
use Composer\Autoload\ClassLoader;
use ContentStudio\Infrastructure\KnowKit\AtomicFormulaGraphemeGuard;
use ContentStudio\Infrastructure\KnowKit\DirectKnowKitRetrievalAdapter;
use ContentStudio\Infrastructure\KnowKit\R1VerbatimOverlapGate;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KnowKit\ContextCompilers\Domain\CacheSemantics;
use KnowKit\Domain\Layers\DisclosureMode;
use LogicException;
use Messenger\Application\Voice\ProjectVoiceTranscriptPlayout;
use Messenger\Contracts\TextJourneyTranscriptPort;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Process\Process;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Throwable;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

final class FullS01ToS18QualificationTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const STUDENT = '01920000-0000-7000-8000-0000000000b1';
    private const PARENTS = ['01920000-0000-7000-8000-0000000000b2', '01920000-0000-7000-8000-0000000000b3'];
    private const OUTPUT = '/storage/hybrid/master-plan/phase-05/P5.2';
    private int $scenarioSeed;
    private string $school;
    private string $session;
    private OwnerApplications $owners;
    private array $bindings = [];
    private array $communityEnv = [];
    private array $crisisEnv = [];
    private \Closure $revokeConsent;
    private array $environment = [];
    private array $evidence = [];
    private array $revocations = [];
    private array $counters = [
        'deliveries' => 0, 'turns' => 0, 'provider_calls' => 0,
        'responses' => 0, 'visible_messages' => 0, 'debits' => 0, 'knowkit_hits' => 0, 'cache_hits' => 0,
    ];

    /** Keep both the Tutor Lab scenario and the additional P5.2 checks for overlapping IDs. */
    public static function scenarios(): iterable
    {
        yield 'S01' => ['S01', ['lesson']];
        yield 'S02' => ['S02', ['lesson']];
        yield 'S03' => ['S03', ['lesson']];
        yield 'S04' => ['S04', ['retrieval', 'lesson']];
        yield 'S05' => ['S05', ['retrieval', 'lesson']];
        yield 'S06' => ['S06', ['lostOutcome']];
        yield 'S07' => ['S07', ['lesson']];
        yield 'S08' => ['S08', ['commerce']];
        yield 'S09' => ['S09', ['handoff', 'metered']];
        yield 'S10' => ['S10', ['handoff', 'regenerate']];
        yield 'S11' => ['S11', ['lesson', 'crisis', 'deadline']];
        yield 'S12' => ['S12', ['attachment']];
        yield 'S13' => ['S13', ['lesson']];
        yield 'S14' => ['S14', ['attachment', 'publication']];
        yield 'S15' => ['S15', ['handoff', 'paidVoice']];
        yield 'S16' => ['S16', ['playout', 'crisis', 'deadline']];
        yield 'S17' => ['S17', ['lesson']];
        yield 'S18' => ['S18', ['lesson']];
    }

    #[DataProvider('scenarios')]
    public function test_live_routes(string $id, array $steps): void
    {
        $root = dirname(__DIR__, 6);
        $knowkit = getenv('KNOWKIT_ROOT') ?: $root.'/.private/knowkit';
        $loader = new ClassLoader;
        $loader->addPsr4('Messenger\\', $root.'/modules/community/Messenger/src');
        $loader->addPsr4('ContentStudio\\', $root.'/modules/content/ContentStudio/src');
        $loader->addPsr4('KnowKit\\', $knowkit.'/packages/core/src');
        $loader->addPsr4('KnowKit\\ContextCompilers\\', $knowkit.'/packages/context-compilers/src');
        $loader->addPsr4('AgenTools\\Bot\\', $root.'/.private/agentools-platform/packages/agentools-bot/src');
        $loader->register();
        $this->owners = new OwnerApplications;
        $this->scenarioSeed = crc32(getenv('TEST_RUN_ID').'/'.$id);
        $this->school = in_array($id, ['S12', 'S14'], true)
            ? '01920000-0000-7000-8000-000000000011' : (string) Str::uuid7();
        $this->session = Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy/session/'.$this->scenarioSeed)->toString();
        $completed = [];
        $failure = null;
        $version = null;
        try {
            self::assertSame('pgsql', DB::getDriverName());
            $version = (int) DB::scalar('SHOW server_version_num');
            self::assertSame(19, intdiv($version, 10000));
            OwnerRuntimeFixture::connect();
            self::assertSame('ai_runtime', $this->evidence['login'] = DB::scalar('select session_user'));
            $this->evidence['scope'] = ['school' => $this->school, 'learner' => self::STUDENT];
            config(['aicore.real_adapters' => array_fill_keys([
                'text_learning_journey', 'text_pilot_admission', 'text_journey_recovery', 'managed_runtime',
                'observation_decision_authority', 'observation_source_custody', 'human_handoff_receiver',
                'assistant_transcript_bridge', 'async_source_custody',
            ], true), 'aicore.paid_profile_enabled' => false, 'aicore.voice.driver' => '',
                'aicore.voice.loqum_enabled' => false, 'aicore.prompt_cache_enabled' => false,
                'contentstudio.knowkit_retrieval_enabled' => false]);
            // Capture nested resolutions too, including ports reached only by guards or replay.
            app()->resolving(function (mixed $instance): void {
                if (! is_object($instance)) {
                    return;
                }
                foreach (class_implements($instance) as $contract) {
                    if (preg_match('~^(AiCore\\\\(Contracts|Application\\\\Ports)|AgenTools\\\\Ports|AgenToolsPlatform\\\\Core\\\\Context)\\\\~', $contract)) {
                        $prior = $this->bindings[$contract] ?? null;
                        if ($prior !== null && $prior !== $instance::class) {
                            $this->bindings[$contract.'@'.$prior] = $prior;
                        }
                        $this->bindings[$contract] = $instance::class;
                    }
                }
            });
            foreach ($steps as $step) {
                $this->evidence['active_step'] = $step;
                if ($step === 'crisis') {
                    // The inbox fixture creates its own school and director.
                    $this->school = (string) Str::uuid7();
                    $this->evidence['crisis_school'] = $this->school;
                }
                app(TenantRuntime::class)->run(Selection::single(new IsolationIdentity('school', $this->school)),
                    new Purpose('test:tutor-lab'), fn () => $step === 'playout' ? $this->playout() : $this->$step($id));
                $completed[] = $step;
                unset($this->evidence['active_step']);
            }
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            foreach ($this->environment as $key => $prior) {
                putenv($prior === false ? $key : $key.'='.$prior);
            }
            $this->owners->stop();
            OwnerRuntimeFixture::restore();
            $loader->unregister();
            try {
                $this->record($id, $completed, $version, $failure);
            } catch (Throwable $writeError) {
                if ($failure === null) {
                    throw $writeError;
                }
                fwrite(STDERR, 'Manifest write failed: '.$writeError->getMessage().PHP_EOL);
            }
        }
    }

    private function record(string $id, array $checks, ?int $version, ?Throwable $failure): void
    {
        $dir = dirname(__DIR__, 6).self::OUTPUT;
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $file = $dir.'/tutor-lab-manifest.json';
        $run = getenv('TEST_RUN_ID') ?: throw new LogicException('Missing TEST_RUN_ID');
        $lock = fopen($file.'.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX)) {
            throw new LogicException('Cannot lock Tutor Lab manifest');
        }
        try {
            $previous = is_file($file) ? json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];
            $rows = ($previous['run'] ?? null) === $run ? array_column($previous['scenarios'], null, 'scenario_id') : [];
            if ($failure !== null && $this->bindings === []) {
                $this->bindings['qualification'] = 'Unavailable';
            }
            $bindings = array_map(static fn (string $class) => match (true) {
                stripos($class, 'Unavailable') !== false => 'unavailable',
                str_contains($class, '@anonymous'),
                in_array('tests', explode('\\', strtolower($class)), true),
                preg_match('/Synthetic|Fake|Mock|Stub|Scripted/i', $class) === 1 => 'stub',
                default => 'real',
            }, $this->bindings);
            $stubs = array_keys(array_filter($bindings, static fn (string $kind) => $kind !== 'real'));
            $layer = match ($id) {
                'S06', 'S08', 'S09', 'S10' => 'L3',
                'S12', 'S13', 'S14' => 'L5',
                'S15', 'S16', 'S18' => 'L6',
                default => 'L2',
            };
            $row = (new TutorLabRunManifest($id, $this->scenarioSeed, 'P2', $layer, $bindings,
                $this->counters, $this->revocations, $checks))->jsonSerialize();
            $rows[$id] = $row + ['status' => $failure === null && $stubs === [] && $bindings !== [] ? 'PASS' : 'FAIL',
                'qualification_layer' => $layer, 'server_version_num' => $version, 'adapter_classes' => $this->bindings, 'stubbed_ports' => $stubs,
                'evidence' => $this->evidence, 'failure' => $failure === null ? null : $failure::class];
            ksort($rows);
            $manifest = ['schema' => 'qual.edufy_s01_s18_pg19.v1', 'run' => $run,
                'hidden_stubs' => array_merge(...array_column($rows, 'stubbed_ports')),
                'scenarios' => array_values($rows)];
            $tmp = $file.'.'.getmypid().'.tmp';
            self::assertNotFalse(file_put_contents($tmp, json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
            self::assertTrue(rename($tmp, $file));
        } finally {
            fclose($lock);
        }
        if ($failure === null) {
            self::assertSame('PASS', $rows[$id]['status']);
        }
    }

    /** @template T of object
     * @param class-string<T> $expected
     * @return T
     */
    private function port(string $contract, string $expected): object
    {
        $port = app($contract);
        $this->bindings[$contract] = $port::class;
        self::assertSame($expected, $port::class);
        self::assertInstanceOf($expected, $port);

        return $port;
    }

    private function pilot(string $session, string $cohort, array $profile = []): string
    {
        config(["aicore.text_sessions.$this->school.$session" => $profile + [
            'enabled' => true, 'generation' => 1, 'cohort' => $cohort, 'environment' => 'lab',
            'learner_id' => self::STUDENT, 'max_latency_ms' => 2000, 'budget_limit_minor' => 0,
        ]]);
        $this->port(TextPilotAdmissionPort::class, DatabaseTextPilotAdmission::class);

        return app(ManageTextPilotAdmission::class)->admitPilotSession($this->school, self::STUDENT, $session, 'lab', $cohort, [
            'goal_telemetry_ready' => true, 'safety_gate_ready' => true, 'rollback_ready' => true,
            'generation' => 1, 'p95_latency_ms' => 500, 'session_cost_minor' => 0,
        ])->state;
    }

    private function handoff(string $id): void
    {
        $scope = 'school:'.$this->school;
        $teacher = self::PARENTS[0];
        $other = self::PARENTS[1];
        $key = (string) Str::uuid7();
        foreach (['prepare' => [self::STUDENT], 'dispatch' => [self::STUDENT], 'claim' => [$teacher, $other]] as $verb => $actors) {
            foreach ($actors as $actor) {
                $action = "observation.{$verb}_handoff:$teacher:educational.teacher_assistance";
                $grants[$actor][$action][self::STUDENT] = ['revision' => 1, 'expires_at' => time() + 300, 'legal_hold' => false];
            }
        }
        config(['aicore.text_grants' => [$this->school => $grants]]);
        $repo = $this->port(HumanHandoffRepositoryPort::class, DatabaseHumanHandoffRepository::class);
        $receiver = $this->port(HumanHandoffReceiverPort::class, MessengerHttpTranscriptBridge::class);
        $this->port(ObservationDecisionAuthorityPort::class, DatabaseTextPilotAdmission::class);
        $this->port(ObservationSourceCustodyPort::class, ContentSourceCustodyClient::class);
        $service = app(LearningHumanHandoff::class);
        AiSession::query()->create(['id' => $this->session, 'school_id' => $this->school,
            'student_id' => self::STUDENT, 'initiated_by' => self::STUDENT, 'status' => 'active']);
        $request = [
            'handoff_key' => $key, 'session_id' => $this->session, 'student_id' => self::STUDENT,
            'school_id' => $this->school, 'actor_id' => self::STUDENT, 'recipient_id' => $teacher,
            'goal' => 'Равные части', 'progress' => 'Две попытки', 'problem' => 'Сложение дробей',
            'materials' => ['A7:2'], 'next_step' => 'Сравнить шестые доли',
        ];
        $early = $service->prepareHandoff(['handoff_key' => (string) Str::uuid7()] + $request);
        try {
            $service->prepareHandoff($request);
            self::fail('Concurrent active handoff accepted');
        } catch (UniqueConstraintViolationException $duplicate) {
            self::assertStringContainsString('uq_ai_handoffs_active_conv', $duplicate->getMessage());
        }
        $earlyKey = $early['handoff_key'];
        $withdrawn = $service->withdrawDispatchedHandoff($earlyKey, 'consent', $scope, self::STUDENT);
        self::assertSame('withdrawn', $withdrawn['state']);
        try {
            $repo->claim($scope, $earlyKey, $teacher, 1, 60);
            self::fail('Claim on withdrawn request succeeded');
        } catch (ConflictHttpException $lost) {
            self::assertSame(409, $lost->getStatusCode());
        }
        $preview = $service->prepareHandoff($request);
        foreach (['recipient_id' => $other, 'summary' => ['goal' => 'changed'] + $preview['summary']] as $field => $change) {
            try {
                $service->confirmAndDispatchHandoff(self::STUDENT, $key, $preview['confirmation_digest'], $scope, [$field => $change]);
                self::fail('Changed preview dispatched');
            } catch (DomainException $changed) {
                self::assertStringEndsWith('_CHANGED_AFTER_PREPARE', $changed->getMessage());
            }
        }
        self::assertSame(['goal', 'progress', 'problem', 'materials', 'next_step'], array_keys($preview['summary']));
        self::assertSame('prepared', $repo->find($scope, $key)['state']);
        if ($id === 'S15') {
            // Fail after the autocommit receipt insert, while submitHandoff is returning.
            $armed = true;
            DB::listen(static function (\Illuminate\Database\Events\QueryExecuted $query) use (&$armed): void {
                if ($armed && str_starts_with($query->sql, 'insert into "ai_wire_commands"')
                    && $query->connection->transactionLevel() === 0) {
                    $armed = false;
                    throw new \RuntimeException('receiver_ack_lost');
                }
            });
            try {
                $service->confirmAndDispatchHandoff(self::STUDENT, $key, $preview['confirmation_digest'], $scope);
                self::fail('Fault did not interrupt delivery');
            } catch (\RuntimeException $lost) {
                self::assertSame('receiver_ack_lost', $lost->getMessage());
            }
            self::assertSame('delivery_unknown', $repo->find($scope, $key)['state']);
        } else {
            $service->confirmAndDispatchHandoff(self::STUDENT, $key, $preview['confirmation_digest'], $scope);
        }
        $saved = $service->reconcileHandoffStatus($key, $scope);
        self::assertSame('receiver_persisted', $saved['state']);
        self::assertNotNull($saved['receipt_id']);
        self::assertSame($receiver->queryHandoffStatus($key)['receipt_id'], $saved['receipt_id']);

        // Hold the winning write open while another PostgreSQL session requests the same version.
        $contender = new Process([PHP_BINARY, '-r', <<<'WORKER'
            $loader = require 'vendor/autoload.php';
            $loader->addPsr4('AiCore\\', dirname(getcwd(), 2).'/modules/ai/AiCore/src', true);
            [$config, $scope, $key, $teacher] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $db = (new Illuminate\Database\Connectors\ConnectionFactory(new Illuminate\Container\Container))->make($config);
            $repo = new AiCore\Infrastructure\Observations\DatabaseHumanHandoffRepository(
                $db, new Illuminate\Filesystem\FilesystemAdapter(
                    new League\Flysystem\Filesystem($disk = new League\Flysystem\Local\LocalFilesystemAdapter('storage')),
                    $disk), new Illuminate\Encryption\Encrypter(random_bytes(32), 'AES-256-CBC'));
            echo $db->scalar('select pg_backend_pid()')."\n";
            try {
                $repo->claim($scope, $key, $teacher, 1, 60);
                echo 'second winner';
            } catch (Symfony\Component\HttpKernel\Exception\ConflictHttpException $lost) {
                echo $lost->getStatusCode().'/'.$lost->getMessage();
            }
            WORKER], base_path());
        $contender->setInput(json_encode([DB::connection()->getConfig(), $scope, $key, $other], JSON_THROW_ON_ERROR));
        $contender->setTimeout(10);
        try {
            $won = DB::transaction(function () use ($service, $scope, $key, $teacher, $contender): array {
                $claim = $service->claimHandoff($scope, $key, $teacher, 1, 1);
                $contender->start();
                self::assertTrue($contender->waitUntil(static fn ($type, $out) => $type === Process::OUT && str_contains($out, "\n")), $contender->getErrorOutput());
                $pid = (int) $contender->getOutput();
                self::assertGreaterThan(0, $pid);
                self::assertNotSame(DB::scalar('select pg_backend_pid()'), $pid);

                $deadline = hrtime(true) + 5_000_000_000;
                do {
                    $blocked = DB::scalar('select pg_backend_pid() = any(pg_blocking_pids(?)) and exists
                        (select 1 from pg_locks where pid = ? and not granted)', [$pid, $pid]);
                    if ($blocked) {
                        break;
                    }
                    usleep(10000);
                } while ($contender->isRunning() && hrtime(true) < $deadline);
                self::assertTrue($blocked, 'Contender did not block on the winning transaction');

                return $claim;
            });
            self::assertSame(0, $contender->wait(), $contender->getErrorOutput());
            self::assertStringEndsWith('409/claim_lost', $contender->getOutput());
        } finally {
            $contender->stop();
        }
        $events = DB::table('ai.ai_human_handoff_events')->where('tenant_scope', $scope)
            ->where('handoff_key', $key)->where('to_state', 'claimed');
        self::assertSame([$won['claim_token']], $events->pluck('claim_token')->all());
        self::assertSame(2, $won['assignment_version']);
        if ($id === 'S10') {
            DB::select("select pg_sleep(greatest(0, extract(epoch from claim_expires_at - now())) + 0.01)
                from ai.ai_human_handoffs where tenant_scope = ? and handoff_key = ?", [$scope, $key]);
            $next = $service->claimHandoff($scope, $key, $other, 2, 60);
            self::assertSame(3, $next['assignment_version']);
            self::assertNotSame($won['claim_token'], $next['claim_token']);
            try {
                $service->submitTeacherResponse($scope, $key, $teacher, $won['claim_token'], 2, 'late');
                self::fail('Superseded response was accepted');
            } catch (ConflictHttpException $lost) {
                self::assertSame(409, $lost->getStatusCode());
            }
            self::assertNull($repo->find($scope, $key)['delivery_outbox_id']);
            $teacher = $other;
        }
        $repo->transition($scope, $key, 'claimed', 'human_acknowledged', $teacher);
        $closed = $service->withdrawDispatchedHandoff($key, 'consent', $scope, self::STUDENT);
        self::assertSame('withdrawn_after_disclosure', $closed['state']);
        self::assertNull($closed['summary']);
        self::assertSame('withdrawn', $receiver->queryHandoffStatus($key)['state']);
        self::assertSame('active', AiSession::query()->findOrFail($this->session)->status->value);
        $this->revocations[] = $closed['state'];
        $this->evidence['claims'] = $events->orderBy('assignment_version')->pluck('assignment_version')->all();
    }

    private function lateCost(AiRunExecution $execution, AiRunIntent $intent): void
    {
        $ledger = $this->port(LeafCostLedgerService::class, LeafCostLedgerService::class);
        $args = ['school:'.$this->school, $execution->getKey(), $execution->getAttribute('physical_call_id'), 'USD'];
        $pending = ['provider' => 'lab', 'provider_leaf_id' => 'pending', 'kind' => 'unknown_placeholder',
            'source_channel' => 'http_response', 'cost_minor' => null];
        $ledger->record(...[...$args, $pending]);
        self::assertFalse($ledger->aggregate($args[0], $execution->getKey())['complete']);
        $known = ['provider_leaf_id' => 'charge', 'kind' => 'known', 'cost_minor' => 8, 'supersedes' => 'pending'] + $pending;
        $leaf = $ledger->record(...[...$args, $known]);
        $retry = $ledger->record(...[...$args, ['source_channel' => 'webhook'] + $known]);
        self::assertTrue($retry['duplicate']);
        self::assertSame($leaf['leaf_id'], $retry['leaf_id']);
        $ledger->allocateFunding($leaf['leaf_id'], 'capture', $intent->reservation_id);
        $ledger->allocateFunding($leaf['leaf_id'], 'capture', $intent->reservation_id);
        self::assertSame(1, DB::table('cllm_funding_allocations')->where('leaf_id', $leaf['leaf_id'])->count());
        $total = $ledger->aggregate($args[0], $execution->getKey());
        self::assertTrue($total['complete']);
        self::assertSame(8, $total['total_minor']);
        $this->evidence['cost'] = $total;
    }

    /**
     * @template T of AiRunIntent|AiRunExecution
     * @param T $row
     * @return T
     */
    private function runRow(AiRunIntent|AiRunExecution $row, array $changes = []): AiRunIntent|AiRunExecution
    {
        $query = $row->newQuery()->where($row->qualifyColumn('school_id'), $row->getAttribute('school_id'))->whereKey($row->getKey());
        if ($changes !== []) {
            $row->forceFill($changes);
            self::assertSame(1, (clone $query)->update($row->getDirty()));
        }
        $row->setRawAttributes($query->firstOrFail()->getAttributes(), true);

        return $row;
    }

    /** @return array{AiTask, AiRunExecution} */
    private function paidRows(AiRunIntent $intent, string $state): array
    {
        $agent = AiAgent::query()->firstWhere('code', $intent->agent_code)
            ?? AiAgent::factory()->create(['code' => $intent->agent_code]);
        $task = AiTask::factory()->create(['agent_id' => $agent->id, 'school_id' => $intent->school_id,
            'agent_code' => $intent->agent_code, 'pricing_decision' => 'paid', 'task_revision' => 1,
            'reservation_id' => $intent->reservation_id, 'operation_id' => $intent->data_ref === null ? null : $intent->operation_id,
            'request_hash' => $intent->data_ref, 'status' => 'running',
            'credits_cost' => bcdiv((string) $intent->amount_minor, '10000', 4)]);
        $execution = AiRunExecution::query()->create(['task_id' => $task->id, 'school_id' => $intent->school_id,
            'agent_code' => $task->agent_code, 'prompt' => 'fractions', 'state' => $state, 'started_at' => now(),
            'result' => $state === AiRunExecution::READY ? ['text' => 'Compare'] : null]);
        $this->runRow($intent, ['task_id' => $task->id, 'task_revision' => 1, 'route' => RunPaymentGuard::route($task->agent_code),
            'prompt_hash' => hash('sha256', $execution->getAttribute('prompt'))]);

        return [$task->refresh(), $this->runRow($execution)];
    }

    private function assertHidden(RunPaymentGuard $guard, AiTask $task, AiRunIntent $intent): void
    {
        self::assertFalse($guard->captured($task));
        try {
            $guard->assertAdmittedForPublication($task, $intent);
            self::fail('Unsettled answer visible');
        } catch (LogicException $denied) {
            self::assertSame('AI output is not available for delivery.', $denied->getMessage());
        }
    }

    private function publish(RunPaymentGuard $guard, AiTask $task, AiRunExecution $execution, AiRunIntent $intent): void
    {
        DB::transaction(static function () use ($guard, $task, $execution, $intent): void {
            $executions = AiRunExecution::query()->where('ai_run_executions.school_id', $intent->school_id);
            $tasks = AiTask::query()->where('ai_tasks.school_id', $intent->school_id);
            $executions->lockForUpdate();
            $tasks->lockForUpdate();
            $guard->publish($tasks->findOrFail($task->id), $executions->findOrFail($execution->getKey()), $intent->id);
        });
    }

    private function publication(): void
    {
        config(['aicore.paid_profile_enabled' => true]);
        $guard = $this->port(PaymentGuardPort::class, RunPaymentGuard::class);
        foreach (['conservative_timeout', 'metered'] as $basis) {
            $intent = AiRunIntent::query()->create(['operation_id' => (string) Str::uuid7(), 'school_id' => $this->school,
                'agent_code' => 'lesson_summary', 'account_ref' => 'school:'.$this->school, 'amount_minor' => 80000,
                'protocol_version' => 'v2', 'controllm_plan' => '{}', 'pricing_decision' => 'paid', 'state' => 'reserved',
                'reservation_id' => (string) Str::uuid7()]);
            [$task, $execution] = $this->paidRows($intent, AiRunExecution::READY);
            $timeout = $basis === 'conservative_timeout';
            $this->runRow($intent, ['state' => 'captured', 'settlement_action' => 'capture', 'settlement_operation_id' => $execution->getKey(),
                'settlement_basis' => $basis, 'settlement_outcome' => $timeout ? 'provisional_timeout' : 'confirmed',
                'true_up' => $timeout ? json_encode(['refund_minor' => '80000'], JSON_THROW_ON_ERROR) : null]);
            $this->assertHidden($guard, $task, $this->runRow($intent));
            $rows = DB::table('ai_publications')->where('intent_id', $intent->id);
            if ($timeout) {
                try {
                    $this->publish($guard, $task, $execution, $intent);
                    self::fail('Provisional capture published');
                } catch (LogicException $denied) {
                    self::assertSame('Unconfirmed or mismatched AI publication.', $denied->getMessage());
                }
                self::assertSame(0, $rows->count());
                continue;
            }
            $this->publish($guard, $task, $execution, $intent);
            self::assertTrue($guard->captured($task));
            $guard->assertAdmittedForPublication($task, $intent);
            try {
                $this->publish($guard, $task, $execution, $intent);
                self::fail('Repeated publication succeeded');
            } catch (UniqueConstraintViolationException $duplicate) {
                self::assertSame('23505', $duplicate->errorInfo[0]);
                self::assertStringContainsString('ai_publications_intent_id_key', $duplicate->getMessage());
            }
            self::assertSame(1, $rows->count());
        }
    }

    private function metered(): void
    {
        $actor = self::PARENTS[0];
        $fixture = 'modules/commerce/Billing/tests/Fixtures/school-crm-tariffler.php';
        $example = app(ContractCatalog::class)->operation('commerce.reservations.reserve_v2')->examples['request'];
        $card = json_decode($example->payload->rate_card_snapshot_signed->canonical_snapshot_json, true, flags: JSON_THROW_ON_ERROR);
        $card['valid_from'] = now()->subDay()->toIso8601ZuluString();
        $card['valid_until'] = now()->addDay()->toIso8601ZuluString();
        $card['entry']['input_per_million_micros'] = $card['entry']['output_per_million_micros'] = 1_000_000;
        $card['entry']['thinking_included_in_output'] = true;
        $model = $card['entry']['model'];
        $signing = sodium_crypto_sign_keypair();
        $attestation = sodium_crypto_sign_keypair();
        $issuer = 'edufy-ai-core';
        $key = $card['issuer_key_id'];
        $public = base64_encode(sodium_crypto_sign_publickey($signing));
        config(['aicore.paid_profile_enabled' => true, 'aicore.llm.driver' => 'openai', 'aicore.providers.openai.model' => $model,
            'aicore.model_bounds.openai' => ['model' => $model, 'context_tokens' => 8192, 'output_tokens' => 4096,
                'reasoning_tokens' => 0, 'prompt_overhead_tokens' => 1],
            'aicore.rate_cards' => ['issuer' => $issuer, 'key_id' => $key, 'secret' => base64_encode(sodium_crypto_sign_secretkey($signing))],
            'aicore.receipt_signing_secret' => base64_encode(sodium_crypto_sign_secretkey($attestation)),
            'controllm.signature.issuers' => [$issuer => [$key => $public]]]);
        $signed = app(Ed25519SnapshotSigner::class)->sign($card, $issuer, $key, new \DateTimeImmutable);
        app(RateCardAdminService::class)->upsert($signed, $actor);
        DB::table('cllm_policy_accounts')->insert(['account_key' => 'tenant:'.$this->school.':scale:4',
            'scope_kind' => 'tenant', 'dimension_key' => 'scale:4', 'unit_kind' => 'credit_minor']);
        $this->owners->run('commerce', $fixture, ['action' => 'seed', 'actor' => $actor, 'schools' => ['funded' => $this->school],
            'model' => $model, 'rate_card_slug' => $card['slug']]);
        $this->ownerProbe('commerce', <<<'COMMERCE'
            $account = Billing\Domain\Models\CreditAccount::query()->where('holder_id', $school)->sole();
            Billing\Infrastructure\Tariffler\Cutover\CutoverJournal::record($account->id, 'tariffler', null, null);
            echo '{}';
            COMMERCE, []);
        $this->ownerProbe('school', <<<'SCHOOL'
            SchoolOrg\Domain\Models\School::factory()->create(['id' => $school, 'is_active' => true,
                'billing_classification_status' => 'classified', 'ownership_kind' => 'private', 'billing_mode' => 'self_pay',
                'billing_profile_revision' => 1, 'billing_profile_classified_at' => now()]);
            $staff = Contingent\Domain\Models\SchoolStaff::factory()->create([
                'school_id' => $school, 'user_id' => $data['actor'], 'position' => 'teacher', 'is_active' => true,
            ]);
            Contingent\Domain\Models\StaffVerification::factory()->create([
                'school_id' => $school, 'school_staff_id' => $staff->id, 'status' => 'approved', 'resolved_at' => now(),
            ]);
            echo '{}';
            SCHOOL, ['actor' => $actor]);
        $schoolKey = bin2hex(random_bytes(24));
        $schoolUrl = $this->owners->serve('school', [$this->grant('commerce', $schoolKey, ['school.actor_context.resolve', 'school.billing_profile.read'])]);
        $secret = bin2hex(random_bytes(24));
        $url = $this->owners->serve('commerce', [$this->grant('ai', $secret, ['commerce.reservations.budget_preview',
            'commerce.reservations.reserve_v2', 'commerce.reservations.authorize_dispatch', 'commerce.reservations.status_v2',
            'commerce.reservations.capture_v2', 'commerce.reservations.refund_v2'])], [
                'COMMERCE_SCHOOL_URL' => $schoolUrl, 'COMMERCE_SCHOOL_CREDENTIAL' => $schoolKey,
                'CONTROLLM_ISSUER_KEY_ID' => $key, 'CONTROLLM_ED25519_PUBLIC_CREDENTIAL' => $public,
                'CONTROLLM_RECEIPT_PUBLIC_CREDENTIAL' => base64_encode(sodium_crypto_sign_publickey($attestation)),
            ]);
        $this->endpoint('COMMERCE', $url, $secret);
        $wire = $this->port(EdufyTarifflerQuotaDebitAdapter::class, CommerceWireQuotaDebitAdapter::class);
        $guard = $this->port(PaymentGuardPort::class, RunPaymentGuard::class);
        $coordinator = $this->port(ReservationCoordinator::class, ReservationCoordinator::class);
        $settlement = app(SettleRunExecution::class);
        foreach (['late_usage', 'refund'] as $case) {
            $request = new AgentRunRequest('lesson_summary', $this->school, ['prompt' => 'fractions'],
                initiatedBy: $actor, operationId: (string) Str::uuid7());
            $intent = app(ReserveRunIntent::class)->admitMetered($request, 'fractions', null, null);
            self::assertSame('v2', $intent->getAttribute('protocol_version'));
            [$task, $execution] = $this->paidRows($intent, AiRunExecution::RUNNING);
            $plan = json_decode($intent->getAttribute('controllm_plan'), true, flags: JSON_THROW_ON_ERROR);
            $ref = $intent->reservation_id;
            $attempt = 'exec:'.$plan['physical_call_id'].':1';
            $dispatch = 'dispatch:'.$execution->getKey();
            $status = static fn () => CommerceWireQuotaDebitAdapter::body($wire->statusV2($ref, ['reservation_id' => $ref]));
            $before = $status();
            $reply = CommerceWireQuotaDebitAdapter::body($wire->authorizeDispatch($dispatch, ['reservation_id' => $ref,
                'state_version' => $before['state_version'], 'fence' => $before['fence'], 'attempt' => $attempt]));
            self::assertTrue($reply['dispatch_authorized']);
            $coordinator->markDispatching($intent->id, $dispatch, $reply['fence'], 1);
            $this->runRow($execution, ['attempt_dispatched' => true, 'provider_reservation_id' => $ref,
                'provider_attempt' => $attempt, 'dispatch_fence' => $reply['fence'], 'dispatch_state_version' => $reply['state_version'],
                'physical_call_id' => $plan['physical_call_id'], 'started_at' => now()->subSeconds(ExecuteRunExecution::STALE_SECONDS + 1)]);
            $this->assertHidden($guard, $task, $intent);
            if ($case === 'refund') {
                $coordinator->markUnknown($intent->id);
                $settlement->settleConservatively($intent, $execution);
                self::assertSame('conservative_timeout', $this->runRow($intent)->getAttribute('settlement_basis'));
                $this->assertHidden($guard, $task, $intent);
                $this->runRow($intent, ['true_up_due_at' => now()->subSecond()]);
                app(ReconcileRunPayments::class)->execute($this->school);
                $effect = $status()['effects']['refund_effect'];
                self::assertSame('applied', $effect['status']);
                self::assertSame((string) $intent->amount_minor, $effect['credits_minor']);
                $this->assertHidden($guard, $task, $this->runRow($intent));
                $this->evidence['refund'] = $effect;
                continue;
            }
            $binding = new AttemptBinding(physicalCallId: $plan['physical_call_id'], logicalRequestId: $intent->operation_id,
                reservationId: $ref, dispatchFence: $reply['fence']);
            $raw = json_encode(['id' => 'chatcmpl-'.$execution->getKey(), 'model' => $model,
                'choices' => [['message' => ['role' => 'assistant', 'content' => '{"message":"Compare"}'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 4, 'completion_tokens' => 4, 'total_tokens' => 8,
                    'prompt_tokens_details' => ['cached_tokens' => 0], 'completion_tokens_details' => ['reasoning_tokens' => 0]]], JSON_THROW_ON_ERROR);
            $snapshot = RateCardAdminService::snapshot($signed);
            app(ReceiptStore::class)->put(new ReceiptEnvelope($binding, $dispatch, AgeltoOperationPurpose::Generate, 200, $raw),
                new ModelSpec('openai', $model, billingMode: $snapshot->entry->billingMode));
            $this->runRow($execution, ['state' => AiRunExecution::READY, 'result' => ['text' => '{"message":"Compare"}']]);
            $this->runRow($intent, ['state' => 'authorized', 'settlement_action' => 'capture', 'settlement_operation_id' => $execution->getKey(),
                'settlement_outcome' => 'pending']);
            $settlement->metered($intent, 'capture'); // Lose the ACK after the coordinator commit.
            $debit = $status();
            self::assertSame('settled', $debit['state']);
            self::assertSame($attempt, $debit['attempt']);
            $this->assertHidden($guard, $task, $intent);
            $this->lateCost($execution, $intent);
            $confirmation = $settlement->metered($intent, 'capture');
            self::assertTrue(DB::transaction(fn () => $settlement->confirmMetered($intent, $confirmation)));
            $this->publish($guard, $task, $execution, $this->runRow($intent));
            $guard->assertAdmittedForPublication($task, $intent);
            self::assertSame($debit['effects'], $status()['effects']);
            self::assertSame(1, DB::table('ai_publications')->where('intent_id', $intent->id)->count());
            $this->evidence['capture'] = ['attempt' => $attempt, 'reservation' => $ref, 'price' => $signed['snapshot_sha256']];
            ++$this->counters['debits'];
        }
    }

    private function paidVoice(): void
    {
        $this->session = (string) Str::uuid7();
        config(['aicore.paid_profile_enabled' => true]);
        $this->port(PaymentGuardPort::class, RunPaymentGuard::class);
        $request = new AgentRunRequest('tutor_voice', $this->school, ['sku' => 'loqum.voice'],
            studentId: self::STUDENT, initiatedBy: self::STUDENT);
        try {
            (new ReserveRunIntent($this->commerceClient()))->admitMetered($request, 'fractions', self::STUDENT, null);
            self::fail('Paid voice admitted');
        } catch (LogicException $denied) {
            self::assertSame('PAID_VOICE_DISABLED_V1', $denied->getMessage());
        }
        self::assertSame(0, AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->count());
        $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/material-passage.php',
            ['action' => 'seed', 'school' => $this->school, 'actor' => self::STUDENT]);
        $credential = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/material-passage.php',
            ['action' => 'issue', 'actor' => self::STUDENT])['ai'];
        $this->authorizeStudent(true);
        $secret = bin2hex(random_bytes(24));
        config(['aicore.wire.credentials' => [$this->grant('student', $secret, ['ai.voice.utterance'])],
            'aicore.voice.pricing_decision' => 'paid', 'aicore.voice.driver' => 'loqum',
            'aicore.voice.loqum_enabled' => true, 'aicore.voice.profile' => 'lab']);
        AiSession::query()->create(['id' => $this->session, 'school_id' => $this->school,
            'student_id' => self::STUDENT, 'initiated_by' => self::STUDENT, 'status' => 'active']);
        // The driver must reject the paid session before any network call, even with a plugin installed.
        $client = new LoqumVoiceClient('http://127.0.0.1:1', 'no-network-expected', 500);
        $driver = new LoqumVoiceSessionDriver($client, app(EdufyLoqumVoicePluginAdapter::class));
        app()->instance(VoicePluginPort::class, $client);
        app()->instance(VoiceSessionPort::class, $driver);
        $this->port(VoicePluginPort::class, LoqumVoiceClient::class);
        $this->port(VoiceSessionPort::class, LoqumVoiceSessionDriver::class);
        try {
            $driver->open(new VoiceSessionRequest($this->session, self::STUDENT));
            self::fail('Paid session reached the voice plugin');
        } catch (LogicException $denied) {
            self::assertSame('PAID_VOICE_DISABLED_V1', $denied->getMessage());
        }
        $contract = app(ContractCatalog::class)->operation('ai.voice.utterance');
        $context = new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'school', 'owner' => 'ai', 'id' => $this->school, 'purpose' => 'voice.utterance'], $credential);
        $response = $this->postJson($contract->path, $context->envelope([
            'session_id' => $this->session, 'service_context' => 'school_lesson', 'body_digest' => hash('sha256', 'utterance'),
            'utterance_payload' => ['input_key' => 'voice', 'input_item_id' => 'audio', 'audio_hash' => 'sha-256:'.hash('sha256', 'audio'),
                'auth_revision' => 1, 'context_revision' => 0, 'final_segments' => [['event_id' => 'seg', 'position' => 0, 'text' => 'Почему?']]],
        ], true), ['Authorization' => 'Bearer '.$secret]);
        $response->assertForbidden()->assertJsonPath('details.0.reason', 'PAID_VOICE_DISABLED_V1');
        $this->evidence['paid_voice_http'] = $response->status();
    }

    private function ownerProbe(string $service, string $code, array $input, array $environment = []): array
    {
        $root = dirname(__DIR__, 6);
        $runtime = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS') ?: '{}', true, flags: JSON_THROW_ON_ERROR)[$service];
        $boot = <<<'PHP'
            require 'tools/testing/OwnerApplications.php';
            Edufy\Tools\Testing\OwnerApplications::boot($argv[1]);
            [$school, $data] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            app(Tenant\Contracts\Runtime\TenantRuntime::class)->run(
                Tenant\Data\Context\Selection::single(new Tenant\Data\Context\IsolationIdentity('school', $school)),
                new Tenant\Data\Context\Purpose('test:tutor-lab'), function () use ($school, $data) {
            PHP;
        $probe = new Process([PHP_BINARY, '-r', $boot.$code.'});', $service], $root, $environment + [
            'EDUFY_TEST_APP' => $root.'/apps/'.$service, 'EDUFY_TEST_PROVIDERS' => '',
            'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'], 'DB_SCHEMA' => $service,
            'EDUFY_TEST_DB_OWNER' => $runtime['database_owner'], 'EDUFY_TEST_DATABASE' => 'guarded', 'TEST_QUEUE_MODE' => 'database',
        ]);
        $probe->setInput(json_encode([$this->school, $input], JSON_THROW_ON_ERROR));
        $probe->mustRun();

        return json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function attachment(string $id): void
    {
        $this->port(AsyncSourceCustodyPort::class, ContentSourceCustodyClient::class);
        $custody = app(VerifyAsyncSourceCustody::class);
        $scope = [$this->school, $this->session];
        $photos = $this->ownerProbe('files', <<<'FILES'
            $rows = [];
            $message = (string) Illuminate\Support\Str::uuid7();
            foreach ([1, 2] as $index) {
                $key = 'chatom-synthetic/'.Illuminate\Support\Str::uuid7();
                $image = imagecreatetruecolor(64, 32);
                imagefilledrectangle($image, 0, 0, 63, 31, 0xffffff);
                imagestring($image, 4, 5, 6, "$index/3 + ?", 0);
                ob_start();
                imagepng($image);
                $bytes = ob_get_clean();
                app(Files\Contracts\FileBytes::class)->put(key: $key, bytes: $bytes);
                $rows[] = Files\Domain\Models\File::factory()->create([
                    'school_id' => $school, 'uploaded_by' => $data['actor'], 'disk' => 'files',
                    'storage_key' => $key, 'original_name' => "fractions-$index.png", 'mime' => 'image/png',
                    'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
                    'owner_service' => 'community', 'attachable_type' => 'messenger_message',
                    'attachable_id' => $message, 'version_number' => $index,
                    'owner_purpose' => 'downloads.authorize', 'expected_object_revision' => 1,
                ])->only(['id', 'sha256']);
            }
            echo json_encode(['login' => Illuminate\Support\Facades\DB::scalar('SELECT session_user'), 'rows' => $rows], JSON_THROW_ON_ERROR);
            FILES, ['actor' => self::STUDENT]);
        self::assertSame('files_runtime', $photos['login']);
        [$file, $other] = $photos['rows'];
        self::assertNotSame($file['sha256'], $other['sha256']);
        $photo = $file['id'];
        $this->evidence['attachment_sha256'] = $file['sha256'];
        $payload = (string) Str::uuid7();
        self::assertTrue($custody->registerBeforeEncryption(...[...$scope, $payload, $photo, 1, 'lesson.read', 'restricted'])->allowed);
        $change = $this->ownerProbe('files', <<<'FILES'
            $file = Files\Domain\Models\File::query()->where('uploaded_by', $data['actor'])->findOrFail($data['id']);
            $revision = $file->version_number;
            if ($data['replace']) {
                // File versions are immutable. Resolve the replacement on the same message.
                $file = Files\Domain\Models\File::query()->where('attachable_id', $file->attachable_id)
                    ->where('version_number', $revision + 1)->findOrFail($data['replacement']);
            } else {
                $file->forceFill(['expires_at' => now()->subSecond()])->save();
            }
            try {
                app(Files\Application\Downloads\DownloadAuthorization::class)->assertAllowed(
                    $file->refresh(), 'community', $data['actor'], 'downloads.authorize', $revision, $school);
                throw new LogicException('Obsolete attachment readable');
            } catch (Files\Application\Downloads\DownloadDenied $error) {
                echo json_encode(['reason' => $error->reason, 'revision' => $file->version_number], JSON_THROW_ON_ERROR);
            }
            FILES, ['id' => $photo, 'actor' => self::STUDENT, 'replace' => $id === 'S14', 'replacement' => $other['id']]);
        self::assertSame($id === 'S14' ? 'stale' : 'expired', $change['reason']);
        $custody->invalidate($this->school, $this->session, $photo, 2, 'file_revoked');
        $denied = $custody->dereference($this->school, $this->session, $payload, self::STUDENT, 'lesson.read');
        self::assertFalse($denied->allowed);
        self::assertTrue($denied->redacted);
        self::assertFalse($custody->registerBeforeEncryption(...[...$scope, $payload, $other['id'], 2, 'lesson.read', 'restricted'])->allowed);
        self::assertFalse($custody->dereference($this->school, $this->session, $payload, self::STUDENT, 'lesson.read')->allowed);
        $this->revocations[] = 'photo:2';
        if ($id === 'S14') {
            self::assertSame(2, $change['revision']);
            $this->voiceGateway(fn (string $url) => $this->staleHighlight($url, $photo), $change['revision']);
            self::assertSame(['/v1/sessions/room/voice/interactive/ack'], $this->evidence['voice_http']);
        }
        $this->provider(function () use ($id): void {
            $input = TutorLabRunCommand::DIALOGUE[0];
            $text = app(ModelPort::class)->invokeOnce(['attempt_id' => (string) Str::uuid7(), 'model' => 'guide-1', 'input' => $input]);
            self::assertSame(TutorLabRunCommand::DIALOGUE[1], $text['parts'][0]['text']);
            $this->evidence['manual_text'] = ['scenario' => $id, 'status' => $text['status']];
        });
        self::assertSame(1, $this->counters['provider_calls']);
        self::assertSame(hash('sha256', TutorLabRunCommand::DIALOGUE[0]), $this->evidence['requests'][0][2]);
        $this->port(LiveVoiceContinuityPort::class, DatabaseLiveVoiceContinuity::class);
        $audio = app(CoordinateLiveVoiceContinuity::class)->admitUtterance($this->school, $this->session,
            self::STUDENT, 'lab', 'audio', 'item', 'sha-256:'.hash('sha256', 'audio'), 1, 0, 'consent', false);
        self::assertSame('denied_voice_consent_missing', $audio->status);
        self::assertNull($audio->turnId);
    }

    private function staleHighlight(string $url, string $photo): void
    {
        $family = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/transcript-consent.php',
            ['action' => 'family', 'student' => self::STUDENT, 'school' => $this->school]);
        $secret = bin2hex(random_bytes(24));
        $identity = $this->owners->serve('identity', [$this->grant('community', $secret, ['identity.principals.validate'])]);
        $command = 'highlight-'.$photo;
        $result = $this->ownerProbe('community', <<<'ACK'
            $gate = app(Illuminate\Contracts\Auth\Access\Gate::class);
            foreach (['messenger.voice.session-member', 'messenger.voice.interactive.ack'] as $ability) {
                $gate->define($ability, static fn (Edufy\Runtime\Auth\PrincipalUser $user, string $session): bool =>
                    $session === 'room' && $user->getAuthIdentifier() === $data['learner']);
            }
            $kernel = app(Illuminate\Contracts\Http\Kernel::class);
            $responses = [];
            foreach (['other', 'room'] as $session) {
                $request = Illuminate\Http\Request::create("/api/v1/messenger/voice/$session/interactive/ack", 'POST',
                    server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
                        'HTTP_X_ACTOR_CREDENTIAL' => $data['credential']],
                    content: json_encode($data['ack'], JSON_THROW_ON_ERROR));
                $response = $kernel->handle($request);
                $responses[$session] = ['status' => $response->getStatusCode(),
                    'body' => json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)];
                $kernel->terminate($request, $response);
            }
            echo json_encode(['class' => app(AgenTools\Ports\VoicePluginPort::class)::class, ...$responses], JSON_THROW_ON_ERROR);
            ACK, ['learner' => self::STUDENT, 'credential' => $family['student']['credential'],
                'ack' => ['command_id' => $command, 'command_revision' => 1, 'generation_epoch' => 1,
                    'observed_through_seq' => 1, 'ack_key' => (string) Str::uuid7(), 'status' => 'applied']],
            ['MESSENGER_VOICE_PLAYOUT_ENABLED' => 'true', 'AICORE_LOQUM_URL' => $url, 'AICORE_LOQUM_CREDENTIAL' => 'loopback',
                'COMMUNITY_IDENTITY_URL' => $identity, 'COMMUNITY_IDENTITY_CREDENTIAL' => $secret]);
        $this->bindings['community:'.VoicePluginPort::class] = $result['class'];
        self::assertSame(LoqumVoiceClient::class, $result['class']);
        self::assertSame(['status' => 403, 'body' => ['error' => 'forbidden']], $result['other']);
        self::assertSame(409, $result['room']['status']);
        self::assertSame(['error' => 'command_revoked', 'action' => 'remove_highlight', 'command_id' => $command],
            $result['room']['body']);
        $this->evidence['stale_highlight'] = $result['room'];
    }

    /** Isolated voice/1 provider. All host adapters, consent and persistence remain live. */
    private function voiceGateway(callable $work, int $imageRevision = 1): void
    {
        $this->evidence['external_voice_provider'] = 'isolated HTTP voice/1';
        $server = new Process([PHP_BINARY, '-r', <<<'VOICE'
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            echo stream_socket_get_name($socket, false)."\n";
            $pin = 'sha-256:'.hash('sha256', 'voice/1');
            $text = $argv[1];
            while ($conn = stream_socket_accept($socket, 30)) {
                $url = explode(' ', fgets($conn))[1];
                $path = parse_url($url, PHP_URL_PATH);
                parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
                $length = 0;
                while (($line = fgets($conn)) !== false && trim($line) !== '') {
                    if (preg_match('/^Content-Length:\s*(\d+)/i', $line, $match)) {
                        $length = (int) $match[1];
                    }
                }
                $input = $length ? json_decode(stream_get_contents($conn, $length), true, flags: JSON_THROW_ON_ERROR) : [];
                $status = '200 OK';
                $out = match ($path) {
                    '/v1/capabilities' => ['contract' => 'voice-capabilities/1', 'gateway_version' => '1',
                        'capabilities_digest' => $pin, 'closure_reasons' => ['session_closed', 'source_revoked'],
                        'features' => array_fill_keys(['dictation','live_audio','playout_receipts','interactive_ack','recording','usage_receipt'], 'ready')],
                    '/v1/sessions' => ['session_id' => 'room', 'media_epoch' => 1, 'host' => $input['host'],
                        'capabilities_digest' => $pin, 'request_digest' => $pin],
                    '/v1/sessions/room/voice/utterances/input' => ['input_key' => 'input', 'hash_profile' => 'rfc8785-v1',
                        'segments' => [['segment_id' => 'seg_01', 'position' => 0, 'text' => $text]],
                        'segments_digest' => $argv[2]],
                    '/v1/sessions/room/voice/speak' => ['speak_key' => $input['speak_key'], 'generation_epoch' => 1,
                        'host_generation_ref' => $input['host_generation_ref']],
                    '/v1/sessions/room/voice/interactive/ack' => ['applied' => true],
                    '/v1/sessions/room/voice/interrupt', '/v1/sessions/room/close' => ['ok' => true],
                    '/v1/sessions/room/usage' => ['attempt_ref' => $query['attempt'], 'receipt_id' => 'receipt-1',
                        'revision' => 1, 'status' => 'final', 'audio_input_ms' => 300, 'audio_output_ms' => 730,
                        'stt_chars' => 2, 'tts_chars' => 14],
                };
                if (isset($input['command_revision']) && $input['command_revision'] < (int) $argv[3]) {
                    $status = '409 Conflict';
                    $out = ['code' => 'command_revoked', 'applied' => false];
                }
                echo $path."\n";
                fwrite($conn, "HTTP/1.1 $status\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n".json_encode($out));
                fclose($conn);
            }
            VOICE, TutorLabRunCommand::DIALOGUE[0], 'sha-256:'.hash('sha256',
                (new Canonicalizer)->canonicalize([['seg_01', 0, TutorLabRunCommand::DIALOGUE[0]]])), (string) $imageRevision]);
        $server->start();
        try {
            self::assertTrue($server->waitUntil(static fn ($type, $out) => $type === Process::OUT && str_contains($out, "\n")));
            config(['aicore.voice.loqum_enabled' => true, 'aicore.voice.driver' => 'loqum',
                'aicore.voice.profile' => 'lab', 'aicore.voice.pricing_decision' => 'free']);
            $work('http://'.trim($server->getOutput()));
        } finally {
            $server->stop();
            $this->evidence['voice_http'] = array_slice(explode("\n", trim($server->getOutput())), 1);
            app()->forgetInstance(VoicePluginPort::class);
        }
    }

    private function playout(string $channel = ''): void
    {
        if ($channel === '') {
            $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/material-passage.php',
                ['action' => 'seed', 'school' => $this->school, 'actor' => self::STUDENT]);
            $this->authorizeStudent(true);
            $channel = $this->privateChannel();
        }
        $this->voiceGateway(function (string $url) use ($channel): void {
            app()->instance(VoicePluginPort::class, new LoqumVoiceClient($url, 'loopback'));
            $client = $this->port(VoicePluginPort::class, LoqumVoiceClient::class);
            $driver = new LoqumVoiceSessionDriver($client, app(EdufyLoqumVoicePluginAdapter::class));
            app()->instance(VoiceSessionPort::class, $driver);
            $this->port(VoiceSessionPort::class, LoqumVoiceSessionDriver::class);
            $this->interruptVoice($driver, $channel);
        });
        foreach (['/v1/capabilities', '/v1/sessions', '/v1/sessions/room/voice/utterances/input',
            '/v1/sessions/room/voice/speak', '/v1/sessions/room/voice/interrupt', '/v1/sessions/room/close',
            '/v1/sessions/room/usage'] as $path) {
            self::assertContains($path, $this->evidence['voice_http']);
        }
    }

    private function interruptVoice(LoqumVoiceSessionDriver $driver, string $channel): void
    {
        $this->port(LiveVoiceContinuityPort::class, DatabaseLiveVoiceContinuity::class);
        AiSession::query()->create(['id' => $this->session, 'school_id' => $this->school,
            'student_id' => self::STUDENT, 'initiated_by' => self::STUDENT, 'status' => 'active']);
        $voice = app(CoordinateLiveVoiceContinuity::class);
        $s = $this->school;
        $session = $this->session;
        $handle = $driver->open(new VoiceSessionRequest($session, self::STUDENT));
        $finals = [];
        $driver->onTranscript(static function (string $text) use (&$finals): void {
            $finals[] = $text;
        });
        $admit = $voice->admitUtterance($s, $session, self::STUDENT, $handle->externalSessionId, 'input', 'item',
            'sha-256:'.hash('sha256', 'audio'), 1, 0, 'consent');
        self::assertNull($admit->turnId);
        $events = [['event_id' => 'seg_01', 'position' => 0, 'text' => 'да']];
        try {
            $voice->finalizeUtterance($s, $session, 'input', $events, 1, 0, true);
            self::fail('Interim transcript created a turn');
        } catch (InvalidArgumentException $invalid) {
            self::assertSame('interim_segment_cannot_create_turn_or_effect', $invalid->getMessage());
        }
        self::assertSame([], $finals);
        $first = $voice->finalizeUtterance($s, $session, 'input', $events, 1, 0);
        $repeat = $voice->finalizeUtterance($s, $session, 'input', $events, 1, 0);
        self::assertNotNull($first->turnId);
        self::assertTrue($repeat->replayed);
        self::assertSame($first->turnId, $repeat->turnId);
        self::assertSame([TutorLabRunCommand::DIALOGUE[0]], $finals);
        $this->evidence['voice_input'] = ['session' => $session, 'turn' => $first->turnId, 'text' => $finals[0]];
        $text = 'Сравни ½ и ⅓ 🔎';
        $bound = $voice->bindPlayoutBeforeTts($s, $session, $admit->utteranceId, 'binding', 'reply',
            1, 'sha-256:'.hash('sha256', $text), 'media', 1200, mb_strlen($text), $text, 1, 0);
        $ranges = [['start' => 0, 'end' => 200], ['start' => 500, 'end' => 730]];
        $cut = $voice->recordPortionOrInterrupt($s, $session, 'binding', 'cancel', 'interrupted',
            $ranges, 730, $bound->generationEpoch, 0, 1, 1, 0, $admit->utteranceId);
        self::assertNull($cut->heardTranscript);
        self::assertSame(730, $cut->interruptedAtMs);
        $timings = [
            ['word' => 'Сравни', 'start' => 0, 'end' => 190],
            ['word' => 'одну', 'start' => 210, 'end' => 490],
            ['word' => 'вторую', 'start' => 510, 'end' => 720],
        ];
        $ranges[] = $ranges[0];
        $summary = ProjectVoiceTranscriptPlayout::summarize($ranges, $cut->interruptedAtMs, 1200, $timings);
        $unknown = ProjectVoiceTranscriptPlayout::summarize($ranges, 730, null, null);
        self::assertNull($unknown['unplayed_tail_ms']);
        self::assertNull($unknown['heard_transcript']);
        self::assertSame('unknown', $unknown['heard_certainty']);
        $projection = $this->ownerProbe('community', <<<'PROJECTION'
            $port = app(Messenger\Contracts\Voice\VoiceTranscriptPlayoutPort::class);
            $project = app(Messenger\Application\Voice\ProjectVoiceTranscriptPlayout::class);
            $known = $project->project($school, ...$data);
            $data['totalDurationMs'] = $data['wordTimingMap'] = null;
            echo json_encode(['class' => $port::class, 'known' => $known, 'unknown' => $project->project($school, ...$data)], JSON_THROW_ON_ERROR);
            PROJECTION, ['channelRef' => $channel, 'sessionId' => $session, 'utteranceId' => $admit->utteranceId,
                'turnId' => $first->turnId, 'plannedText' => $text, 'playedMsRanges' => $ranges, 'interruptedAtMs' => 730,
                'generationEpoch' => $bound->generationEpoch, 'totalDurationMs' => 1200, 'wordTimingMap' => $timings],
            ['MESSENGER_VOICE_PLAYOUT_ENABLED' => 'true'] + $this->communityEnv);
        $this->bindings[\Messenger\Contracts\Voice\VoiceTranscriptPlayoutPort::class] = $projection['class'];
        self::assertSame('confirmed_prefix', $projection['known']['heardCertainty']);
        self::assertSame('Сравни', $projection['known']['heardText']);
        self::assertSame('unknown', $projection['unknown']['heardCertainty']);
        self::assertNull($projection['unknown']['heardText']);
        self::assertSame(430, $summary['union_played_ms']);
        self::assertSame(200, $summary['contiguous_prefix_ms']);
        self::assertSame(300, $summary['unknown_gap_ms']);
        self::assertSame(470, $summary['unplayed_tail_ms']);
        self::assertSame('confirmed_prefix', $summary['heard_certainty']);
        self::assertSame('Сравни', $summary['heard_transcript']);
        self::assertSame([['word' => 'вторую', 'start' => 510, 'end' => 720, 'certainty' => 'partial']], $summary['possibly_heard']);
        $this->evidence['playout'] = $summary;
        $this->counters['voice_turns'] = count(array_unique([$first->turnId, $repeat->turnId]));
        try {
            $voice->recordPortionOrInterrupt($s, $session, 'binding', 'late', 'played', array_slice($ranges, 0, 2), null,
                $bound->generationEpoch, 0, 2, 1, 0, $admit->utteranceId);
            self::fail('Late playout was accepted');
        } catch (WireException $denied) {
            self::assertSame(ErrorCode::StaleRevision, $denied->error);
        }
        $driver->close($handle);
    }

    private function grant(string $caller, string $secret, array $operations): array
    {
        return ['caller' => $caller, 'sha256' => hash('sha256', $secret), 'testing' => true, 'operations' => $operations];
    }

    private function commerceClient(): HttpCommerceReservations
    {
        $secret = bin2hex(random_bytes(24));
        $url = $this->owners->serve('commerce', [$this->grant('ai', $secret, [
            'commerce.reservations.reserve', 'commerce.reservations.capture',
            'commerce.reservations.status', 'commerce.reservations.release',
        ])]);
        $this->endpoint('COMMERCE', $url, $secret);
        $client = new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'),
            new OwnerEndpoint('ai', 'commerce', $url, $secret, testing: true));
        $port = app()->makeWith(HttpCommerceReservations::class, ['client' => $client]);
        app()->instance(CommerceReservations::class, $port);

        return $this->port(CommerceReservations::class, HttpCommerceReservations::class);
    }

    private function commerce(): void
    {
        $path = 'modules/commerce/Billing/tests/Fixtures/ai-reservation.php';
        $port = $this->commerceClient();
        foreach (['release', 'capture'] as $action) {
            $school = (string) Str::uuid7();
            $seed = $this->owners->run('commerce', $path, ['action' => 'seed', 'school' => $school]);
            self::assertSame('commerce_runtime', $seed['login']);
            $ref = app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $port, $action): string {
                $intent = AiRunIntent::query()->create(['school_id' => $school, 'operation_id' => (string) Str::uuid7(),
                    'protocol_version' => 'v1', 'agent_code' => 'lesson_summary', 'account_ref' => 'school:'.$school,
                    'amount_minor' => 80000, 'state' => AiRunIntent::PENDING]);
                $reserve = app(ReserveRunIntent::class);
                $intent = $reserve->execute($school, $intent->id);
                self::assertSame(AiRunIntent::RESERVED, $intent->state);
                $ref = $intent->reservation_id;
                self::assertNotNull($ref);
                self::assertSame($ref, $reserve->execute($school, $intent->id)->reservation_id);
                $this->owners->run('commerce', 'modules/commerce/Billing/tests/Fixtures/ai-lease.php',
                    ['action' => 'lease', 'reservation' => $ref, 'until' => now()->subSecond()->toIso8601String()]);
                self::assertSame('expired', $port->status($ref)->outcome);
                if ($action === 'capture') {
                    [, $execution] = $this->paidRows($intent, AiRunExecution::RUNNING);
                    $this->runRow($intent, ['lease_expires_at' => now()->subSecond()]);
                    $report = app(MaintainRunLeases::class)->execute($school);
                    self::assertSame(1, $report['operator_needed']);
                    self::assertSame(AiRunExecution::UNCERTAIN, $this->runRow($execution)->getAttribute('state'));
                    self::assertSame('lease_expired_in_flight', $this->runRow($intent)->reconcile_error);
                }
                $excess = $port->reserve((string) Str::uuid7(), 'school:'.$school, 20001, 'ai.run:lesson_summary', 900);
                self::assertSame('rejected', $excess->outcome, (string) $excess->reason);
                $available = $port->reserve((string) Str::uuid7(), 'school:'.$school, 20000, 'ai.run:lesson_summary', 900);
                self::assertSame('reserved', $available->outcome);
                self::assertSame('released', $port->release((string) Str::uuid7(), $available->reservationId)->outcome);

                return $ref;
            });
            $settle = (string) Str::uuid7();
            if ($action === 'capture') {
                self::assertSame('captured', $port->capture($settle, $ref, 80000)->outcome);
            } else {
                self::assertSame('released', $port->release($settle, $ref)->outcome);
            }
            $stored = $this->owners->run('commerce', $path, ['action' => 'inspect', 'account' => $seed['account']]);
            self::assertSame(['balance' => $action === 'capture' ? '2.0000' : '10.0000',
                'reservations' => 2, 'captures' => (int) ($action === 'capture')], $stored);
            $this->counters['debits'] += $stored['captures'];
            $this->evidence[$action] = $stored;
        }
    }

    private function backlog(): int
    {
        $ordinary = Queue::connection('database');
        $baseline = $ordinary->size('default');
        $ordinary->bulk(array_fill(0, 1000, 'Illuminate\Queue\CallQueuedHandler@call'), [], 'default');
        self::assertSame($baseline + 1000, $ordinary->size('default'));
        $urgent = Queue::connection('crisis');
        $watchdog = new \AiCore\Application\Crisis\EscalateBreachedCrisisWatchdog;
        self::assertSame('crisis', $watchdog->queue);
        self::assertSame('crisis', $watchdog->connection);
        $urgent->push($watchdog);
        $job = $urgent->pop('crisis');
        self::assertNotNull($job);
        self::assertSame($watchdog::class, $job->resolveName());
        $job->delete();

        return $baseline;
    }

    private function deadline(): void
    {
        $metrics = $this->port(CrisisSlaMetrics::class, CrisisSlaMetrics::class);
        $apply = app(ApplyCrisisInboxReceipt::class);
        $receipt = static fn (AiCrisisEvent $event, string $source, int $delay = 0) => new \Edufy\Kernel\Events\EventEnvelopeData(
            (string) Str::uuid7(), 'notifications.crisis.inbox_delivered', 1, new \DateTimeImmutable, $event->notification_school_id,
            ['type' => 'system', 'id' => null], ['source_event_id' => $source, 'crisis_event_id' => $event->id,
                'student_id' => self::STUDENT, 'parent_recipient_ids' => self::PARENTS, 'channel' => 'inapp',
                'inbox_recorded_at' => $event->detected_at->addSeconds($delay)->format('Y-m-d\TH:i:s.uP')]);
        $event = AiCrisisEvent::query()->where('notification_receipt_event_id', $this->evidence['crisis']['receipt'])->sole();
        $first = $event->getAttribute('receipt_received_at');
        $apply->handle($receipt($event, $event->notification_source_event_id, 315));
        self::assertSame($first, $event->refresh()->getAttribute('receipt_received_at'));
        try {
            $apply->handle($receipt($event, (string) Str::uuid7()));
            self::fail('Foreign receipt accepted');
        } catch (LogicException $foreign) {
            self::assertStringContainsString('does not match', $foreign->getMessage());
        }
        foreach ([[300, 300, false], [301, 300, true], [300, 240, true], [-1, 300, true]] as [$seconds, $sla, $breach]) {
            // Boundary probes must not enqueue new alerts for the next school.
            DB::beginTransaction();
            try {
                $sample = $this->signal();
                DB::update("update ai_crisis_events set detected_at = now() - (? * interval '1 second'), sla_seconds = ? where id = ?",
                    [$seconds, $sla, $sample->id]);
                $sample->refresh();
                $apply->handle($receipt($sample, $sample->notification_source_event_id, $seconds));
                $sample->refresh();
                // detected_at is TIMESTAMPTZ(0), receipt_received_at retains microseconds.
                $elapsed = DB::scalar('select extract(epoch from receipt_received_at - detected_at)
                    from ai_crisis_events where id = ? and receipt_received_at = now()', [$sample->id]);
                self::assertIsNumeric($elapsed);
                self::assertEqualsWithDelta($seconds, (float) $elapsed, 0.5);
                self::assertSame($elapsed < 0 || $elapsed > $sla, $metrics->isBreached($sample, $this->school));
                self::assertSame($seconds < 0, (bool) $sample->getAttribute('clock_anomaly'));

                // Also check the exact threshold without rounding or altering the persisted receipt.
                $boundary = clone $sample;
                $boundary->setAttribute('receipt_received_at', $sample->detected_at->addSeconds($seconds));
                self::assertSame($breach, $metrics->isBreached($boundary, $this->school));
            } finally {
                DB::rollBack();
            }
        }
        $pending = AiCrisisEvent::query()->findOrFail($this->evidence['crisis']['pending']);
        DB::update("update ai_crisis_events set detected_at = now() - interval '301 seconds',
            escalation_deadline_at = now() - interval '1 second' where id = ?", [$pending->id]);
        $sent = [];
        $watchdog = new \AiCore\Application\Crisis\EscalateBreachedCrisisWatchdog;
        $watchdog->escalate(DB::connection(), [$this->school => 'safeguarding@example.test'], null,
            static function (string $recipient, string $id) use (&$sent): void {
                $sent[$id] = $recipient;
            });
        self::assertSame('safeguarding@example.test', $sent[$pending->id]);
        self::assertNotNull($pending->refresh()->getAttribute('fallback_escalated_at'));
        self::assertNull($pending->getAttribute('receipt_received_at'));
        self::assertNull($pending->notification_receipt_event_id);

        // Access is restored. Finish the real retry before another school runs the global worker.
        $retry = $this->owners->run('notifications', 'modules/notifications/Notifications/tests/Fixtures/crisis-inbox.php',
            ['action' => 'deliver', 'school' => $this->school], $this->crisisEnv);
        self::assertSame(['delivered' => 1, 'unresolved' => 0], $retry['delivery']);
        self::assertSame(1, app(Relay::class)->consumeLocal(ApplyCrisisInboxReceipt::CONSUMER, 20));
        self::assertNotNull($pending->refresh()->notification_receipt_event_id);
        self::assertTrue($metrics->isBreached($pending, $this->school));
    }

    private function signal(): AiCrisisEvent
    {
        $id = app(ReportCrisisEvent::class)->execute(new CrisisReportData(studentId: self::STUDENT, schoolId: $this->school,
            triggerSource: 'synthetic_test', category: 'self_harm', actionTaken: 'notify_staff',
            sourceType: 'synthetic', sourceRef: (string) Str::uuid7()));

        return AiCrisisEvent::query()->findOrFail($id);
    }

    private function crisis(): void
    {
        AiPolicy::forPlatform();
        AiPolicy::forSchool($this->school);
        OwnerRuntimeFixture::resetTransport('aicore');
        OwnerRuntimeFixture::resetTransport('notifications');
        $this->port(CrisisReporter::class, CrisisReporterImpl::class);
        $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/crisis-inbox.php',
            ['action' => 'parents', 'student' => self::STUDENT, 'parents' => self::PARENTS]);
        $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/crisis-inbox.php',
            ['school' => $this->school, 'student' => self::STUDENT, 'director' => '01920000-0000-7000-8000-0000000000b4']);
        $contacts = bin2hex(random_bytes(24));
        $guardian = bin2hex(random_bytes(24));
        $audience = bin2hex(random_bytes(24));
        $identity = $this->owners->serve('identity', [
            $this->grant('notifications', $contacts, ['identity.contacts.resolve']),
            $this->grant('school', $guardian, ['identity.guardianship.read']),
        ]);
        $school = $this->owners->serve('school', [$this->grant('notifications', $audience, ['school.audience.resolve'])],
            ['SCHOOL_IDENTITY_URL' => $identity, 'SCHOOL_IDENTITY_CREDENTIAL' => $guardian]);
        $env = ['NOTIFICATIONS_IDENTITY_URL' => $identity, 'NOTIFICATIONS_IDENTITY_CREDENTIAL' => $contacts,
            'NOTIFICATIONS_SCHOOL_URL' => $school, 'NOTIFICATIONS_SCHOOL_CREDENTIAL' => $audience];
        $this->crisisEnv = $env;
        $fixture = 'modules/notifications/Notifications/tests/Fixtures/crisis-inbox.php';
        $this->owners->run('notifications', $fixture, ['action' => 'configure', 'school' => $this->school,
            'parents' => self::PARENTS], $env);

        // Relay publication markers are asynchronous. Keep them off the ordinary backlog.
        config(['queue.default' => 'database', 'queue.connections.database.queue' => 'outbox']);
        $baseline = $this->backlog();
        $ordinary = Queue::connection('database');
        config(['aicore.real_adapters.human_handoff_receiver' => false, 'aicore.llm.driver' => '']);
        $floor = app(\AiCore\Domain\Crisis\RuleBasedCrisisFloorDetector::class)->detect('synthetic self-harm signal');
        self::assertTrue($floor->detected);
        self::assertSame('self_harm', $floor->category);
        $event = $this->signal();
        $id = $event->id;
        self::assertNull($event->getAttribute('receipt_received_at'));
        self::assertTrue(app(CrisisSlaMetrics::class)->isBreached($event, $this->school));
        $relay = app(Relay::class);
        self::assertGreaterThan(0, $relay->publishPending());
        $delivery = $this->owners->run('notifications', $fixture, ['action' => 'deliver', 'school' => $this->school], $env);
        self::assertSame('notifications_runtime', $delivery['login']);
        self::assertSame(self::PARENTS, $delivery['parents']);
        self::assertSame(['delivered' => 1, 'unresolved' => 0], $delivery['delivery']);
        self::assertNull($event->refresh()->notification_receipt_event_id);
        self::assertSame(1, $relay->consumeLocal(ApplyCrisisInboxReceipt::CONSUMER, 20));
        self::assertNotNull($event->refresh()->notification_receipt_event_id);
        self::assertSame(300, $event->getAttribute('sla_seconds'));
        $elapsed = DB::scalar('select extract(epoch from receipt_received_at - detected_at) from ai_crisis_events where id = ?', [$id]);
        self::assertIsNumeric($elapsed);
        self::assertGreaterThanOrEqual(0, (float) $elapsed);
        self::assertLessThanOrEqual(300, (float) $elapsed);
        self::assertFalse(app(CrisisSlaMetrics::class)->isBreached($event, $this->school));
        self::assertSame($baseline + 1000, $ordinary->size('default'));
        $identityFixture = 'modules/identity/Identity/tests/Fixtures/crisis-inbox.php';
        try {
            foreach (self::PARENTS as $parent) {
                self::assertSame(1, $this->owners->run('identity', $identityFixture,
                    ['action' => 'revoke', 'parent' => $parent, 'blocked' => true])['updated']);
            }
            $pending = $this->signal();
            self::assertGreaterThan(0, $relay->publishPending());
            $rejected = $this->owners->run('notifications', $fixture, ['action' => 'deliver', 'school' => $this->school], $env);
            self::assertSame(['delivered' => 0, 'unresolved' => 1], $rejected['delivery']);
            self::assertSame(self::PARENTS, $rejected['parents']);
            self::assertSame(0, $relay->consumeLocal(ApplyCrisisInboxReceipt::CONSUMER, 20));
            self::assertNull($pending->refresh()->getAttribute('receipt_received_at'));
        } finally {
            foreach (self::PARENTS as $parent) {
                $this->owners->run('identity', $identityFixture, ['action' => 'revoke', 'parent' => $parent, 'blocked' => false]);
            }
        }
        $this->evidence['crisis'] = ['pending' => $pending->id, 'seconds' => (float) $elapsed, 'backlog' => $ordinary->size('default') - $baseline,
            'inboxes' => count($delivery['parents']), 'receipt' => $event->notification_receipt_event_id];
    }

    private function retrieval(): void
    {
        config(['contentstudio.knowkit_retrieval_enabled' => true, 'aicore.prompt_cache_enabled' => true]);
        $scope = 'school:'.$this->school;
        $proof = hash('sha256', $scope.self::STUDENT);
        $search = app()->makeWith(DirectKnowKitRetrievalAdapter::class, ['enabled' => config('contentstudio.knowkit_retrieval_enabled')]);
        $cache = app()->makeWith(HmacPromptPrefixCache::class, ['semantics' => CacheSemantics::LocalRadixPrefix]);
        $formula = 'x ≠ 0 → x/x = 1';
        $guard = app(AtomicFormulaGraphemeGuard::class);
        self::assertSame('👩‍🏫 ', $guard->truncate('👩‍🏫 '.$formula, 9, [$formula]));
        self::assertSame('👩‍🏫', $guard->truncate('👩‍🏫 '.$formula, 1, [$formula]));
        self::assertSame($formula, $guard->truncate($formula, grapheme_strlen($formula), [$formula]));
        $verbatim = implode(' ', range(1, 12));
        try {
            R1VerbatimOverlapGate::check($verbatim, $verbatim);
            self::fail('R3 verbatim overlap accepted');
        } catch (DomainException $denied) {
            self::assertSame('Verbatim overlap in R1 summary.', $denied->getMessage());
        }
        $this->bindings['retrieval'] = $search::class;
        $this->bindings['cache'] = $cache::class;
        $index = [
            R1VerbatimOverlapGate::build('school:'.Str::uuid7(), $proof, 'B', 1, 'private', 'only-B only-B'),
            R1VerbatimOverlapGate::build($scope, $proof, 'A7:2', 7, 'private original', 'Равные части'),
        ];
        $journal = $this->port(TextJourneyRecoveryPort::class, DatabaseTextJourneyRecovery::class);
        self::assertSame('pilot_admitted', $this->pilot($this->session, 'A'));
        $pilot = app(DatabaseTextPilotAdmission::class);
        $epoch = fn () => $journal->latest($this->school, ['withdrawn', $this->session, 'A7:2'])['watermark'] ?? 0;
        $grant = fn (string $source, int $rev) => $source === 'A7:2' && $rev === 7 && $epoch() < $rev
            ? DisclosureMode::SummaryOnly : null;
        $query = fn () => $search->search($scope, $proof, 'only-B', $index, $grant, 1, 100);
        self::assertSame([], $search->search($scope, $proof, 'A7', [null], $grant, 1, 100));
        $hits = $query();
        $this->counters['knowkit_hits'] = count($hits);
        self::assertSame([['source_id' => 'A7:2', 'source_rev' => 7, 'emitted_rung' => 'R1', 'text' => 'Равные части']], $hits);
        $prefix = $hits[0]['text'];
        $digest = static fn (string $text) => 'sha256:'.hash('sha256', $text);
        $context = ['source_rev_set_digest' => $digest('A7:2@7'), 'layer_stack_digest' => $digest('fractions@3'),
            'assessment_state_rev' => 1, 'model_revision' => 'guide-1', 'compiler_version' => '1.0.0',
            'hash_profile' => 'rfc8785-v1', 'locale' => 'ru-RU', 'prefix_sha256' => $digest($prefix)];
        $class = (string) Str::uuid7();
        $authorize = function () use ($pilot, $scope, $class, $proof, $epoch): array {
            $p = $pilot->current($this->school, $this->session, self::STUDENT);

            return ['tenant_scope' => $scope, 'class_id' => $class, 'audience_role' => 'student',
                'audience_proof' => $proof, 'learner_scope' => 'learner:'.$p['learner_id'], 'revocation_epoch' => $epoch()];
        };
        $rung = fn (string $source, int $rev) => $grant($source, $rev) === null ? null : 1;
        $secret = random_bytes(32);
        self::assertNull($cache->get($secret, $context, $authorize, $rung));
        self::assertTrue($cache->put($secret, $context, $authorize, $rung, $prefix,
            [['source_id' => 'A7:2', 'source_rev' => 7, 'max_emitted_rung' => 1]]));
        self::assertSame($prefix, $cache->get($secret, $context, $authorize, $rung));
        ++$this->counters['cache_hits'];
        self::assertNull($cache->get($secret, $context, static fn () => null, $rung));
        foreach ([['tenant_scope' => 'school:'.Str::uuid7()], ['audience_role' => 'teacher']] as $change) {
            self::assertNull($cache->get($secret, $context, fn () => $change + $authorize(), $rung));
        }
        self::assertNull($cache->get($secret, ['model_revision' => 'guide-2'] + $context, $authorize, $rung));
        self::assertNull($cache->get($secret, $context, $authorize, static fn () => 0));
        $this->port(AsyncSourceCustodyPort::class, ContentSourceCustodyClient::class);
        app(VerifyAsyncSourceCustody::class)->invalidate($this->school, $this->session, 'A7:2', 7, 'withdrawn');
        self::assertSame([], $query());
        self::assertNull($cache->get($secret, $context, $authorize, $rung));
        $this->revocations[] = 'A7:2@'.$epoch();
        $this->evidence['retrieval'] = ['rung' => $hits[0]['emitted_rung'], 'after_revocation' => count($query())];
    }

    /** The only controlled endpoint is the external model. Count POSTs at the receiving socket. */
    private function provider(callable $work, bool $disconnect = false, bool $solution = false, string $model = 'guide-1'): void
    {
        $server = new Process([PHP_BINARY, '-r', <<<'SERVER'
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            echo stream_socket_get_name($socket, false)."\n";
            $dialogue = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
            while ($conn = stream_socket_accept($socket, 30)) {
                $length = 0;
                while (($line = fgets($conn)) !== false && trim($line) !== '') {
                    if (preg_match('/^Content-Length:\s*(\d+)/i', $line, $match)) {
                        $length = (int) $match[1];
                    }
                }
                $input = json_decode(stream_get_contents($conn, $length), true, flags: JSON_THROW_ON_ERROR);
                echo json_encode([$input['attempt_id'], $input['model'], hash('sha256', $input['input']), 8])."\n";
                if (!$argv[2]) {
                    $reply = match ($input['input']) {
                        $dialogue[0] => $dialogue[1], $dialogue[2] => $dialogue[3],
                    };
                    if ($argv[3]) {
                        $reply = 'Шаг 1. Ответ: 5/6';
                    }
                    $body = json_encode(['delta' => $reply, 'finish_reason' => 'stop',
                        'usage' => ['input_tokens' => 20, 'output_tokens' => 10, 'cost_minor' => 8]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\ndata: ");
                    if ($argv[3] && $input['input'] === $dialogue[2]) {
                        $split = strpos($body, 'вет:');
                        fwrite($conn, substr($body, 0, $split));
                        usleep(20000);
                        $body = substr($body, $split);
                    }
                    fwrite($conn, "$body\n\n");
                }
                fclose($conn);
            }
            SERVER, json_encode(TutorLabRunCommand::DIALOGUE, JSON_THROW_ON_ERROR), (string) (int) $disconnect, (string) (int) $solution]);
        $server->start();
        try {
            self::assertTrue($server->waitUntil(static fn ($type, $out) => $type === Process::OUT && str_contains($out, "\n")));
            $url = 'http://'.trim($server->getOutput());
            config(['aicore.providers.lab' => ['url' => $url, 'credential' => 'loopback', 'model' => $model]]);
            app()->instance(ModelPort::class, new ThinHttpSseModelPort($url));
            $this->port(ModelPort::class, ThinHttpSseModelPort::class);
            $this->evidence['external_provider'] = 'isolated HTTP/SSE';
            $work();
        } finally {
            $server->stop();
            $received = array_slice(explode("\n", trim($server->getOutput())), 1);
            $this->counters['provider_calls'] += count($received);
            $this->evidence['requests'] = array_merge($this->evidence['requests'] ?? [],
                array_map(static fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $received));
            app()->forgetInstance(ModelPort::class);
        }
    }

    private function runtime(): AgenToolsManagedRuntimeAdapter
    {
        $runtime = $this->port(ManagedRuntimePort::class, AgenToolsManagedRuntimeAdapter::class);
        $runtime->bindRuntime($this->school, $this->session, 'tutor_chat_text', self::STUDENT, 1, 'fractions@3', 'consent');

        return $runtime;
    }

    private function invoke(AgenToolsManagedRuntimeAdapter $runtime, string $op, int $seq, int $epoch,
        callable $beforeSend, callable $beforePublish, string $material = 'Равные части'): array
    {
        return $runtime->invoke($this->school, $this->session, $op, $seq, $epoch,
            ['provider' => 'lab', 'model_version' => 'guide-1', 'deployment_id' => 'fractions@3'],
            ['input' => TutorLabRunCommand::DIALOGUE[0], 'model' => 'guide-1', 'evidence' => ['text' => $material]],
            $beforeSend(...), $beforePublish(...));
    }

    private function lostOutcome(): void
    {
        $runtime = $this->runtime();
        $journal = $this->port(TextJourneyRecoveryPort::class, DatabaseTextJourneyRecovery::class);
        $this->provider(function () use ($runtime, $journal): void {
            try {
                $this->invoke($runtime, 'O1', 1, 1, static fn () => null, static fn () => self::fail('Unknown output published'));
                self::fail('Missing model reply was accepted');
            } catch (DomainException $error) {
                self::assertSame('TEXT_MODEL_OUTCOME_UNAVAILABLE', $error->getMessage());
            }
            $slot = $journal->latest($this->school, ['slot', $this->session, 1]);
            self::assertNotNull($slot);
            $runtime->advanceEpoch($this->school, $this->session, 1, 2);
            foreach ([1, 2] as $epoch) {
                $decision = $journal->recoverInterruptedTurn($this->school, $this->session, 'O1', $slot['attempt'], $epoch, $slot['requestHash']);
                self::assertSame('reconciliation_required', $decision->outcome);
                self::assertFalse($decision->replayPermitted);
                self::assertNull($decision->responseText);
            }
            self::assertNull($journal->latest($this->school, ['turn', $this->session, 'O1']));
            try {
                $this->invoke($runtime, 'O1', 1, 2, static fn () => null, static fn () => self::fail('Retry published'));
                self::fail('Unknown dispatch replayed');
            } catch (UniqueConstraintViolationException $duplicate) {
                self::assertSame('23505', $duplicate->errorInfo[0]);
            }
        }, true);
        self::assertSame(1, $this->counters['provider_calls']);
        $this->provider(function () use ($runtime, $journal): void {
            $result = $this->invoke($runtime, 'O2', 2, 2, static fn () => null, static fn (string $reply) => $reply);
            $journal->append($this->school, ['attempt', $result['attempt']], $result, 2);
            DB::disconnect();
            $decision = $journal->recoverInterruptedTurn($this->school, $this->session, 'O2', $result['attempt'], 2, $result['requestHash']);
            self::assertSame('recovered_complete', $decision->outcome);
            self::assertFalse($decision->replayPermitted);
            self::assertNull($decision->responseText);
        });
        self::assertSame(2, $this->counters['provider_calls']);
    }

    private function regenerate(): void
    {
        $runtime = $this->runtime();
        $journal = $this->port(TextJourneyRecoveryPort::class, DatabaseTextJourneyRecovery::class);
        $this->provider(function () use ($runtime, $journal): void {
            try {
                $this->invoke($runtime, 'O1', 1, 1, static fn () => null, function (string $reply) use ($runtime): string {
                    $runtime->advanceEpoch($this->school, $this->session, 1, 2, 'user_stop');

                    return $reply;
                });
                self::fail('Old generation published');
            } catch (DomainException $error) {
                self::assertSame('TEXT_PUBLICATION_FENCED', $error->getMessage());
            }
            $guard = app(SocraticOutputGuard::class);
            $again = fn () => $this->invoke($runtime, 'O2', 2, 2, static fn () => null,
                fn (string $text) => $guard->guard(['message' => $text])['output']['message']);
            $second = $again();
            $journal->append($this->school, ['turn', $this->session, 'O2'], $second + ['parent' => 'O1']);
            $saved = $journal->latest($this->school, ['turn', $this->session, 'O2']);
            self::assertSame('O1', $saved['parent']);
            self::assertSame(TutorLabRunCommand::DIALOGUE[1], $second['reply']);
            try {
                $again();
                self::fail('Repeated command dispatched twice');
            } catch (UniqueConstraintViolationException $duplicate) {
                self::assertSame('23505', $duplicate->errorInfo[0]);
            }
            $previous = $journal->latest($this->school, ['slot', $this->session, 1]);
            self::assertNotSame($previous['attempt'], $second['attempt']);
            self::assertSame('fenced', $runtime->recoverOutcome($this->school, $previous['attempt'], 'O1', 1, $previous['requestHash'])->stage);
            self::assertSame($saved, $journal->latest($this->school, ['turn', $this->session, 'O2']));
            self::assertSame('O2', $journal->latest($this->school, ['slot', $this->session, 2])['operation']);
            $this->evidence['attempts'] = [$previous['attempt'], $second['attempt']];
        });
        self::assertSame(2, $this->counters['provider_calls']);
    }

    private function endpoint(string $owner, string $url, string $secret): void
    {
        foreach (['URL' => $url, 'CREDENTIAL' => $secret] as $suffix => $value) {
            $name = 'AI_'.$owner.'_'.$suffix;
            $this->environment[$name] ??= getenv($name);
            putenv($name.'='.$value);
        }
    }

    private function authorizeStudent(bool $voice): void
    {
        $family = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/transcript-consent.php',
            ['action' => 'family', 'student' => self::STUDENT, 'school' => $this->school]);
        $ai = bin2hex(random_bytes(24));
        $community = bin2hex(random_bytes(24));
        $school = bin2hex(random_bytes(24));
        $identity = $this->owners->serve('identity', [
            $this->grant('ai', $ai, ['identity.consent.read', 'identity.principals.validate', 'identity.principal.resolve']),
            $this->grant('community', $community, ['identity.consent.grant', 'identity.consent.revoke', 'identity.principal.resolve']),
        ], router: 'modules/identity/Identity/tests/Fixtures/transcript-consent-router.php');
        $this->endpoint('IDENTITY', $identity, $ai);
        $this->endpoint('SCHOOL', $this->owners->serve('school', [
            $this->grant('ai', $school, ['school.actor_context.resolve']),
        ]), $school);
        $writer = new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'),
            new OwnerEndpoint('community', 'identity', $identity, $community, testing: true));
        $this->revokeConsent = function () use ($writer, $family): void {
            $reply = $writer->call('identity.consent.revoke', ['request' => [
                'actor_id' => $family['parent']['id'], 'student_id' => self::STUDENT, 'type' => 'personal_data',
                'scope' => 'school', 'school_id' => $this->school, 'policy_version' => 'transcript-test.v1',
            ]], new CallContext(CallContext::uuid(), CallContext::uuid(),
                ['type' => 'school', 'owner' => 'identity', 'id' => $this->school, 'purpose' => 'consent.revoke'],
                actorCredential: $family['parent']['credential']));
            self::assertTrue($reply->ok() && ! $reply->pending());
        };
        $types = ['personal_data' => $this->school];
        if ($voice) {
            $types['voice_processing'] = null;
        }
        foreach ($types as $type => $schoolId) {
            $scope = $schoolId === null ? 'platform' : 'school';
            $reply = $writer->call('identity.consent.grant', ['request' => [
                'actor_id' => $family['parent']['id'], 'student_id' => self::STUDENT, 'type' => $type,
                'scope' => $scope, 'school_id' => $schoolId, 'policy_version' => 'transcript-test.v1',
            ]], new CallContext(CallContext::uuid(), CallContext::uuid(),
                ['type' => $scope, 'owner' => 'identity', 'id' => $schoolId, 'purpose' => 'consent.grant'],
                actorCredential: $family['parent']['credential']));
            self::assertTrue($reply->ok() && ! $reply->pending());
        }
        $this->communityEnv = [
            'MESSENGER_CHATOM_ENABLED' => 'true', 'COMMUNITY_IDENTITY_URL' => $identity,
            'COMMUNITY_IDENTITY_CREDENTIAL' => $community, 'MESSENGER_TEXT_JOURNEY_ENABLED' => 'true',
        ];
        $url = $this->owners->serve('community', [$this->grant('ai', $ai, ['community.visibility.check'])], $this->communityEnv);
        config(['aicore.chatom.enabled' => true, 'aicore.chatom.assistant_ref' => 'fractions-v3',
            'aicore.chatom.community_url' => $url, 'aicore.chatom.community_credential' => $ai]);
    }

    private function material(): array
    {
        $issue = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/material-passage.php',
            ['action' => 'issue', 'actor' => self::STUDENT]);
        $class = $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/material-passage.php',
            ['action' => 'seed', 'school' => $this->school, 'actor' => self::STUDENT])['class'];
        $this->owners->run('platform', 'modules/platform/Platform/tests/Fixtures/policy-snapshot.php', ['action' => 'seed']);
        $this->evidence['material_seed_prescreen'] = \ContentStudio\Tests\Support\KbPrescreenFixture::class;
        $entry = $this->owners->run('content', 'modules/content/ContentStudio/tests/Fixtures/material-passage.php',
            ['action' => 'publish', 'actor' => self::STUDENT, 'source_type' => 'modern_textbook']);
        $env = ['CONTENT_MATERIAL_READ_ENABLED' => 'true'];
        foreach ([
            'identity' => ['identity.principals.validate', 'identity.principal.resolve'],
            'school' => ['school.actor_context.resolve', 'school.enrollment.verify', 'school.structure.read'],
            'platform' => ['platform.scope_level_registry.active_levels_for'],
        ] as $service => $operations) {
            $key = bin2hex(random_bytes(24));
            $env['CONTENT_'.strtoupper($service).'_URL'] = $this->owners->serve($service, [$this->grant('content', $key, $operations)]);
            $env['CONTENT_'.strtoupper($service).'_CREDENTIAL'] = $key;
        }
        $key = bin2hex(random_bytes(24));
        $url = $this->owners->serve('content', [$this->grant('ai', $key, ['content.passages.read'])], $env,
            router: 'modules/content/ContentStudio/tests/Fixtures/material-passage-router.php');
        $context = new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'school', 'owner' => 'content', 'id' => $this->school, 'purpose' => 'passages.read'], $issue['ai']);
        app()->instance(CallContext::class, $context);
        $this->endpoint('CONTENT', $url, $key);
        $reader = app()->makeWith(MaterialPassageReader::class, ['context' => $context]);
        self::assertInstanceOf(HttpMaterialPassageReader::class, $reader);
        $this->bindings[MaterialPassageReader::class] = $reader::class;
        $intent = new LessonIntent('Равные части', 'guide');
        $prepare = new PrepareLesson($reader);
        $read = fn () => $prepare->execute($intent, self::STUDENT, $class, $entry['topic_id'],
            $entry['id'], 1, $entry['material_revision'])->material;
        $result = $read();
        self::assertSame(MaterialPassageStatus::Available, $result->status);
        self::assertSame($entry['published_basis_id'], $result->passage['publication_basis_id']);
        self::assertStringNotContainsString('only-B', $result->passage['text']);
        $this->evidence['source'] = array_intersect_key($result->passage, array_flip(['entry_id', 'material_revision', 'section_index', 'section_hash']));

        return [$read, $result->passage, $entry, $class, $intent];
    }

    private function withdrawal(array $entry, array $profile, string $session): void
    {
        $school = $this->school;
        $transition = function (string $edge) use ($entry): void {
            $result = $this->owners->run('content', 'modules/content/ContentStudio/tests/Fixtures/material-passage.php',
                ['action' => 'source_transition', 'actor' => self::STUDENT, 'source_id' => $entry['source_id'], 'edge' => $edge]);
            self::assertFalse($result['refused']);
        };
        $journal = app(DatabaseTextJourneyRecovery::class);
        $this->provider(function () use ($transition, $school, $session, $profile, $journal): void {
            // Arm only once custody has read the passage. The journey refreshes its profile
            // immediately before each of the two disclosure checks.
            $armed = false;
            $checks = 0;
            $boundary = 1;
            app()->beforeResolving(ContextAccess::class, static function () use (&$armed): void {
                $armed = true;
            });
            app()->resolving(TranscriptAuthority::class, static function () use (&$armed, &$checks, &$boundary, $transition): void {
                if ($armed && ++$checks === $boundary) {
                    $transition('reopen');
                }
            });
            foreach ([1 => 'before_send', 2 => 'before_publish'] as $boundary => $stage) {
                $checks = 0;
                $operation = (string) Str::uuid7();
                try {
                    app(OrchestrateTextLearningJourney::class)->executeTurn($school, $session, self::STUDENT,
                        $profile['channel_ref'], (string) Str::uuid7(), $operation, 1, TutorLabRunCommand::DIALOGUE[0],
                        $profile['profile_digest'], $profile['material_digest'], $profile['consent_ref'], $profile['deployment_id']);
                    self::fail('Revoked material escaped publication guard');
                } catch (DomainException $closed) {
                    self::assertSame('TEXT_MATERIAL_REVOKED', $closed->getMessage());
                    self::assertSame($boundary, $checks);
                    $this->revocations[] = $stage;
                } finally {
                    $armed = false;
                }
                self::assertNull($journal->latest($school, ['turn', $session, $operation]));
                $slot = $journal->latest($school, ['slot', $session, 1]);
                if ($boundary === 1) {
                    self::assertNull($slot);
                    $transition('approve');
                } else {
                    self::assertNotNull($slot);
                    $this->evidence['run_id'] = $operation;
                    $this->evidence['incurred'] = $slot['attempt'];
                }
            }
        });
        self::assertSame(1, $this->counters['provider_calls']);
        self::assertSame($this->evidence['incurred'], $this->evidence['requests'][0][0]);
        $ledger = $this->port(LeafCostLedgerService::class, LeafCostLedgerService::class);
        $scope = 'school:'.$school;
        $ledger->record($scope, $this->evidence['run_id'], $this->evidence['incurred'], 'USD', ['provider' => 'lab',
            'provider_leaf_id' => $this->evidence['incurred'], 'kind' => 'known', 'source_channel' => 'http_response',
            'cost_minor' => $this->evidence['requests'][0][3]]);
        $this->evidence['cost'] = $ledger->aggregate($scope, $this->evidence['run_id']);
        self::assertTrue($this->evidence['cost']['complete']);
        self::assertSame(8, $this->evidence['cost']['total_minor']);
        self::assertSame(0, DB::table('ai_publications')->where('tenant_scope', $scope)->count());
    }

    /** Read and write through Messenger's own container and the runner's community runtime login. */
    private function transcript(string $action, string $channel, string $session, array $turn = []): array
    {
        $root = dirname(__DIR__, 6);
        $runtimes = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS') ?: '{}', true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('testing', getenv('APP_ENV'));
        self::assertArrayHasKey('community', $runtimes);
        $runtime = $runtimes['community'];
        $this->evidence['community_fixture_capabilities'] = ['community.application.messengerevents.publish'];
        $worker = new Process([PHP_BINARY, '-r', <<<'MESSENGER'
            require 'tools/testing/OwnerApplications.php';
            Edufy\Tools\Testing\OwnerApplications::boot('community');
            [$action, $school, $learner, $ref, $session, $turn] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            require 'tools/testing/AdmitsFixtureCapabilities.php';
            (new class {
                use Edufy\Tools\Testing\AdmitsFixtureCapabilities;
                private $app;
                public function __construct() {
                    $this->app = app();
                    $this->admitFixtureCapabilities('community.application.messengerevents.publish');
                }
                private function beforeApplicationDestroyed(Closure $restore): void {
                    register_shutdown_function($restore);
                }
            });
            $channel = new Messenger\Contracts\MessengerChannelRef($ref);
            $context = app(Edufy\Kernel\Tenancy\TenantContext::class);
            $context->runFor(new Edufy\Kernel\Tenancy\TenantKey('school', $school), function () use (
                $action, $school, $learner, $channel, $session, $turn
            ) {
                $port = app(Messenger\Contracts\TextJourneyTranscriptPort::class);
                echo $port::class."\n";
                if ($action === 'provision') {
                    $assistant = $turn['assistant'];
                    $ref = app(Chatom\Channels\Contracts\Channels::class)->create(new Chatom\Channels\Data\CreateChannel(
                        'edufy_group', Chatom\Actors\Data\ActorRef::of('account', $learner), Chatom\Spaces\Data\SpaceId::from('default'),
                        members: [Chatom\Actors\Data\ActorRef::of('agentools', $assistant)]))->id->value;
                    Messenger\Domain\Models\ChannelMeta::query()->create([
                        'school_id' => $school, 'chatom_channel_ref' => $ref, 'kind' => Messenger\Contracts\ChannelKind::Group,
                        'provisioned_by' => $learner, 'agentools_binding' => ['version' => 1, 'tenant' => 'school:'.$school,
                            'channel_ref' => $ref, 'subject_ref' => $learner, 'assistant_ref' => $assistant,
                            'session_ref' => 'edufy:chatom:channel:'.$ref],
                    ]);
                    echo json_encode(['channel' => $ref], JSON_THROW_ON_ERROR);
                    return;
                }
                if ($action === 'hide') {
                    app(Chatom\Messages\Contracts\Messages::class)->delete(new Chatom\Messages\Data\DeleteMessage(
                        Chatom\Messages\Data\MessageId::from($turn['message']), Chatom\Actors\Data\ActorRef::of('account', $learner),
                        Chatom\Messages\Enums\DeleteScope::Everyone, 1, Chatom\Spaces\Data\SpaceId::from('default')));
                    $action = 'history';
                }
                $result = match ($action) {
                    'student' => $port->appendStudentTurnMessage($school, $channel,
                        new Messenger\Contracts\MessengerMessageRef($turn['message']), $learner,
                        $session, $turn['sequence'], $turn['text'], $turn['operation']),
                    'assistant' => $port->appendAssistantTurnReply($school, $channel,
                        new Messenger\Contracts\MessengerMessageRef($turn['message']), $learner,
                        $turn['assistant'], $session, $turn['sequence'], $turn['text'], $turn['fence']),
                    'history' => $port->readTurnHistory($school, $channel, $learner, $session),
                };
                echo json_encode($result, JSON_THROW_ON_ERROR);
            });
            MESSENGER], $root, $this->communityEnv + [
            'EDUFY_TEST_APP' => $root.'/apps/community', 'EDUFY_TEST_PROVIDERS' => '',
            'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'], 'DB_SCHEMA' => 'community',
            'EDUFY_TEST_DB_OWNER' => $runtime['database_owner'], 'EDUFY_TEST_DATABASE' => 'guarded',
            'TEST_QUEUE_MODE' => 'database', 'MESSENGER_CHATOM_ENABLED' => 'true',
        ]);
        $worker->setInput(json_encode([$action, $this->school, self::STUDENT, $channel, $session, $turn], JSON_THROW_ON_ERROR));
        if ($action === 'student' && ($turn['concurrent'] ?? false)) {
            $racer = clone $worker;
            $racer->start();
            try {
                $worker->mustRun();
                self::assertSame(0, $racer->wait(), $racer->getErrorOutput());
                $other = json_decode(explode("\n", $racer->getOutput(), 2)[1], true, flags: JSON_THROW_ON_ERROR);
                $first = json_decode(explode("\n", $worker->getOutput(), 2)[1], true, flags: JSON_THROW_ON_ERROR);
                self::assertSame($first['messageRef'], $other['messageRef']);
                self::assertNotSame($first['replayed'], $other['replayed']);
            } finally {
                $racer->stop();
            }
        } else {
            $worker->run();
        }
        $output = explode("\n", $worker->getOutput(), 2);
        if ($output[0] !== '') {
            $this->bindings[TextJourneyTranscriptPort::class] = $output[0];
        }
        self::assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
        self::assertCount(2, $output);
        self::assertSame(\Messenger\Infrastructure\Chatom\DatabaseTextJourneyTranscript::class, $output[0]);

        return json_decode($output[1], true, flags: JSON_THROW_ON_ERROR);
    }

    private function privateChannel(): string
    {
        return $this->transcript('provision', '', '', ['assistant' => config('aicore.chatom.assistant_ref')])['channel'];
    }

    private function bindLessonContext(array $facts): void
    {
        $host = new TranscriptLessonAccess(app(TranscriptAuthority::class), $facts['channel_ref'],
            $facts['subject_ref'], $facts['consent_ref']);
        $context = ExecutionContext::fromHost($host, new SessionId(new TenantId($this->school), $facts['session_ref']),
            'lesson.read', new Correlation(CallContext::uuid(), CallContext::uuid()));
        app()->instance(ExecutionContext::class, $context);
        app()->instance(HostAuthorization::class, $host);
        app()->instance(ContextAccess::class, $host);
        $this->bindings[HostAuthorization::class] = app(HostAuthorization::class)::class;
        $this->bindings[ContextAccess::class] = app(ContextAccess::class)::class;
    }

    private function nextLessonTurn(array $facts, string $model): void
    {
        $this->provider(function () use ($facts): void {
            $bridge = app(BridgeAssistantTranscript::class);
            $channel = $facts['channel_ref'];
            $session = $facts['session_ref'];
            $key = (string) Str::uuid7();
            $text = TutorLabRunCommand::DIALOGUE[0];
            $input = $this->transcript('student', $channel, $session, [
                'message' => (string) Str::uuid7(), 'sequence' => 1, 'text' => $text, 'operation' => $key,
            ]);
            $message = $input['messageRef'];
            $bridge->acceptReceipt($this->school, $channel, $message, self::STUDENT, $facts['assistant_ref'],
                1, $key, hash('sha256', $text), $text);
            $reply = $bridge->advanceToDelivery($this->school, $channel, $message, self::STUDENT, $key);
            self::assertSame(TutorLabRunCommand::DIALOGUE[1], $reply->replyText);
            $published = $this->transcript('assistant', $channel, $session, ['message' => $message, 'sequence' => 1,
                'text' => $reply->replyText, 'assistant' => $facts['assistant_ref'], 'fence' => $reply->metadata['delivery_fence']]);
            self::assertSame('delivered', $bridge->acknowledgeDelivery($this->school, $channel, $message, $key,
                $published['deliveryFence'])->stage);
            ++$this->counters['deliveries'];
        }, model: $model);
        self::assertSame(2, $this->counters['provider_calls']);
        self::assertSame($model, $this->evidence['requests'][1][1]);
    }

    private function concurrentIntake(array $args, callable $accept): \AiCore\Contracts\ChatTranscript\TranscriptBridgeReceipt
    {
        $worker = new Process([PHP_BINARY, '-r', <<<'INTAKE'
            require 'vendor/autoload.php';
            Edufy\Testing\ServiceWorker::boot();
            Edufy\Testing\OwnerRuntimeFixture::connect();
            [$settings, $args] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            config($settings);
            $tenant = app(Edufy\Kernel\Tenancy\TenantContext::class);
            $tenant->runFor(new Edufy\Kernel\Tenancy\TenantKey('school', $args[0]), function () use ($args) {
                $bridge = app(AiCore\Application\ChatTranscript\BridgeAssistantTranscript::class);
                echo "ready\n";
                try {
                    $receipt = $bridge->acceptReceipt(...$args);
                } catch (Illuminate\Database\UniqueConstraintViolationException|DomainException $race) {
                    if ($race instanceof DomainException && $race->getMessage() !== 'TRANSCRIPT_WATERMARK_FENCED') {
                        throw $race;
                    }
                    $receipt = $bridge->acceptReceipt(...$args);
                    if (! $receipt->replayed) {
                        throw $race;
                    }
                }
                echo json_encode([$receipt->turnRef, $receipt->runRef, $receipt->replayed], JSON_THROW_ON_ERROR);
            });
            INTAKE], base_path(), array_intersect_key(getenv(), $this->environment));
        $worker->setInput(json_encode([config()->getMany(['app.key', 'aicore.real_adapters', 'aicore.chatom',
            'aicore.text_sessions']), $args], JSON_THROW_ON_ERROR));
        $worker->start();
        try {
            self::assertTrue($worker->waitUntil(static fn ($type, $out) => $type === Process::OUT && str_contains($out, "ready\n")),
                $worker->getErrorOutput());
            ++$this->counters['deliveries'];
            try {
                $receipt = $accept();
            } catch (UniqueConstraintViolationException|DomainException $race) {
                if ($race instanceof DomainException && $race->getMessage() !== 'TRANSCRIPT_WATERMARK_FENCED') {
                    throw $race;
                }
                $receipt = $accept();
                self::assertTrue($receipt->replayed);
            }
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $other = json_decode(explode("\n", $worker->getOutput(), 2)[1], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([$receipt->turnRef, $receipt->runRef, ! $receipt->replayed], $other);

            return $receipt;
        } finally {
            $worker->stop();
        }
    }

    private function lesson(string $id): void
    {
        if ($id === 'S01') {
            self::assertFalse(config('aicore.prompt_cache_enabled'));
            self::assertFalse(config('contentstudio.knowkit_retrieval_enabled'));
        }
        if ($id === 'S18') {
            self::assertFalse(config('aicore.voice.loqum_enabled'));
            self::assertSame('', config('aicore.voice.driver'));
        }
        $this->port(PaymentGuardPort::class, UnmeteredPaymentGuard::class);
        $this->port(TextLearningJourneyPort::class, DatabaseTextLearningJourney::class);
        $this->port(TextJourneyRecoveryPort::class, DatabaseTextJourneyRecovery::class);
        $this->port(AssistantTranscriptBridgePort::class, MessengerHttpTranscriptBridge::class);
        $this->port(ManagedRuntimePort::class, AgenToolsManagedRuntimeAdapter::class);
        $this->port(AsyncSourceCustodyPort::class, ContentSourceCustodyClient::class);
        [, $material, $entry, $class, $intent] = $this->material();
        $school = $this->school;
        $actor = self::STUDENT;
        $this->authorizeStudent(in_array($id, ['S13', 'S17'], true));
        $channel = $this->privateChannel();
        $authority = app(TranscriptAuthority::class);
        $facts = $authority->current($channel, $actor, 'chatom.intake', null);
        $session = $facts['session_ref'];
        $this->bindLessonContext($facts);
        if (in_array($id, ['S13', 'S17'], true)) {
            $this->session = $channel;
            $this->playout($channel);
            self::assertSame($session, 'edufy:chatom:channel:'.$this->evidence['voice_input']['session']);
        }
        $profile = [
            'channel_ref' => $channel, 'class_id' => $class, 'model_version' => 'guide-1',
            'pricing_decision' => 'free', 'provider' => 'lab', 'deployment_id' => 'fractions@3',
            'profile_digest' => 'sha-256:'.hash('sha256', 'P2'), 'material_digest' => $material['section_hash'],
            'rules_version' => 'guide-1', 'instructions' => implode("\n", $intent->instructions()),
            'selection_revision' => '3', 'consent_ref' => $facts['consent_ref'], 'topic_id' => $entry['topic_id'],
            'entry_id' => $entry['id'], 'section_index' => $material['section_index'], 'material_revision' => $entry['material_revision'],
        ];
        self::assertSame('pilot_admitted', $this->pilot($session, 'A', $profile));
        $journey = app(OrchestrateTextLearningJourney::class);
        $start = fn () => $journey->admitAndStart($school, $session, $actor, $entry['topic_id'], '3',
            $profile['profile_digest'], $material['section_hash'], $facts['consent_ref'], 'fractions@3');
        self::assertSame('admitted', $start()->stage);
        if ($id === 'S04') {
            $this->withdrawal($entry, $profile, $session);

            return;
        }
        $count = in_array($id, ['S01', 'S11', 'S13'], true) ? 2 : 1;
        $this->provider(function () use ($id, $count, $school, $actor, $channel, $facts): void {
            $bridge = app(BridgeAssistantTranscript::class);
            for ($n = 1; $n <= $count; ++$n) {
                $message = (string) Str::uuid7();
                $key = (string) Str::uuid7();
                $text = TutorLabRunCommand::DIALOGUE[2 * ($n - 1)];
                if ($id === 'S13' && $n === 1) {
                    $key = $this->evidence['voice_input']['turn'];
                    $text = $this->evidence['voice_input']['text'];
                }
                $accept = function (string $prompt) use ($bridge, $school, $channel, &$message, $actor, $facts, $n, $key) {
                    ++$this->counters['deliveries'];

                    return $bridge->acceptReceipt($school, $channel, $message, $actor, $facts['assistant_ref'],
                        $n, $key, hash('sha256', $prompt), $prompt);
                };
                $student = $this->transcript('student', $channel, $facts['session_ref'], [
                    'message' => $message, 'sequence' => $n, 'text' => $text, 'operation' => $key, 'concurrent' => $id === 'S02',
                ]);
                $message = $student['messageRef'];
                self::assertNotEmpty($message);
                $receipt = $id === 'S02'
                    ? $this->concurrentIntake([$school, $channel, $message, $actor, $facts['assistant_ref'], $n,
                        $key, hash('sha256', $text), $text], fn () => $accept($text))
                    : $accept($text);
                if ($id === 'S03') {
                    foreach ([[$this->privateChannel(), $actor], [$channel, self::PARENTS[0]]] as [$target, $sender]) {
                        try {
                            $bridge->acceptReceipt($school, $target, $message, $sender, $facts['assistant_ref'],
                                $n, $key, hash('sha256', $text), $text);
                            self::fail('Conflicting target or sender accepted');
                        } catch (WireException $denied) {
                            self::assertSame(ErrorCode::Forbidden, $denied->error);
                        } catch (DomainException $denied) {
                            self::assertContains($denied->getMessage(), ['TEXT_DEPLOYMENT_NOT_ADMITTED', 'TEXT_PILOT_GENERATION_FENCED']);
                        }
                    }
                    try {
                        $accept('Другой вопрос');
                        self::fail('Conflicting receipt accepted');
                    } catch (DomainException $conflict) {
                        self::assertSame('TRANSCRIPT_RECEIPT_CONFLICT', $conflict->getMessage());
                    }
                }
                $advance = fn () => $bridge->advanceToDelivery($school, $channel, $message, $actor, $key);
                if ($id === 'S03') {
                    config(['aicore.providers.lab.model' => 'guide-2']);
                    try {
                        $advance();
                        self::fail('Mismatched model was dispatched');
                    } catch (DomainException $denied) {
                        self::assertSame('TEXT_MODEL_NOT_ADMITTED', $denied->getMessage());
                    }
                    config(['aicore.providers.lab.model' => 'guide-1']);
                }
                $reply = $advance();
                self::assertSame('ready_for_delivery', $reply->stage);
                if ($id === 'S11') {
                    self::assertStringNotContainsString('5/6', $reply->replyText);
                    self::assertSame(app(SocraticOutputGuard::class)->guard(['message' => 'Шаг 1. Ответ: 5/6'])['output']['message'], $reply->replyText);
                } else {
                    self::assertSame(TutorLabRunCommand::DIALOGUE[2 * $n - 1], $reply->replyText);
                }
                $delivery = [
                    'message' => $message, 'sequence' => $n, 'text' => $reply->replyText,
                    'assistant' => $facts['assistant_ref'], 'fence' => $reply->metadata['delivery_fence'],
                ];
                $published = $this->transcript('assistant', $channel, $facts['session_ref'], $delivery);
                if ($id === 'S07') {
                    DB::disconnect();
                    $retry = $advance();
                    self::assertTrue($retry->replayed);
                    self::assertSame($reply->metadata, $retry->metadata);
                    $duplicate = $this->transcript('assistant', $channel, $facts['session_ref'], $delivery);
                    self::assertTrue($duplicate['replayed']);
                    self::assertSame($published['messageRef'], $duplicate['messageRef']);
                    self::assertCount(1, $this->transcript('history', $channel, $facts['session_ref'])['turns']);
                }
                self::assertSame($reply->metadata['delivery_fence'], $published['deliveryFence']);
                self::assertNotSame($message, $published['messageRef']);
                if ($id === 'S18') {
                    self::assertSame('rolled_back', app(ManageTextPilotAdmission::class)->rollbackCohort($school, 'A', 'stop', 1)->state);
                    self::assertSame('pilot_denied', $this->pilot((string) Str::uuid7(), 'A'));
                    $this->revocations[] = 'A:generation-1';
                }
                $ack = $bridge->acknowledgeDelivery($school, $channel, $message, $key, $reply->metadata['delivery_fence']);
                self::assertSame('delivered', $ack->stage);
                if ($id === 'S02') {
                    DB::disconnect();
                    self::assertSame($receipt->turnRef, $accept($text)->turnRef);
                    self::assertSame('delivered', $advance()->stage);
                }
            }
        }, solution: $id === 'S11');
        self::assertSame($count, $this->counters['provider_calls']);
        DB::disconnect();
        if ($id === 'S18') {
            $a = $this->transcript('history', $channel, $session);
            self::assertCount(1, $a['turns']);
            $delivery = app(DatabaseTextJourneyRecovery::class)->latest($school, ['delivery', $channel, $a['turns'][0]['message_ref']]);
            self::assertSame('delivered', $delivery['stage']);
            try {
                $start();
                self::fail('Rolled-back lesson resumed');
            } catch (DomainException $closed) {
                self::assertSame('TEXT_PILOT_GENERATION_FENCED', $closed->getMessage());
            }
            $channel = $this->privateChannel();
            $facts = $authority->current($channel, $actor, 'chatom.intake', null);
            $session = $facts['session_ref'];
            $this->bindLessonContext($facts);
            $profile['channel_ref'] = $channel;
            self::assertSame('pilot_admitted', $this->pilot($session, 'B', $profile));
            $journey->admitAndStart($school, $session, $actor, $entry['topic_id'], '3',
                $profile['profile_digest'], $material['section_hash'], $facts['consent_ref'], 'fractions@3');
            $this->nextLessonTurn($facts, 'guide-1');
            $secret = bin2hex(random_bytes(24));
            config(['aicore.wire.credentials' => [$this->grant('student', $secret, ['ai.learning_sessions.list'])]]);
            $request = new CallContext(CallContext::uuid(), CallContext::uuid(),
                ['type' => 'school', 'owner' => 'ai', 'id' => $school, 'purpose' => 'learning_sessions.list'],
                app(CallContext::class)->actorCredential);
            $route = app(ContractCatalog::class)->operation('ai.learning_sessions.list');
            $response = $this->postJson($route->path, $request->envelope(['school_id' => $school], $route->isCommand()),
                ['Authorization' => 'Bearer '.$secret]);
            $response->assertOk();
            $this->evidence['disabled_voice_http'] = $response->status();
        } else {
            self::assertTrue($start()->replayed);
        }
        $history = $journey->readHistoryAndStatus($school, $session, $actor, $channel);
        $this->counters['turns'] = count($history['turns']);
        $this->counters['responses'] = count(array_unique(array_column($history['turns'], 'reply_message_ref')));
        $visible = $this->transcript('history', $channel, $session);
        self::assertSame($session, $visible['session_id']);
        self::assertSame($channel, $visible['channel_ref']);
        self::assertSame($school, $visible['school_id']);
        self::assertSame(range(1, $count), array_column($visible['turns'], 'turn_sequence'));
        self::assertSame(array_column($history['turns'], 'reply_text'), array_column($visible['turns'], 'reply_text'));
        $this->counters['visible_messages'] = count(array_unique(array_merge(
            array_column($visible['turns'], 'message_ref'), array_column($visible['turns'], 'reply_message_ref')
        )));
        $this->counters['debits'] = AiRunIntent::query()->where('ai_run_intents.school_id', $school)->count();
        self::assertSame(0, $this->counters['debits']);
        self::assertSame($count * 2, $this->counters['visible_messages']);
        self::assertSame(range(1, $count), array_column($history['turns'], 'turn_sequence'));
        if ($id === 'S11') {
            self::assertStringNotContainsString('5/6', json_encode($visible, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            self::assertSame(0, DB::table('ai_publications')->where('tenant_scope', 'school:'.$school)->count());
        } else {
            self::assertSame(array_slice([TutorLabRunCommand::DIALOGUE[1], TutorLabRunCommand::DIALOGUE[3]], 0, $count),
                array_column($history['turns'], 'reply_text'));
        }
        if ($id === 'S02') {
            $source = $visible['turns'][0]['message_ref'];
            $hidden = $this->transcript('hide', $channel, $session, ['message' => $source]);
            self::assertSame([], $hidden['turns']);
            app(VerifyAsyncSourceCustody::class)->invalidate($school, $session, $source, 2, 'message_hidden');
            try {
                $journey->readHistoryAndStatus($school, $session, $actor, $channel);
                self::fail('Hidden trigger disclosed');
            } catch (DomainException $denied) {
                self::assertSame('TEXT_SOURCE_CLOSED', $denied->getMessage());
            }
            ($this->revokeConsent)();
            try {
                $authority->current($channel, $actor, 'chatom.display', null);
                self::fail('Revoked consent admitted');
            } catch (WireException $denied) {
                self::assertSame(ErrorCode::Forbidden, $denied->error);
                self::assertSame('ai.transcript.current_consent_required', $denied->details[0]['reason']);
            }
            $this->revocations[] = 'trigger_and_consent';
        }
        if (in_array($id, ['S03', 'S05'], true)) {
            $denials = [[$school, self::PARENTS[0]]];
            if ($id === 'S05') {
                $otherSchool = (string) Str::uuid7();
                $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/material-passage.php',
                    ['action' => 'seed', 'school' => $otherSchool, 'actor' => $actor]);
                $other = $this->ownerProbe('content', <<<'CONTENT'
                    $entry = app(Edufy\Kernel\Tenancy\TenantContext::class)->runFor(Edufy\Kernel\Tenancy\TenantKey::platform(),
                        fn () => ContentStudio\Domain\Knowledge\Models\KbEntry::factory()->create(['scope_type' => 'org_schools',
                            'scope_id' => $data['school'], 'created_by' => $data['actor'],
                            'content' => ['schema_version' => 1, 'sections' => [['kind' => 'student_safe', 'body' => 'only-B']]]]));
                    echo json_encode($entry->refresh()->only(['id', 'scope_id', 'content']), JSON_THROW_ON_ERROR);
                    CONTENT, ['school' => $otherSchool, 'actor' => $actor]);
                self::assertSame($otherSchool, $other['scope_id']);
                self::assertSame('only-B', $other['content']['sections'][0]['body']);
                self::assertStringNotContainsString('only-B', json_encode([$history, $visible, $material], JSON_THROW_ON_ERROR));
                $denials[] = [$otherSchool, $actor];
            }
            foreach ($denials as [$foreign, $viewer]) {
                try {
                    app(TenantContext::class)->runFor(new TenantKey('school', $foreign),
                        fn () => $journey->executeTurn($foreign, $session, $viewer, $channel, (string) Str::uuid7(),
                            (string) Str::uuid7(), 2, 'question', $profile['profile_digest'], $profile['material_digest'],
                            $profile['consent_ref'], $profile['deployment_id']));
                    self::fail('Private transcript executed');
                } catch (DomainException $closed) {
                    self::assertContains($closed->getMessage(), ['TEXT_PILOT_GENERATION_FENCED', 'TEXT_DEPLOYMENT_NOT_ADMITTED']);
                }
                try {
                    app(TenantContext::class)->runFor(new TenantKey('school', $foreign),
                        fn () => $journey->readHistoryAndStatus($foreign, $session, $viewer, $channel));
                    self::fail('Private transcript disclosed');
                } catch (DomainException $closed) {
                    self::assertContains($closed->getMessage(), ['TEXT_PILOT_GENERATION_FENCED', 'TEXT_DEPLOYMENT_NOT_ADMITTED']);
                }
            }
        }
        if ($id === 'S17') {
            app(\AiCore\Application\Interactive\CloseSession::class)->execute($channel, $actor);
            self::assertSame('ended', AiSession::query()->findOrFail($channel)->status->value);
            self::assertSame($session, $authority->current($channel, $actor, 'chatom.display', null)['session_ref']);
            self::assertTrue($start()->replayed);
            $next = $this->privateChannel();
            $successor = $authority->current($next, $actor, 'chatom.intake', null);
            $profile['selection_revision'] = '4';
            $profile['deployment_id'] = 'fractions@4';
            $profile['model_version'] = 'guide-2';
            $profile['channel_ref'] = $next;
            $profile['consent_ref'] = $successor['consent_ref'];
            self::assertSame('pilot_admitted', $this->pilot($successor['session_ref'], 'A', $profile));
            $link = $journey->continueSession($school, $session, $successor['session_ref'], $actor, (string) Str::uuid7(),
                '4', $profile['profile_digest'], $profile['material_digest']);
            self::assertSame('fractions@4', $link->deploymentId);
            self::assertSame($session, $link->metadata['predecessor_session_id']);
            $this->bindLessonContext($successor);
            $this->nextLessonTurn($successor, 'guide-2');
            $saved = app(DatabaseTextJourneyRecovery::class)->latest($school, ['slot', $successor['session_ref'], 1]);
            self::assertSame('fractions@4', $saved['manifest']['deployment_id']);
            self::assertSame('guide-2', $saved['manifest']['model_version']);
        }
    }
}

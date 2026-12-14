<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\TutorLab;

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
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use AiCore\Infrastructure\AgenTools\AgenToolsManagedRuntimeAdapter;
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
use AiCore\Infrastructure\Voice\VoiceDriverManager;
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
use Illuminate\Contracts\Cache\Repository;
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
use Throwable;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

final class FullS01ToS18QualificationTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const STUDENT = '01920000-0000-7000-8000-0000000000b1';
    private const PARENTS = ['01920000-0000-7000-8000-0000000000b2', '01920000-0000-7000-8000-0000000000b3'];
    private const OUTPUT = '/storage/hybrid/master-plan/phase-05/P5.2';
    private int $seed;
    private string $school;
    private string $session;
    private OwnerApplications $owners;
    private array $bindings = [];
    private array $environment = [];
    private array $evidence = [];
    private array $revocations = [];
    private array $counters = [
        'deliveries' => 0, 'turns' => 0, 'provider_calls' => 0,
        'responses' => 0, 'visible_messages' => 0, 'debits' => 0,
    ];

    /** Keep both the Tutor Lab scenario and the additional P5.2 checks for overlapping IDs. */
    public static function scenarios(): iterable
    {
        yield 'S01' => ['S01', ['lesson']];
        yield 'S02' => ['S02', ['lesson']];
        yield 'S03' => ['S03', ['lesson']];
        yield 'S04' => ['S04', ['retrieval', 'withdrawal']];
        yield 'S05' => ['S05', ['retrieval', 'lesson']];
        yield 'S06' => ['S06', ['lostOutcome']];
        yield 'S07' => ['S07', ['lesson']];
        yield 'S08' => ['S08', ['commerce']];
        yield 'S09' => ['S09', ['handoff', 'lateCost', 'commerce']];
        yield 'S10' => ['S10', ['handoff', 'regenerate']];
        yield 'S11' => ['S11', ['solution', 'deadline', 'crisis']];
        yield 'S12' => ['S12', ['attachment']];
        yield 'S13' => ['S13', ['playout', 'lesson']];
        yield 'S14' => ['S14', ['attachment', 'publication']];
        yield 'S15' => ['S15', ['handoff', 'paidVoice']];
        yield 'S16' => ['S16', ['playout', 'deadline', 'crisis']];
        yield 'S17' => ['S17', ['playout', 'lesson']];
        yield 'S18' => ['S18', ['rollback', 'lesson']];
    }

    #[DataProvider('scenarios')]
    public function test_live_routes(string $id, array $steps): void
    {
        $root = dirname(__DIR__, 6);
        $loader = new ClassLoader;
        $loader->addPsr4('Messenger\\', $root.'/modules/community/Messenger/src');
        $loader->addPsr4('ContentStudio\\', $root.'/modules/content/ContentStudio/src');
        $loader->addPsr4('KnowKit\\', $root.'/.private/knowkit/packages/core/src');
        $loader->addPsr4('KnowKit\\ContextCompilers\\', $root.'/.private/knowkit/packages/context-compilers/src');
        $loader->addPsr4('AgenTools\\Bot\\', $root.'/.private/agentools-platform/packages/agentools-bot/src');
        $loader->register();
        $this->owners = new OwnerApplications;
        $this->seed = crc32(getenv('TEST_RUN_ID').'/'.$id);
        $this->school = in_array($id, ['S12', 'S14'], true)
            ? '01920000-0000-7000-8000-000000000011' : Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy/school/'.$this->seed)->toString();
        $this->session = Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy/session/'.$this->seed)->toString();
        $completed = [];
        $failure = null;
        $version = null;
        try {
            self::assertSame('pgsql', DB::getDriverName());
            $version = (int) DB::scalar('SHOW server_version_num');
            self::assertSame(19, intdiv($version, 10000));
            $this->evidence['scope'] = ['school' => $this->school, 'learner' => self::STUDENT];
            config(['aicore.real_adapters' => array_fill_keys([
                'text_learning_journey', 'text_pilot_admission', 'text_journey_recovery', 'managed_runtime',
                'observation_decision_authority', 'observation_source_custody', 'human_handoff_receiver',
                'assistant_transcript_bridge', 'async_source_custody',
            ], true), 'aicore.paid_profile_enabled' => false, 'aicore.voice.driver' => '',
                'aicore.voice.loqum_enabled' => false, 'aicore.prompt_cache_enabled' => false,
                'contentstudio.knowkit_retrieval_enabled' => false]);
            foreach ($steps as $step) {
                $this->evidence['active_step'] = $step;
                app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => $this->$step($id));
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
            $this->record($id, $completed, $version, $failure);
        }
    }

    private function record(string $id, array $checks, ?int $version, ?Throwable $failure): void
    {
        $dir = dirname(__DIR__, 6).self::OUTPUT;
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $file = $dir.'/tutor-lab-manifest.json';
        $run = getenv('TEST_RUN_ID');
        self::assertNotEmpty($run);
        $previous = is_file($file) ? json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];
        $rows = ($previous['run'] ?? null) === $run ? array_column($previous['scenarios'], null, 'scenario_id') : [];
        $stubs = array_keys(array_filter($this->bindings, static fn (string $class) =>
            preg_match('/Unavailable|Synthetic|Fake|Mock|Stub|Scripted/i', $class) === 1));
        $bindings = array_map(static fn (string $class) => 'real', $this->bindings);
        foreach ($stubs as $port) {
            $bindings[$port] = 'stub';
        }
        // The free CLI's v1 constructor admits ten IDs only. Keep the extra release cases out of CLI dispatch.
        $layer = match ($id) {
            'S06', 'S08', 'S09', 'S10' => 'L3',
            'S15', 'S16', 'S18' => 'L6',
            default => 'L2',
        };
        $row = ['scenario_id' => $id, 'seed' => $this->seed, 'profile_revision' => 'P2', 'test_environment' => $layer,
            'adapter_bindings' => $bindings, 'counters' => $this->counters, 'revocations' => $this->revocations,
            'checks' => $checks];
        if ($bindings !== [] && in_array($id, TutorLabRunManifest::SCENARIOS, true)) {
            $row = (new TutorLabRunManifest($id, $this->seed, 'P2', 'L2', $bindings, $this->counters, $this->revocations, $checks))->jsonSerialize();
        }
        $rows[$id] = $row + ['status' => $failure === null && $stubs === [] && $bindings !== [] ? 'PASS' : 'FAIL',
            'qualification_layer' => $layer, 'server_version_num' => $version, 'adapter_classes' => $this->bindings, 'stubbed_ports' => $stubs,
            'evidence' => $this->evidence, 'failure' => $failure === null ? null : $failure::class];
        ksort($rows);
        $manifest = ['schema' => 'qual.edufy_s01_s18_pg19.v1', 'run' => $run,
            'hidden_stubs' => array_merge(...array_column($rows, 'stubbed_ports')),
            'scenarios' => array_values($rows)];
        $tmp = $file.'.'.$run;
        self::assertNotFalse(file_put_contents($tmp, json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
        self::assertTrue(rename($tmp, $file));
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

    private function rollback(): void
    {
        $b = (string) Str::uuid7();
        self::assertSame('pilot_admitted', $this->pilot($this->session, 'A'));
        self::assertSame('pilot_admitted', $this->pilot($b, 'B'));
        $gate = app(ManageTextPilotAdmission::class);
        self::assertSame('rolled_back', $gate->rollbackCohort($this->school, 'A', 'stop', 1)->state);
        self::assertSame('pilot_denied', $this->pilot($this->session, 'A'));
        self::assertSame('pilot_admitted', $this->pilot($b, 'B'));
        $this->revocations[] = 'A:generation-1';
    }

    private function solution(): void
    {
        $guard = $this->port(SocraticOutputGuard::class, SocraticOutputGuard::class);
        foreach ([['Шаг 1. Ответ: 5/6'], ['Шаг 1. От', 'вет: 5/6']] as $parts) {
            $safe = $guard->guard(['message' => implode('', $parts)]);
            self::assertSame('complete_math_solution', $safe['reason']);
            self::assertStringNotContainsString('5/6', json_encode($safe['output'], JSON_THROW_ON_ERROR));
        }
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
        $preview = $service->prepareHandoff([
            'handoff_key' => $key, 'session_id' => $this->session, 'student_id' => self::STUDENT,
            'school_id' => $this->school, 'actor_id' => self::STUDENT, 'recipient_id' => $teacher,
            'goal' => 'Равные части', 'progress' => 'Две попытки', 'problem' => 'Сложение дробей',
            'materials' => ['A7:2'], 'next_step' => 'Сравнить шестые доли',
        ]);
        self::assertSame(['goal', 'progress', 'problem', 'materials', 'next_step'], array_keys($preview['summary']));
        self::assertSame('prepared', $repo->find($scope, $key)['state']);
        if ($id === 'S15') {
            // Lose the ACK between the receiver commit and the sender's state transition.
            $repo->transition($scope, $key, 'prepared', 'pending_dispatch', self::STUDENT);
            $receiver->submitHandoff($key, $this->session, 'school', $this->school, $teacher,
                $preview['purpose'], $preview['summary'], $preview['confirmation_digest']);
            $repo->transition($scope, $key, 'pending_dispatch', 'delivery_unknown', self::STUDENT);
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
        $this->revocations[] = $closed['state'];
        $this->evidence['claims'] = $events->orderBy('assignment_version')->pluck('assignment_version')->all();
    }

    private function lateCost(): void
    {
        $ledger = $this->port(LeafCostLedgerService::class, LeafCostLedgerService::class);
        $args = ['school:'.$this->school, $this->session, 'attempt-1', 'USD'];
        $pending = ['provider' => 'lab', 'provider_leaf_id' => 'pending', 'kind' => 'unknown_placeholder',
            'source_channel' => 'http_response', 'cost_minor' => null];
        $ledger->record(...[...$args, $pending]);
        self::assertFalse($ledger->aggregate($args[0], $this->session)['complete']);
        $known = ['provider_leaf_id' => 'charge', 'kind' => 'known', 'cost_minor' => 8, 'supersedes' => 'pending'] + $pending;
        $leaf = $ledger->record(...[...$args, $known]);
        $retry = $ledger->record(...[...$args, ['source_channel' => 'webhook'] + $known]);
        self::assertTrue($retry['duplicate']);
        self::assertSame($leaf['leaf_id'], $retry['leaf_id']);
        $ledger->allocateFunding($leaf['leaf_id'], 'capture', $this->session);
        $ledger->allocateFunding($leaf['leaf_id'], 'capture', $this->session);
        self::assertSame(1, DB::table('cllm_funding_allocations')->where('leaf_id', $leaf['leaf_id'])->count());
        $ledger->record(...[...$args, ['provider_leaf_id' => 'refund', 'kind' => 'adjustment_delta',
            'adjusts' => 'charge', 'cost_minor' => -8] + $pending]);
        $total = $ledger->aggregate($args[0], $this->session);
        self::assertTrue($total['complete']);
        self::assertSame(0, $total['total_minor']);
        $this->evidence['cost'] = $total;
    }

    private function publication(): void
    {
        config(['aicore.paid_profile_enabled' => true]);
        $this->port(PaymentGuardPort::class, RunPaymentGuard::class);
        $task = new AiTask(['id' => (string) Str::uuid7(), 'school_id' => $this->school, 'pricing_decision' => 'paid',
            'reservation_id' => (string) Str::uuid7(), 'task_revision' => 1, 'agent_code' => 'lesson_summary', 'credits_cost' => '8.0000']);
        $execution = new AiRunExecution(['id' => (string) Str::uuid7(), 'task_id' => $task->id, 'school_id' => $this->school,
            'agent_code' => $task->agent_code, 'prompt' => 'fractions', 'state' => AiRunExecution::READY]);
        $intent = new AiRunIntent(['id' => (string) Str::uuid7(), 'task_id' => $task->id, 'school_id' => $this->school,
            'agent_code' => $task->agent_code, 'account_ref' => 'school:'.$this->school, 'amount_minor' => 80000,
            'protocol_version' => 'v2', 'controllm_plan' => '{}', 'pricing_decision' => 'paid', 'state' => 'captured',
            'task_revision' => 1, 'reservation_id' => $task->reservation_id, 'settlement_action' => 'capture',
            'settlement_operation_id' => $execution->getKey(), 'route' => RunPaymentGuard::route($task->agent_code),
            'prompt_hash' => hash('sha256', $execution->getAttribute('prompt')), 'settlement_basis' => 'metered', 'settlement_outcome' => 'confirmed']);
        self::assertTrue(RunPaymentGuard::allows($task, $intent, $execution));
        $intent->setAttribute('settlement_basis', 'conservative_timeout');
        self::assertFalse(RunPaymentGuard::allows($task, $intent, $execution));
        $intent->settlement_outcome = 'provisional_timeout';
        self::assertFalse(RunPaymentGuard::allows($task, $intent, $execution));
        self::assertSame(0, DB::table('ai_publications')->where('intent_id', $intent->id)->count());
        // Exercise the unique index on an independent delivery with distinct publication and delivery IDs.
        $otherIntent = (string) Str::uuid7();
        $rows = DB::table('ai_publications')->where('intent_id', $otherIntent);
        $insert = fn () => DB::table('ai_publications')->insert(['tenant_scope' => 'school:'.$this->school,
            'publication_id' => (string) Str::uuid7(), 'intent_id' => $otherIntent, 'intent_version' => 1,
            'task_id' => $task->id, 'task_revision' => 1, 'delivery_id' => (string) Str::uuid7()]);
        $insert();
        try {
            $insert();
            self::fail('A second delivery bypassed UNIQUE(intent_id)');
        } catch (UniqueConstraintViolationException $duplicate) {
            self::assertSame('23505', $duplicate->errorInfo[0]);
        }
        self::assertSame(1, $rows->count());
    }

    private function paidVoice(): void
    {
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
        self::assertSame(0, AiRunIntent::query()->where('school_id', $this->school)->count());
        $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/material-passage.php',
            ['action' => 'seed', 'school' => $this->school, 'actor' => self::STUDENT]);
        $credential = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/material-passage.php',
            ['action' => 'issue', 'actor' => self::STUDENT])['ai'];
        $this->authorizeStudent(true);
        $secret = bin2hex(random_bytes(24));
        config(['aicore.wire.credentials' => [$this->grant('student', $secret, ['ai.voice.utterance'])],
            'aicore.voice.pricing_decision' => 'paid', 'aicore.voice.driver' => 'loqum',
            'aicore.voice.loqum_enabled' => true, 'aicore.voice.profile' => 'lab']);
        DB::table('ai_sessions')->insert(['id' => $this->session, 'school_id' => $this->school,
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
        self::assertContains($response->status(), [403, 422]);
        $this->evidence['paid_voice_http'] = $response->status();
    }

    private function attachment(): void
    {
        $this->port(AsyncSourceCustodyPort::class, ContentSourceCustodyClient::class);
        $custody = app(VerifyAsyncSourceCustody::class);
        $scope = [$this->school, $this->session];
        $file = $this->owners->run('files', 'modules/files/Files/tests/Fixtures/chatom-transcript-files.php', [
            'action' => 'create', 'actor' => self::STUDENT, 'school' => $this->school,
            'message' => (string) Str::uuid7(), 'revision' => 1,
        ]);
        self::assertSame('files_runtime', $file['login']);
        $photo = $file['id'];
        $this->evidence['attachment_sha256'] = $file['sha256'];
        $payload = (string) Str::uuid7();
        self::assertTrue($custody->registerBeforeEncryption(...[...$scope, $payload, $photo, 1, 'lesson.read', 'restricted'])->allowed);
        $custody->invalidate($this->school, $this->session, $photo, 2, 'file_revoked');
        $denied = $custody->dereference($this->school, $this->session, $payload, self::STUDENT, 'lesson.read');
        self::assertFalse($denied->allowed);
        self::assertTrue($denied->redacted);
        self::assertFalse($custody->registerBeforeEncryption(...[...$scope, $payload, 'other', 2, 'lesson.read', 'restricted'])->allowed);
        $this->revocations[] = 'photo:2';
        $this->port(LiveVoiceContinuityPort::class, DatabaseLiveVoiceContinuity::class);
        $audio = app(CoordinateLiveVoiceContinuity::class)->admitUtterance($this->school, $this->session,
            self::STUDENT, 'lab', 'audio', 'item', 'sha-256:'.hash('sha256', 'audio'), 1, 0, 'consent', false);
        self::assertSame('denied_voice_consent_missing', $audio->status);
        self::assertNull($audio->turnId);
    }

    private function playout(): void
    {
        $this->port(VoiceSessionPort::class, VoiceDriverManager::class);
        $this->port(LiveVoiceContinuityPort::class, DatabaseLiveVoiceContinuity::class);
        DB::table('ai_sessions')->insert(['id' => $this->session, 'school_id' => $this->school,
            'student_id' => self::STUDENT, 'initiated_by' => self::STUDENT, 'status' => 'active']);
        $voice = app(CoordinateLiveVoiceContinuity::class);
        $s = $this->school;
        $session = $this->session;
        $admit = $voice->admitUtterance($s, $session, self::STUDENT, 'lab', 'input', 'item',
            'sha-256:'.hash('sha256', 'audio'), 1, 0, 'consent');
        self::assertNull($admit->turnId);
        $events = [['event_id' => 'seg_01', 'position' => 0, 'text' => 'да']];
        try {
            $voice->finalizeUtterance($s, $session, 'input', $events, 1, 0, true);
            self::fail('Interim transcript created a turn');
        } catch (InvalidArgumentException $invalid) {
            self::assertSame('interim_segment_cannot_create_turn_or_effect', $invalid->getMessage());
        }
        $first = $voice->finalizeUtterance($s, $session, 'input', $events, 1, 0);
        $repeat = $voice->finalizeUtterance($s, $session, 'input', $events, 1, 0);
        self::assertNotNull($first->turnId);
        self::assertTrue($repeat->replayed);
        self::assertSame($first->turnId, $repeat->turnId);
        $text = 'Сравни ½ и ⅓ 🔎';
        $bound = $voice->bindPlayoutBeforeTts($s, $session, $admit->utteranceId, 'binding', 'reply',
            1, 'sha-256:'.hash('sha256', $text), 'media', 1200, mb_strlen($text), $text, 1, 0);
        $ranges = [['start' => 0, 'end' => 200], ['start' => 500, 'end' => 730]];
        $cut = $voice->recordPortionOrInterrupt($s, $session, 'binding', 'cancel', 'interrupted',
            $ranges, 730, $bound->generationEpoch, 0, 1, 1, 0, $admit->utteranceId);
        self::assertNull($cut->heardTranscript);
        self::assertSame(730, $cut->interruptedAtMs);
        $summary = ProjectVoiceTranscriptPlayout::summarize($cut->attestedPortions, $cut->interruptedAtMs, 1200, [
            ['word' => 'Сравни', 'start' => 0, 'end' => 190],
            ['word' => 'одну', 'start' => 210, 'end' => 490],
            ['word' => 'вторую', 'start' => 510, 'end' => 720],
        ]);
        self::assertSame(430, $summary['union_played_ms']);
        self::assertSame(200, $summary['contiguous_prefix_ms']);
        self::assertSame(300, $summary['unknown_gap_ms']);
        self::assertSame(470, $summary['unplayed_tail_ms']);
        self::assertSame('confirmed_prefix', $summary['heard_certainty']);
        self::assertSame('Сравни', $summary['heard_transcript']);
        self::assertSame([['word' => 'вторую', 'start' => 510, 'end' => 720, 'certainty' => 'partial']], $summary['possibly_heard']);
        $this->bindings['playout'] = ProjectVoiceTranscriptPlayout::class;
        $this->evidence['playout'] = $summary;
        $this->counters['voice_turns'] = count(array_unique([$first->turnId, $repeat->turnId]));
        try {
            $voice->recordPortionOrInterrupt($s, $session, 'binding', 'late', 'played', $ranges, null,
                $bound->generationEpoch, 0, 2, 1, 0, $admit->utteranceId);
            self::fail('Late playout was accepted');
        } catch (WireException $denied) {
            self::assertSame(ErrorCode::StaleRevision, $denied->error);
        }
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
        $port = new HttpCommerceReservations(new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'),
            new OwnerEndpoint('ai', 'commerce', $url, $secret, testing: true)));
        $this->bindings[CommerceReservations::class] = $port::class;

        return $port;
    }

    private function commerce(string $id): void
    {
        $path = 'modules/commerce/Billing/tests/Fixtures/ai-reservation.php';
        $port = $this->commerceClient();
        foreach ($id === 'S08' ? ['release', 'capture'] : ['capture'] as $action) {
            $school = (string) Str::uuid7();
            $seed = $this->owners->run('commerce', $path, ['action' => 'seed', 'school' => $school]);
            self::assertSame('commerce_runtime', $seed['login']);
            $op = (string) Str::uuid7();
            $reserve = fn () => $port->reserve($op, 'school:'.$school, 80000, 'ai.run:lesson_summary', 900);
            $reservation = $reserve();
            self::assertSame('reserved', $reservation->outcome);
            $ref = $reservation->reservationId;
            self::assertNotNull($ref);
            self::assertSame($ref, $reserve()->reservationId);
            if ($id === 'S08') {
                $this->owners->run('commerce', 'modules/commerce/Billing/tests/Fixtures/ai-lease.php',
                    ['action' => 'lease', 'reservation' => $ref, 'until' => now()->subSecond()->toIso8601String()]);
                self::assertSame('expired', $port->status($ref)->outcome);
                self::assertSame('rejected', $port->reserve((string) Str::uuid7(), 'school:'.$school,
                    20001, 'ai.run:lesson_summary', 900)->outcome);
            }
            $settle = (string) Str::uuid7();
            if ($action === 'capture') {
                $port->capture($settle, $ref, 80000); // Discard the first ACK.
                self::assertSame('captured', $port->status($ref)->outcome);
                self::assertSame('captured', $port->capture($settle, $ref, 80000)->outcome);
            } else {
                self::assertSame('released', $port->release($settle, $ref)->outcome);
            }
            $stored = $this->owners->run('commerce', $path, ['action' => 'inspect', 'account' => $seed['account']]);
            self::assertSame(['balance' => $action === 'capture' ? '2.0000' : '10.0000',
                'reservations' => 1, 'captures' => (int) ($action === 'capture')], $stored);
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
        // Keep the 300/301 second comparison independent of network latency and provider clocks.
        foreach ([[300, 300, false], [301, 300, true], [300, 240, true]] as [$seconds, $sla, $breach]) {
            $clock = DB::selectOne("select now() as detected_at, now() + (? * interval '1 second') as receipt_received_at", [$seconds]);
            $sample = new AiCrisisEvent;
            $sample->setRawAttributes((array) $clock + ['sla_seconds' => $sla, 'notification_receipt_event_id' => (string) Str::uuid7()]);
            self::assertSame($breach, $metrics->isBreached($sample, $this->school));
            $sample->notification_receipt_event_id = null;
            self::assertTrue($metrics->isBreached($sample, $this->school));
        }
    }

    private function crisis(): void
    {
        AiPolicy::forPlatform();
        AiPolicy::forSchool($this->school);
        OwnerRuntimeFixture::connect();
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
        $fixture = 'modules/notifications/Notifications/tests/Fixtures/crisis-inbox.php';
        $this->owners->run('notifications', $fixture, ['action' => 'configure', 'school' => $this->school,
            'parents' => self::PARENTS], $env);

        $baseline = $this->backlog();
        $ordinary = Queue::connection('database');
        $id = app(ReportCrisisEvent::class)->execute(new CrisisReportData(studentId: self::STUDENT, schoolId: $this->school,
            triggerSource: 'synthetic_test', category: 'self_harm', actionTaken: 'notify_staff',
            sourceType: 'synthetic', sourceRef: $this->session));
        $event = AiCrisisEvent::query()->findOrFail($id);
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
        $this->evidence['crisis'] = ['seconds' => (float) $elapsed, 'backlog' => $ordinary->size('default') - $baseline,
            'inboxes' => count($delivery['parents']), 'receipt' => $event->notification_receipt_event_id];
    }

    private function retrieval(): void
    {
        config(['contentstudio.knowkit_retrieval_enabled' => true, 'aicore.prompt_cache_enabled' => true]);
        $scope = 'school:'.$this->school;
        $proof = hash('sha256', $scope.self::STUDENT);
        $search = new DirectKnowKitRetrievalAdapter(config('contentstudio.knowkit_retrieval_enabled'), new AtomicFormulaGraphemeGuard);
        $cache = new HmacPromptPrefixCache(CacheSemantics::LocalRadixPrefix, app(Repository::class), new Canonicalizer);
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
        $hits = $query();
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
    private function provider(callable $work, bool $disconnect = false): void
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
                echo json_encode([$input['attempt_id'], $input['model'], hash('sha256', $input['input'])])."\n";
                if (!$argv[2]) {
                    $reply = match ($input['input']) {
                        $dialogue[0] => $dialogue[1], $dialogue[2] => $dialogue[3],
                    };
                    $body = json_encode(['delta' => $reply, 'finish_reason' => 'stop',
                        'usage' => ['input_tokens' => 20, 'output_tokens' => 10]], JSON_THROW_ON_ERROR);
                    fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\ndata: $body\n\n");
                }
                fclose($conn);
            }
            SERVER, json_encode(TutorLabRunCommand::DIALOGUE, JSON_THROW_ON_ERROR), (string) (int) $disconnect]);
        $server->start();
        try {
            self::assertTrue($server->waitUntil(static fn ($type, $out) => $type === Process::OUT && str_contains($out, "\n")));
            $url = 'http://'.trim($server->getOutput());
            config(['aicore.providers.lab' => ['url' => $url, 'credential' => 'loopback', 'model' => 'guide-1']]);
            app()->instance(ModelPort::class, new ThinHttpSseModelPort($url));
            $this->port(ModelPort::class, ThinHttpSseModelPort::class);
            $this->evidence['external_provider'] = 'isolated HTTP/SSE';
            $work();
        } finally {
            $server->stop();
            $received = array_slice(explode("\n", trim($server->getOutput())), 1);
            $this->counters['provider_calls'] = count($received);
            $this->evidence['requests'] = array_map(static fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $received);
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
        }, true);
        self::assertSame(1, $this->counters['provider_calls']);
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
            self::assertSame(TutorLabRunCommand::DIALOGUE[1], $second['reply']);
            try {
                $again();
                self::fail('Repeated command dispatched twice');
            } catch (UniqueConstraintViolationException $duplicate) {
                self::assertSame('23505', $duplicate->errorInfo[0]);
            }
            $previous = $journal->latest($this->school, ['slot', $this->session, 1]);
            self::assertNotSame($previous['attempt'], $second['attempt']);
            self::assertSame('O2', $journal->latest($this->school, ['slot', $this->session, 2])['operation']);
            $this->evidence['attempts'] = [$previous['attempt'], $second['attempt']];
        });
        self::assertSame(2, $this->counters['provider_calls']);
    }

    private function endpoint(string $owner, string $url, string $secret): void
    {
        foreach (['URL' => $url, 'CREDENTIAL' => $secret] as $suffix => $value) {
            $name = 'AI_'.$owner.'_'.$suffix;
            $this->environment[$name] = getenv($name);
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
            $this->grant('community', $community, ['identity.consent.grant', 'identity.principal.resolve']),
        ], router: 'modules/identity/Identity/tests/Fixtures/transcript-consent-router.php');
        $this->endpoint('IDENTITY', $identity, $ai);
        $this->endpoint('SCHOOL', $this->owners->serve('school', [
            $this->grant('ai', $school, ['school.actor_context.resolve']),
        ]), $school);
        $writer = new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'),
            new OwnerEndpoint('community', 'identity', $identity, $community, testing: true));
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
        if (! $voice) {
            $url = $this->owners->serve('community', [$this->grant('ai', $ai, ['community.visibility.check'])], [
                'MESSENGER_CHATOM_ENABLED' => 'true', 'COMMUNITY_IDENTITY_URL' => $identity,
                'COMMUNITY_IDENTITY_CREDENTIAL' => $community,
            ]);
            config(['aicore.chatom.enabled' => true, 'aicore.chatom.assistant_ref' => 'fractions-v3',
                'aicore.chatom.community_url' => $url, 'aicore.chatom.community_credential' => $ai]);
        }
    }

    private function material(): array
    {
        OwnerRuntimeFixture::connect();
        $issue = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/material-passage.php',
            ['action' => 'issue', 'actor' => self::STUDENT]);
        $class = $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/material-passage.php',
            ['action' => 'seed', 'school' => $this->school, 'actor' => self::STUDENT])['class'];
        $this->owners->run('platform', 'modules/platform/Platform/tests/Fixtures/policy-snapshot.php', ['action' => 'seed']);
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

    private function withdrawal(): void
    {
        [$read, $passage, $entry] = $this->material();
        $runtime = $this->runtime();
        $transition = function (string $edge) use ($entry): void {
            $response = $this->owners->run('content', 'modules/content/ContentStudio/tests/Fixtures/material-passage.php',
                ['action' => 'source_transition', 'actor' => self::STUDENT, 'source_id' => $entry['source_id'], 'edge' => $edge]);
            self::assertFalse($response['refused']);
        };
        $this->provider(function () use ($runtime, $read, $transition, $passage): void {
            foreach (['before_send', 'before_publish'] as $boundary) {
                self::assertSame(MaterialPassageStatus::Available, $read()->status);
                $check = function (string $stage) use ($read, $boundary, $transition): void {
                    if ($stage === $boundary) {
                        $transition('reopen');
                    }
                    $current = $read();
                    if ($stage === $boundary) {
                        self::assertSame(MaterialPassageStatus::Denied, $current->status);
                        throw new DomainException('TEXT_MATERIAL_REVOKED');
                    }
                    self::assertSame(MaterialPassageStatus::Available, $current->status);
                };
                try {
                    $this->invoke($runtime, $boundary, 1, 1, fn () => $check('before_send'),
                        function (string $text) use ($check): string {
                            $check('before_publish');

                            return $text;
                        }, $passage['text']);
                    self::fail('Revoked material escaped publication guard');
                } catch (DomainException $closed) {
                    self::assertSame('TEXT_MATERIAL_REVOKED', $closed->getMessage());
                    $this->revocations[] = $boundary;
                }
                if ($boundary === 'before_send') {
                    self::assertNull(app(DatabaseTextJourneyRecovery::class)->latest($this->school, ['slot', $this->session, 1]));
                    $transition('approve');
                }
            }
        });
        self::assertSame(1, $this->counters['provider_calls']);
        self::assertSame(0, DB::table('ai_publications')->where('tenant_scope', 'school:'.$this->school)->count());
    }

    /** Read and write through Messenger's own container and the runner's community runtime login. */
    private function transcript(string $action, string $channel, string $session, array $turn = []): array
    {
        $root = dirname(__DIR__, 6);
        $runtimes = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS') ?: '{}', true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('testing', getenv('APP_ENV'));
        self::assertArrayHasKey('community', $runtimes);
        $runtime = $runtimes['community'];
        $worker = new Process([PHP_BINARY, '-r', <<<'MESSENGER'
            require 'tools/testing/OwnerApplications.php';
            Edufy\Tools\Testing\OwnerApplications::boot('community');
            [$action, $school, $learner, $ref, $session, $turn] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $channel = new Messenger\Contracts\MessengerChannelRef($ref);
            $context = app(Edufy\Kernel\Tenancy\TenantContext::class);
            $context->runFor(new Edufy\Kernel\Tenancy\TenantKey('school', $school), function () use (
                $action, $school, $learner, $channel, $session, $turn
            ) {
                $port = app(Messenger\Contracts\TextJourneyTranscriptPort::class);
                echo $port::class."\n";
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
            MESSENGER], $root, [
            'EDUFY_TEST_APP' => $root.'/apps/community', 'EDUFY_TEST_PROVIDERS' => '',
            'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'], 'DB_SCHEMA' => 'community',
            'EDUFY_TEST_DB_OWNER' => $runtime['database_owner'], 'EDUFY_TEST_DATABASE' => 'guarded',
            'TEST_QUEUE_MODE' => 'database', 'MESSENGER_CHATOM_ENABLED' => 'true',
        ]);
        $worker->setInput(json_encode([$action, $this->school, self::STUDENT, $channel, $session, $turn], JSON_THROW_ON_ERROR));
        $worker->run();
        $output = explode("\n", $worker->getOutput(), 2);
        if ($output[0] !== '') {
            $this->bindings[TextJourneyTranscriptPort::class] = $output[0];
        }
        self::assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
        self::assertCount(2, $output);
        self::assertTrue(is_a($output[0], TextJourneyTranscriptPort::class, true));

        return json_decode($output[1], true, flags: JSON_THROW_ON_ERROR);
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
        $channel = (string) Str::uuid7();
        $school = $this->school;
        $actor = self::STUDENT;
        $this->authorizeStudent(false);
        $authority = app(TranscriptAuthority::class);
        $facts = $authority->current($channel, $actor, 'chatom.intake', null);
        $session = $facts['session_ref'];
        $profile = [
            'channel_ref' => $channel, 'class_id' => $class, 'model_version' => 'guide-1',
            'pricing_decision' => 'free', 'provider' => 'lab', 'deployment_id' => 'fractions@3',
            'profile_digest' => 'sha-256:'.hash('sha256', 'P2'), 'material_digest' => $material['section_hash'],
            'rules_version' => 'guide-1', 'instructions' => implode("\n", $intent->instructions()),
            'selection_revision' => '3', 'consent_ref' => $facts['consent_ref'], 'topic_id' => $entry['topic_id'],
            'entry_id' => $entry['id'], 'section_index' => $material['section_index'], 'material_revision' => $entry['material_revision'],
        ];
        self::assertSame('pilot_admitted', $this->pilot($session, $id === 'S18' ? 'B' : 'A', $profile));
        $journey = app(OrchestrateTextLearningJourney::class);
        $start = fn () => $journey->admitAndStart($school, $session, $actor, $entry['topic_id'], '3',
            $profile['profile_digest'], $material['section_hash'], $facts['consent_ref'], 'fractions@3');
        self::assertSame('admitted', $start()->stage);
        $count = in_array($id, ['S01', 'S18'], true) ? 2 : 1;
        $this->provider(function () use ($id, $count, $school, $actor, $channel, $facts): void {
            $bridge = app(BridgeAssistantTranscript::class);
            for ($n = 1; $n <= $count; ++$n) {
                $message = (string) Str::uuid7();
                $key = (string) Str::uuid7();
                $text = TutorLabRunCommand::DIALOGUE[2 * ($n - 1)];
                $accept = function (string $prompt) use ($bridge, $school, $channel, $message, $actor, $facts, $n, $key) {
                    ++$this->counters['deliveries'];

                    return $bridge->acceptReceipt($school, $channel, $message, $actor, $facts['assistant_ref'],
                        $n, $key, hash('sha256', $prompt), $prompt);
                };
                $student = $this->transcript('student', $channel, $facts['session_ref'], [
                    'message' => $message, 'sequence' => $n, 'text' => $text, 'operation' => $key,
                ]);
                self::assertSame($message, $student['messageRef']);
                $receipt = $accept($text);
                if ($id === 'S02') {
                    self::assertSame($receipt->turnRef, $accept($text)->turnRef);
                }
                if ($id === 'S03') {
                    try {
                        $accept('Другой вопрос');
                        self::fail('Conflicting receipt accepted');
                    } catch (DomainException $conflict) {
                        self::assertSame('TRANSCRIPT_RECEIPT_CONFLICT', $conflict->getMessage());
                    }
                }
                $advance = fn () => $bridge->advanceToDelivery($school, $channel, $message, $actor, $key);
                $reply = $advance();
                self::assertSame('ready_for_delivery', $reply->stage);
                self::assertSame(TutorLabRunCommand::DIALOGUE[2 * $n - 1], $reply->replyText);
                if ($id === 'S07') {
                    DB::disconnect();
                    $retry = $advance();
                    self::assertTrue($retry->replayed);
                    self::assertSame($reply->metadata, $retry->metadata);
                }
                $published = $this->transcript('assistant', $channel, $facts['session_ref'], [
                    'message' => $message, 'sequence' => $n, 'text' => $reply->replyText,
                    'assistant' => $facts['assistant_ref'], 'fence' => $reply->metadata['delivery_fence'],
                ]);
                self::assertSame($reply->metadata['delivery_fence'], $published['deliveryFence']);
                self::assertNotSame($message, $published['messageRef']);
                $ack = $bridge->acknowledgeDelivery($school, $channel, $message, $key, $reply->metadata['delivery_fence']);
                self::assertSame('delivered', $ack->stage);
                if ($id === 'S02') {
                    DB::disconnect();
                    self::assertSame($receipt->turnRef, $accept($text)->turnRef);
                    self::assertSame('delivered', $advance()->stage);
                }
            }
        });
        self::assertSame($count, $this->counters['provider_calls']);
        DB::disconnect();
        self::assertTrue($start()->replayed);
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
        $this->counters['debits'] = AiRunIntent::query()->where('school_id', $school)->count();
        self::assertSame(0, $this->counters['debits']);
        self::assertSame($count * 2, $this->counters['visible_messages']);
        self::assertSame(range(1, $count), array_column($history['turns'], 'turn_sequence'));
        self::assertSame(array_slice([TutorLabRunCommand::DIALOGUE[1], TutorLabRunCommand::DIALOGUE[3]], 0, $count),
            array_column($history['turns'], 'reply_text'));
        if ($id === 'S05') {
            foreach ([[$school, self::PARENTS[0]], [(string) Str::uuid7(), $actor]] as [$foreign, $viewer]) {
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
            $next = (string) Str::uuid7();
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
        }
    }
}

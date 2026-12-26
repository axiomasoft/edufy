<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Carbon\CarbonImmutable;
use Closure;
use ControLlm\Application\Metering\Signing\Ed25519SnapshotSigner;
use ControLlm\Domain\Dto\Metering\CreditPolicy;
use ControLlm\Domain\Dto\Metering\RateCardEntry;
use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Files\Infrastructure\Tenancy\FilesVaulterCarrierRule;
use Files\Infrastructure\Vaulter\Ai;
use Files\Infrastructure\Vaulter\Gating;
use Files\Tests\Support\FixedActor;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use stdClass;
use Symfony\Component\Process\Process;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\LlmPort;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Data\CallContext as OfficeContext;
use Vaulter\Ai\Core\Data\HostProfile;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Jobs\ResumeOfficeRun;
use Vaulter\Ai\Core\Operations\RunStateReducer;
use Vaulter\Ai\Core\Operations\StepCommitCoordinator;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Documents\Schema\AiDocumentsSchema;
use Vaulter\Collaboration\Persistence\CommandActor;
use Vaulter\Collaboration\Persistence\CommandJournal;
use Vaulter\Collaboration\Revocation\ControlConsumer;
use Vaulter\Collaboration\Revocation\ControlTransport;
use Vaulter\Collaboration\Revocation\PermissionVersions;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Enums\Documents\DocumentWriteMode;
use Vaulter\Drive\Enums\Events\DriveEventType;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Exchange\Contracts\DocxExchangeRuntime;
use Vaulter\EditorPro\Review\Enums\PinReason;
use Vaulter\EditorPro\Review\Repositories\RevisionPinRepository;
use Vaulter\Events\Outbox\DeliveryControl;
use Vaulter\Events\Outbox\OutboxEnvelope;
use Vaulter\Sheets\Content\WorkbookCodec;
use Vaulter\Sheets\Contracts\WorkbookExchangeRuntime;
use Vaulter\Sheets\Contracts\WorkbookOperations;
use Vaulter\Sheets\Contracts\WorkbookRuntime;
use Vaulter\Sheets\Data\WorkbookCommand;
use Vaulter\Sheets\Exchange\ExchangeActorScope;
use Vaulter\Sheets\Exchange\ExchangeWire;
use Vaulter\Sheets\Exchange\WorkbookExchange;
use Vaulter\Sheets\Jobs\RunWorkbookCommand;
use Vaulter\Sheets\Jobs\RunWorkbookExchange;
use Vaulter\Sheets\Realtime\WorkbookRoomSession;
use Vaulter\Sheets\Runtime\CanonicalJson;
use Vaulter\Sheets\Support\HostKeyIdentity;
use Vaulter\ValueObjects\Access\Actor;

require_once __DIR__.'/DocumentVaultWireTest.php';

final class VaulterSatellitesIntegrationTest extends DocumentVaultWireCase
{
    private const FEATURES = ['vaulter.ai.documents', 'vaulter.ai.sheets', 'vaulter.collab.realtime',
        'vaulter.editor_pro.review', 'vaulter.sheets.realtime'];

    private string $fixtureRoot;

    private ContractCatalog $fixture;

    private ?Process $roomServices = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = (string) Str::uuid7();
        $this->fixtureRoot = storage_path('framework/testing/satellite-contracts-'.Str::uuid());
        File::ensureDirectoryExists($this->fixtureRoot);
        $live = app(ContractCatalog::class)->contractsDir;
        File::copyDirectory($live.'/_shared', $this->fixtureRoot.'/_shared');
        $examples = dirname(__DIR__, 5).'/plan/packs-int/examples/contracts';
        $ai = json_decode(File::get($examples.'/ai_runs_v1_extensions.json'), flags: JSON_THROW_ON_ERROR);
        $commerce = json_decode(File::get($examples.'/commerce_admin_and_entitlements_operations.json'), flags: JSON_THROW_ON_ERROR);
        foreach ([...array_values(get_object_vars($ai->owners)), $commerce] as $owner) {
            $dir = $this->fixtureRoot.'/'.$owner->owner.'/http/v1';
            File::ensureDirectoryExists($dir);
            File::copyDirectory($live.'/'.$owner->owner.'/http/v1', $dir);
            File::put($dir.'/operations.json', json_encode($owner, JSON_THROW_ON_ERROR));
            foreach ($owner->schemas as $name => $schema) {
                File::put($dir.'/'.$name, json_encode($schema, JSON_THROW_ON_ERROR));
            }
        }
        $this->fixture = new ContractCatalog($this->fixtureRoot);
    }

    protected function tearDown(): void
    {
        $this->roomServices?->stop();
        if (isset($this->fixtureRoot)) {
            File::deleteDirectory($this->fixtureRoot);
        }
        parent::tearDown();
    }

    private function transport(string $owner, Closure $respond, ?ContractCatalog $catalog = null): WireClient
    {
        $catalog ??= $this->fixture;
        $http = new Client(['handler' => function (RequestInterface $request) use ($catalog, $owner, $respond) {
            $op = $catalog->byPath($owner, $request->getUri()->getPath());
            self::assertNotNull($op);
            $envelope = json_decode((string) $request->getBody(), flags: JSON_THROW_ON_ERROR);
            self::assertSame([], $catalog->validator()->validate($envelope, $op->requestSchemaId));
            $response = $respond($op, $envelope);
            $response->operation_id = $envelope->operation_id;
            $wire = new Response($op->successStatus, ['Content-Type' => 'application/json'],
                json_encode($response, JSON_THROW_ON_ERROR));
            if ($op->id === 'ai.runs.events.read') {
                Ai\EdufyControLlmPort::assertEventCursor($wire);
            }

            return Create::promiseFor($wire);
        }]);

        return new WireClient($catalog, new OwnerEndpoint('files', $owner, 'http://fixture', str_repeat('x', 40), true), http: $http);
    }

    private function entitlementPort(): Gating\TenantFeatureEntitlementPort
    {
        return new Gating\TenantFeatureEntitlementPort($this->transport('commerce', function ($op, $request) {
            self::assertSame('user:'.strtolower(FixedActor::ACCOUNT), $request->payload->actor_ref);
            self::assertSame(['school_lesson'], $request->payload->service_contexts);
            $response = $op->examples['response'];
            $result = $response->data->result;
            $result->features = new stdClass;
            foreach ($request->payload->feature_keys as $key) {
                $result->features->{$key} = (object) [
                    'outcome' => $request->scope->id === $this->school ? 'allow' : 'deny',
                    'reason' => 'plan_entitled', 'evaluated_attributes' => new stdClass,
                ];
            }

            return $response;
        }));
    }

    public function test_s26_all_five_features_across_school_frames_in_one_process(): void
    {
        $routes = $this->app['router']->getRoutes();
        foreach (['vaulter-ai.operations' => 'vaulter.ai.documents,vaulter.ai.sheets',
            'vaulter-ai.workspace.runs.show' => 'vaulter.ai.documents,vaulter.ai.sheets',
            'vaulter.v1.review.pins.store' => 'vaulter.editor_pro.review', 'vaulter.v1.exchange.jobs.store' => 'vaulter.editor_pro.review',
            'vaulter.sheets.realtime.session' => 'vaulter.sheets.realtime', 'vaulter.sheets.v1.commit' => 'vaulter.sheets.realtime'] as $name => $keys) {
            $route = $routes->getByName($name);
            self::assertNotNull($route, $name);
            self::assertContains(Gating\RequireTenantVaulterFeatureMiddleware::class.':'.$keys, $route->middleware());
        }
        $port = $this->entitlementPort();
        foreach ([$this->school => 200, CallContext::uuid() => 403] as $school => $expected) {
            app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($port, $expected) {
                $request = Request::create('/integration');
                $request->attributes->set('edufy_actor_ref', strtoupper(FixedActor::ACCOUNT));
                foreach (self::FEATURES as $feature) {
                    $ok = static fn () => response('OK');
                    $middleware = new Gating\RequireTenantVaulterFeatureMiddleware($port);
                    self::assertSame($expected, $middleware->handle($request, $ok, $feature)->getStatusCode());
                    $outage = new Gating\RequireTenantVaulterFeatureMiddleware(new Gating\TenantFeatureEntitlementPort(null));
                    self::assertSame(503, $outage->handle($request, $ok, $feature)->getStatusCode());
                }
            });
        }
    }

    public function test_boot_installed_schema_matches_the_exact_files_carriers(): void
    {
        app(AiDocumentsSchema::class)->assertSameConnectionAsCore();
        self::assertFalse(config('packman.schema.auto_load_migrations'));
        $expected = array_values(array_filter((new FilesVaulterCarrierRule)->tables(), fn ($t) => str_starts_with($t, 'v_')));
        self::assertCount(83, array_diff($expected, ['v_ai_run_delegations']));
        $actual = DB::select("SELECT tablename FROM pg_catalog.pg_tables WHERE schemaname = 'files' AND left(tablename, 2) = 'v_'");
        self::assertEqualsCanonicalizing($expected, array_column($actual, 'tablename'));
        $name = DB::connection()->getName();
        config(['database.connections.p35_alias' => config('database.connections.'.$name), 'vaulter-ai.database.connection' => 'p35_alias']);
        $this->expectException(\RuntimeException::class);
        app(AiDocumentsSchema::class)->assertSameConnectionAsCore();
    }

    private function materialsDrive(): string
    {
        $result = $this->success($this->wire('files.documents.store_immutable', $this->payload(profile: 'school-materials')));

        return $result['drive_id'];
    }

    public function test_e2e21_docx_round_trip_and_review_pin(): void
    {
        $runtime = app(DocxExchangeRuntime::class);
        $dir = dirname(__DIR__, 5).'/.private/vaulter-editor-pro/tests/corpus/docx';
        $drive = $this->materialsDrive();
        foreach (['discussions' => 'd3-discussions', 'revisions' => 'd4-revisions'] as $profile => $file) {
            $import = $runtime->importDocx(File::get($dir.'/'.$file.'.docx'), $profile, options: ['stripSectionAndReviewMetadata' => false]);
            self::assertFalse($import->blocked);
            self::assertNotEmpty($import->{$profile});
            $export = $runtime->exportDocx($import->document, $profile, discussions: $import->discussions,
                options: ['projection' => 'review'], sections: $import->sections, revisions: $import->revisions);
            self::assertFalse($export->blocked);
            $again = $runtime->importDocx($export->docxBytes, $profile);
            self::assertCount(count($import->{$profile}), $again->{$profile});
            $this->within(function () use ($drive, $profile, $again) {
                $docs = app(DocumentsManager::class)->forContext(DriveContext::system(Drive::findOrFail($drive), 'files.satellite-integration'));
                $doc = $docs->create($profile, 'vaulter/rich-text', $again->document);
                $revision = $docs->snapshot($doc);
                $pins = app(RevisionPinRepository::class);
                $pins->upsert($revision->id, $revision->documentId, $this->school, PinReason::ReviewBase, 1, 1, 'user:'.FixedActor::ACCOUNT);
                self::assertContains($revision->id, $pins->protectedRevisionIds($revision->documentId));
            });
        }
    }

    private function exchange(string $operation, string $format, string $bytes): string
    {
        return ExchangeWire::decodeOutput(app(WorkbookExchangeRuntime::class)->exchange((object) [
            'version' => 1, 'request_id' => CallContext::uuid(), 'operation' => $operation, 'format' => $format,
            'profile_id' => WorkbookCodec::PROFILE, 'input_sha256' => hash('sha256', $bytes),
            'input_b64' => base64_encode($bytes), 'options' => new stdClass,
        ]));
    }

    public function test_e2e22_s25_csv_xlsx_formulas_and_cyrillic(): void
    {
        $values = ["=CMD|' /C calc'!A0", '+1+1', '-1-1', '@SUM(A1)', "\ttext", "\rtext"];
        $csv = '"'.implode('","', $values).'",Привет,42'."\r\n";
        $workbook = $this->exchange('import', 'csv', $csv);
        $data = json_decode($workbook, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ruRU', $data->native->locale);
        $row = $data->native->sheets->sheet_1->cellData->{'0'};
        foreach ($values as $col => $value) {
            self::assertSame("'".$value, $row->{(string) $col}->v);
        }
        $command = app(WorkbookRuntime::class)->exchange((object) [
            'version' => 1, 'request_id' => CallContext::uuid(), 'operation' => 'apply',
            'base' => (object) ['generation' => 0, 'position' => 1, 'sha256' => hash('sha256', $workbook)],
            'profile_id' => WorkbookCodec::PROFILE, 'workbook' => $data, 'commands' => [(object) [
                'kind' => 'set_formula', 'sheet_id' => 'sheet_1', 'row' => 1, 'column' => 9, 'expected' => null, 'formula' => '=H1+1',
            ]],
        ]);
        self::assertTrue($command->ok);
        $workbook = CanonicalJson::encode($command->workbook);
        $xlsx = $this->exchange('export', 'xlsx', $workbook);
        self::assertStringStartsWith('PK', $xlsx);
        $export = $this->exchange('export', 'csv', $this->exchange('import', 'xlsx', $xlsx));
        self::assertStringContainsString('Привет', $export);
        self::assertStringContainsString('43', $export);
    }

    public function test_e2e24_dispatch_encrypted_delegation_two_page_stream_resume_and_expiry(): void
    {
        $actor = FixedActor::ACCOUNT;
        $school = $this->school;
        $now = new DateTimeImmutable('2026-11-29T12:00:00Z');
        $identity = $this->transport('identity', function ($op, $request) use (&$now, $actor, $school) {
            $response = $op->examples['response'];
            if ($op->id === 'identity.principals.delegate_async_run') {
                self::assertSame('query', $op->kind);
                self::assertSame(900, $request->payload->ttl_seconds);
                self::assertSame(['app.vaulter.ai.use'], $request->payload->permissions);
                self::assertSame(Ai\FilesRunDelegationCredentialProvider::DEFAULT_OPERATIONS, $request->payload->operations);
                $grant = $response->data->result;
                $grant->school_id = $school;
                $grant->account_id = $actor;
                $grant->run_id = $request->payload->run_id;
                $grant->expires_at = $now->modify('+3600 seconds')->format(DATE_ATOM);
            } else {
                self::assertSame('identity.principals.revoke_delegation', $op->id);
            }

            return $response;
        });
        $this->inSchool(function () use ($school, $actor, $identity, &$now) {
            $clock = static function () use (&$now) {
                return $now;
            };
            $credentials = new Ai\FilesRunDelegationCredentialProvider(app(Ai\RunDelegationStore::class), $identity, $clock);
            $turns = app(Ai\VaulterAiTurnAttemptStore::class);
            $policy = $this->createStub(HostPolicy::class);
            $profile = new HostProfile('documents', 'edufy-controllm', 'fixture', [], ApprovalMode::Human,
                maxTokens: 1000, maxCostMicros: 250000, inputCostMicrosPerMillion: 150000, outputCostMicrosPerMillion: 600000);
            $policy->method('profile')->willReturn($profile);
            $dispatcher = new Ai\OfficeRunDispatcher($policy, $credentials, $turns, app(Ai\OfficeRunQueueDispatcher::class));
            $context = new OfficeContext($school, 'school:'.$school, 'user:'.$actor);
            $messages = [['role' => 'user', 'content' => 'Summarize the document.']];
            $tools = ['office_prepare' => ['type' => 'object']];
            $run = app(Runs::class)->createOrFind($context, 'edufy-controllm', CallContext::uuid(), '1', compact('messages', 'tools'));
            Queue::fake();
            $dispatch = $dispatcher->dispatch($context, $run, FixedActor::SECRET);
            self::assertSame(1, $dispatch['turn_seq']);
            Queue::assertPushed(ResumeOfficeRun::class, fn ($job) => $job->tenantId === $school && $job->runId === $run->runId && $job->queue === 'office-agent');
            $record = app(Ai\RunDelegationStore::class)->find($school, $run->runId);
            self::assertEquals($now->modify('+900 seconds'), $record->expiresAt);
            $stored = $this->within(fn () => DB::table('v_ai_run_delegations')->where('run_id', $run->runId)->first());
            self::assertStringNotContainsString($record->actorCredential, json_encode($stored, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString($record->actorCredential, json_encode($run->input, JSON_THROW_ON_ERROR));

            $turn = new Ai\TurnAttemptIdentity($school, $run->runId, $run->sourceEventId, $dispatch['turn_seq']);
            $cursors = [];
            $extended = $this->transport('ai', function ($op, $request) use (&$cursors, $run, $record) {
                self::assertSame($record->actorCredential, $request->actor_credential);
                if ($op->id === 'ai.runs.request') {
                    self::assertSame('school_lesson', $request->payload->request->service_context);
                    self::assertSame($run->runId, $request->payload->request->input->run_id);

                    return $op->examples['response'];
                }
                self::assertSame($run->runId, $request->payload->run_id);
                $cursors[] = $request->payload->after_seq;

                return $op->examples[$request->payload->after_seq > 0 ? 'response_page_2_completed' : 'response'];
            });
            $base = new Ai\EdufyControLlmPort($this->transport('ai', function ($op, $req) {
                self::assertObjectNotHasProperty('service_context', $req->payload->request);

                return $this->fixture->operation($op->id)->examples['response'];
            }, app(ContractCatalog::class)), $turns, $credentials, $turn, $school, $actor);
            $digest = $base->computeFullInputDigest($messages, $tools, $profile);
            $payload = $base->buildRunRequestPayload($messages, $tools, $profile, $digest);
            self::assertTrue($base->requestRun($school, CallContext::uuid(), $payload, $record->actorCredential, 'vaulter_ai_profile:documents')->ok());
            foreach (['maxTokens', 'maxCostMicros', 'inputCostMicrosPerMillion', 'outputCostMicrosPerMillion'] as $field) {
                $args = get_object_vars($profile);
                $args[$field] = 50;
                self::assertNotSame($digest, $base->computeFullInputDigest($messages, $tools, new HostProfile(...$args)));
            }
            $port = new Ai\EdufyControLlmPort($extended, $turns, $credentials, $turn, $school, $actor, emitServiceContext: true, pollIntervalMs: 0);
            $read = fn () => iterator_to_array($port->stream($messages, $tools, $profile, static fn () => false), false);
            $events = $read();
            self::assertSame(['textDelta', 'usage', 'toolInputComplete', 'finish'], array_column($events, 'type'));
            self::assertSame(OfficeOperation::Prepare, OfficeOperation::fromToolName($events[2]['tool']));
            self::assertSame(['finish'], array_column($read(), 'type'));
            self::assertSame([0, 3, 5], $cursors);
            self::assertSame(4, $turns->find($turn)->lastUsageEventSeq);
            $now = $now->modify('+901 seconds');
            $this->assertThrows(fn () => $credentials->forRun($school, $run->runId, $school, $actor, 'ai', 'ai.runs.events.read'), OfficeException::class);
            $credentials->revokeForRun($school, $run->runId, $school, 'integration_terminal');
            self::assertNull(app(Ai\RunDelegationStore::class)->find($school, $run->runId));
        });
    }

    public function test_e2e24_contract_examples_and_empty_cursor(): void
    {
        foreach (['identity.principals.delegate_async_run', 'identity.principals.revoke_delegation',
            'identity.principals.validate_run_delegation', 'ai.runs.events.read', 'commerce.entitlements.check_many'] as $id) {
            $op = $this->fixture->operation($id);
            self::assertSame([], $this->fixture->validator()->validate($op->examples['request'], $op->requestSchemaId));
            self::assertSame([], $this->fixture->validator()->validate($op->examples['response'], $op->responseSchemaId));
        }
        $events = $this->fixture->operation('ai.runs.events.read');
        $invalid = $events->examples['response'];
        $invalid->data->result->next_cursor = '';
        self::assertNotSame([], $this->fixture->validator()->validate($invalid, $events->responseSchemaId));
    }

    private function inSchool(Closure $operation): mixed
    {
        $selection = Selection::tenant(new IsolationIdentity('school', $this->school), new ProfileRef('laravel-scoped', 1));

        return app(TenantRuntime::class)->run($selection, new Purpose('files:test'),
            fn () => app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation));
    }

    private function assertQueuedWorkbook(DriveContext $context, string $node): void
    {
        $operations = app(WorkbookOperations::class);
        $before = $operations->catalog($context, $node);
        $marker = $before['marker'];
        $sheet = $before['workbook']->native->sheetOrder[0];
        $command = new WorkbookCommand(CallContext::uuid(), 'exact_base', $marker->generation, $before['etag'],
            [(object) ['kind' => 'set_number', 'sheet_id' => $sheet, 'row' => 1, 'column' => 1, 'expected' => null, 'value' => 42]]);
        self::assertSame('committed', $operations->commit($context, $node, $command)['state']);
        $row = $this->within(fn () => DB::table('v_sheets_commands')->where('command_id', $command->id)->first());
        self::assertSame($this->school, $row->tenant_id);
        self::assertSame(FixedActor::ACCOUNT, $row->subject_id);
        $scope = ExchangeActorScope::from($context)->columns();
        foreach ($scope as $column => $value) {
            self::assertSame($value, $row->{$column});
        }
        self::assertFalse(HostKeyIdentity::matches($scope['subject_id'], null));
        self::assertFalse(HostKeyIdentity::matches($scope['tenant_id'], null));
        app()->call([new RunWorkbookCommand($row->id), 'handle']);
        self::assertSame('committed', $operations->status($context, $node, $command->id)['state']);

        $marker = $operations->catalog($context, $node)['marker'];
        $exchanges = app(WorkbookExchange::class);
        Queue::fake();
        $job = $exchanges->register($context, $node, (object) ['request_key' => CallContext::uuid(), 'kind' => 'export', 'format' => 'csv',
            'source' => (object) ['generation' => $marker->generation, 'position' => $marker->position]])['job'];
        $id = $job['exchange_id'];
        Queue::assertPushed(RunWorkbookExchange::class, fn ($job) => $job->record === $id);
        foreach (['v_sheets_exchange_jobs' => 'id', 'v_sheets_exchange_admissions' => 'job_id'] as $table => $key) {
            $row = $this->within(fn () => DB::table($table)->where($key, $id)->first());
            self::assertSame($this->school, $row->tenant_id);
            self::assertSame(FixedActor::ACCOUNT, $row->subject_id);
        }
        app()->call([new RunWorkbookExchange($id), 'handle']);
        self::assertSame('succeeded', $exchanges->status($context, $node, $id)['state']);
    }

    private function startRoomServices(): string
    {
        require dirname(__DIR__).'/Fixtures/room-redis.php';
        $dir = $this->fixtureRoot;
        $token = $dir.'/sheets-owner';
        file_put_contents($token, bin2hex(random_bytes(32)));
        $jwt = 'suite:'.bin2hex(random_bytes(32));
        $webhook = bin2hex(random_bytes(32));
        $hub = 'wss://127.0.0.1:9034';
        $sheets = 'wss://127.0.0.1:9035';
        $issuer = 'http://127.0.0.1:9030';
        config([
            'vaulter-collaboration.hub.url' => $hub, 'vaulter-collaboration.hub.issuer' => $issuer,
            'vaulter-collaboration.hub.jwt_keys' => $jwt, 'vaulter-collaboration.hub.jwt_active_kid' => 'suite',
            'vaulter-collaboration.hub.webhook_secret' => $webhook,
            'vaulter-sheets.realtime.url' => $sheets, 'vaulter-sheets.realtime.owner_token_file' => $token,
        ]);
        $server = new Process(['bash', dirname(__DIR__).'/Fixtures/room-services.sh', $dir, PHP_BINARY], env: [
            'DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'),
            'EDUFY_TEST_DB_OWNER' => getenv('DB_USERNAME'), 'VAULTER_COLLAB_URL' => $hub, 'VAULTER_COLLAB_ISSUER' => $issuer,
            'VAULTER_COLLAB_JWT_KEYS' => $jwt, 'VAULTER_COLLAB_JWT_ACTIVE_KID' => 'suite',
            'VAULTER_COLLAB_WEBHOOK_SECRET' => $webhook, 'SHEETS_REALTIME_PUBLIC_URL' => $sheets,
            'SHEETS_REALTIME_OWNER_TOKEN_FILE' => $token,
        ]);
        $server->setTimeout(null);
        $this->roomServices = $server;
        $server->start();
        $deadline = microtime(true) + 20;
        foreach ([9030, 9031, 9032, 9033, 9034, 9035] as $port) {
            while (! ($socket = @stream_socket_client("tcp://127.0.0.1:$port", timeout: 0.2))) {
                if (! $server->isRunning() || microtime(true) >= $deadline) {
                    self::fail('Room fixture failed to start on port '.$port.': '.$server->getErrorOutput());
                }
                usleep(50_000);
            }
            fclose($socket);
        }

        return $dir.'/ca.pem';
    }

    public function test_e2e22_e2e23_live_room_sessions_and_redis_revocation(): void
    {
        $ca = $this->startRoomServices();
        $gates = $this->entitlementPort();
        $this->app->scoped(Gating\TenantFeatureEntitlementPort::class, fn () => $gates);
        $drive = $this->materialsDrive();
        $this->inSchool(function () use ($drive, $gates, $ca) {
            $request = Request::create('/satellite-session');
            $request->attributes->set('edufy_actor_ref', FixedActor::ACCOUNT);
            $this->app->instance('request', $request);
            $middleware = new Gating\RequireTenantVaulterFeatureMiddleware($gates);
            $response = $middleware->handle($request, function () use ($drive, $ca) {
                $user = new User;
                $user->setKeyType('string');
                $user->setIncrementing(false);
                $user->forceFill(['id' => FixedActor::ACCOUNT]);
                $model = $this->within(fn () => Drive::findOrFail($drive));
                $context = DriveContext::for($model, Actor::user($user), CallContext::uuid());
                $docs = app(DocumentsManager::class)->forContext($context);
                $sheet = $docs->create('Room workbook', 'vaulter/spreadsheet');
                $this->assertQueuedWorkbook($context, $sheet->id);
                $rooms = app(WorkbookRoomSession::class);
                $catalog = app(WorkbookOperations::class)->catalog($context, $sheet->id);
                $rooms->switchProfile($context, $sheet->id, DocumentWriteMode::Journal, $catalog['etag']);
                $sheetSession = $rooms->issue($context, $sheet->id);
                self::assertSame('univer-sheets', $sheetSession->protocol);
                self::assertStringStartsWith(rtrim(config('vaulter-sheets.realtime.url'), '/').'/v1/rooms/', $sheetSession->endpoint);
                self::assertSame('wss', parse_url($sheetSession->endpoint, PHP_URL_SCHEME));
                $sheetProbe = new Process(['node', '--input-type=module', '-e', <<<'JS'
                    const ws = new WebSocket(process.env.P35_ENDPOINT, 'univer-sheets.v1');
                    ws.onopen = () => ws.send(JSON.stringify({type:'open',token:process.env.P35_TOKEN}));
                    ws.onmessage = e => { if (JSON.parse(e.data).type === 'state') process.exit(0); };
                    ws.onerror = ws.onclose = () => process.exit(1);
                    setTimeout(() => process.exit(2), 15000);
                    JS], env: ['NODE_EXTRA_CA_CERTS' => $ca, 'P35_ENDPOINT' => $sheetSession->endpoint, 'P35_TOKEN' => $sheetSession->token]);
                $sheetProbe->mustRun();

                $node = $docs->create('Collaboration room', 'vaulter/rich-text');
                $session = $docs->collaborationSession($node, clientBuild: 'edufy-integration');
                self::assertSame('yjs', $session->protocol);
                self::assertLessThanOrEqual(time() + 300, $session->expiresAt);
                self::assertSame('HS256', json_decode(base64_decode(explode('.', $session->token)[0]), true)['alg']);
                self::assertGreaterThanOrEqual(0, $this->within(fn () => app(PermissionVersions::class)->current($drive)->global));
                $this->assertThrows(fn () => $this->within(fn () => DB::table('v_collaboration_permission_versions')->updateOrInsert(
                    ['scope_key' => 'global'], ['version' => 2, 'updated_at' => now()])), \LogicException::class);

                $probe = new Process(['node', '--input-type=module', '-e', <<<'JS'
                    import {HocuspocusProvider} from '@hocuspocus/provider';
                    import {Doc} from 'yjs';
                    const url = new URL(process.env.P35_ENDPOINT);
                    url.searchParams.set('protocol', '2');
                    url.searchParams.set('client_session_id', crypto.randomUUID());
                    const p = new HocuspocusProvider({url:url.href,name:process.env.P35_ROOM,
                        token:process.env.P35_TOKEN,document:new Doc()});
                    let synced = false, bound = false;
                    const ready = () => { if (synced && bound) console.log('connected'); };
                    p.on('synced', ({state}) => { synced = state; ready(); });
                    p.on('stateless', ({payload}) => {
                        const message = JSON.parse(payload);
                        if (message.t === 'binding' && message.profile === 'strict' && Number.isInteger(message.client_id)) {
                            bound = true;
                            ready();
                        }
                    });
                    p.on('close', ({event}) => {
                        if (event.code === 4404 && event.reason === 'document_gone') process.exit(0);
                    });
                    p.on('authenticationFailed', () => process.exit(1));
                    setTimeout(() => process.exit(2), 30000);
                    JS], '/opt/vaulter-collaboration-hub', [
                    'NODE_EXTRA_CA_CERTS' => $ca,
                    'P35_ENDPOINT' => $session->endpoint, 'P35_TOKEN' => $session->token, 'P35_ROOM' => $session->options['room'],
                ]);
                $probe->start();
                try {
                    self::assertTrue($probe->waitUntil(fn ($type, $output) => str_contains($output, 'connected')));
                    $this->within(function () use ($drive, $context, $node, $session) {
                        $bindings = DB::table('v_collaboration_client_ids')->where('tenant_id', $this->school)
                            ->where('writer_kind', 'browser')->get();
                        self::assertNotEmpty($bindings);
                        $scope = new CommandActor($context->actor->ref(), $this->school,
                            'drive:'.$drive, 'user:'.FixedActor::ACCOUNT, $drive, $node->id);
                        $journal = app(CommandJournal::class);
                        $key = CallContext::uuid();
                        $journal->register($scope, $key, CallContext::uuid(), hash('sha256', 'integration'), $session->generation,
                            $session->schemaVersion, 0, ['operation' => 'integration']);
                        self::assertNotNull($journal->status($scope, $key));
                        self::assertSame($this->school, DB::table('v_collaboration_commands')->where('command_id', $key)->value('tenant_id'));
                    });
                    $this->within(fn () => DB::table('v_node_grants')->where('tenant_id', $this->school)
                        ->where('subject_id', FixedActor::ACCOUNT)->delete());
                    $event = new OutboxEnvelope(CallContext::uuid(), 1,
                        DriveEventType::GrantRevoked->value, false, $this->school, 'drive',
                        $drive, 'node', $node->id, 1, CarbonImmutable::now(),
                        ['drive_id' => $drive, 'data' => ['subject' => ['type' => $user->getMorphClass(), 'id' => FixedActor::ACCOUNT]]]);
                    self::assertSame('redis', app(ControlTransport::class)->name());
                    $consumer = app(ControlConsumer::class);
                    $consumer->consume($event, new DeliveryControl(
                        app(VaulterDatabase::class), app(DatabaseOptions::class),
                        $event->eventId, $consumer->id(), 1, null));
                    self::assertSame(0, $probe->wait(), $probe->getErrorOutput());
                    // The hub hides inaccessible documents. The row itself must still exist.
                    self::assertTrue($this->within(fn () => DB::table('v_documents')
                        ->where('tenant_id', $this->school)->where('node_id', $node->id)->exists()));
                } finally {
                    if ($probe->isRunning()) {
                        $probe->stop();
                    }
                }

                return response('ok');
            }, 'vaulter.collab.realtime', 'vaulter.sheets.realtime');
            self::assertSame(200, $response->getStatusCode());
        });
    }

    public function test_verified_rate_card_proves_monetary_limit_and_rejects_tampering(): void
    {
        $date = new DateTimeImmutable('-1 minute');
        $keypair = sodium_crypto_sign_keypair();
        $rate = new RateCardSnapshot(cardId: 'ru-school-standard-2026',
            issuer: 'files-test', keyId: 'k1', validFrom: $date, validUntil: $date->modify('+1 hour'),
            entry: new RateCardEntry('edufy', 'office-assistant-v1',
                textInputMicrosPerMillion: 1000000, textOutputMicrosPerMillion: 5000000),
            creditPolicy: CreditPolicy::fromArray(['version' => 1, 'conversion_mode' => 'cost_multiplier',
                'credit_scale' => 6, 'credit_price_micros' => 1, 'markup_bps' => 0]));
        $signed = (new Ed25519SnapshotSigner)->sign($rate, 'files-test', 'k1',
            base64_encode(sodium_crypto_sign_secretkey($keypair)), $date)->toArray();
        $path = $this->fixtureRoot.'/pricing.json';
        config(['vaulter-ai.rate_card' => ['snapshot_file' => $path, 'issuer_id' => 'files-test', 'key_id' => 'k1',
            'issuer_public_key' => base64_encode(sodium_crypto_sign_publickey($keypair)), 'currency' => 'USD', 'credit_scale' => 6]]);
        File::put($path, json_encode($signed, JSON_THROW_ON_ERROR));
        $reader = new Ai\FileRateCardPricingReader;
        $policy = new Ai\TarifflerVaulterAiHostPolicy($this->entitlementPort(), $reader);
        $context = new OfficeContext($this->school, 'school:'.$this->school, 'user:'.FixedActor::ACCOUNT);
        $profile = $policy->profile($context);
        self::assertSame(1000000, $profile->inputCostMicrosPerMillion);
        self::assertSame(5000000, $profile->outputCostMicrosPerMillion);
        $options = get_object_vars($profile);
        $options['maxCostMicros'] = 4;
        self::assertTrue((new HostProfile(...$options))->exceedsUsageBudget(0, 1));
        $sheet = new ResourceEntry(CallContext::uuid(), ResourceType::Sheet, 'Workbook',
            metadata: ['document_type' => 'vaulter/rich-text']);
        self::assertSame([], $policy->allowedCommands($context, $sheet));
        $denied = $policy->profile(new OfficeContext(CallContext::uuid(), 'another-school', $context->effectiveSubject));
        self::assertTrue(Ai\EdufyResumableOfficeExecutor::isRevokedEntitlement($denied));
        $outage = new Ai\TarifflerVaulterAiHostPolicy(new Gating\TenantFeatureEntitlementPort(null), $reader);
        $this->assertThrows(fn () => $outage->profile($context), fn (\Throwable $e) => $e instanceof OfficeException && $e->getMessage() === 'commerce.entitlements_unavailable');
        $signed['snapshot_sha256'] = str_repeat('0', 64);
        File::put($path, json_encode($signed, JSON_THROW_ON_ERROR));
        $this->expectExceptionMessage('ai.rate_card_unavailable');
        $policy->profile($context);
    }

    public function test_stream_does_not_release_tools_for_invalid_or_over_budget_usage(): void
    {
        $op = $this->fixture->operation('ai.runs.events.read');
        $task = $op->examples['response']->data->result->task_id;
        $turn = new Ai\TurnAttemptIdentity($this->school, CallContext::uuid(), CallContext::uuid(), 1);
        $cases = ['wrong-task' => 'ai.task_id_mismatch', 'missing-events' => 'ai.malformed_events_payload',
            'missing-usage' => 'ai.missing_verified_usage_event', 'budget' => null, 'empty-cursor' => 'ai.invalid_next_cursor'];
        foreach ($cases as $case => $error) {
            $client = $this->transport('ai', function ($op) use ($case) {
                $reply = json_decode(json_encode($op->examples['response'], JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
                $body = $reply->data->result;
                $body->next_cursor = null;
                $body->status = 'completed';
                if ($case === 'wrong-task') {
                    $body->task_id = CallContext::uuid();
                } elseif ($case === 'missing-events') {
                    unset($body->events);
                } elseif ($case === 'empty-cursor') {
                    $body->next_cursor = '';
                } elseif ($case === 'budget') {
                    $body->events[] = $op->examples['response_page_2_completed']->data->result->events[0];
                }

                return $reply;
            });
            $attempts = $this->createStub(Ai\VaulterAiTurnAttemptStore::class);
            $attempts->method('reserveOrVerify')->willReturnCallback(fn ($turn, $digest) => new Ai\StoredTurnAttempt(CallContext::uuid(), $digest, $task));
            $credentials = $this->createStub(Ai\ActorCredentialProvider::class);
            $credentials->method('forRun')->willReturn('opaque-delegated-ai-run-credential-example');
            $port = new Ai\EdufyControLlmPort($client, $attempts, $credentials, $turn, $this->school, FixedActor::ACCOUNT);
            $profile = new HostProfile('documents', 'edufy-controllm', 'fixture', [], ApprovalMode::Human, maxTokens: 100);
            $types = [];
            try {
                foreach ($port->stream([], [], $profile, static fn () => false) as $event) {
                    $types[] = $event['type'];
                }
                self::assertNull($error);
                self::assertContains('usage', $types);
                self::assertContains('error', $types);
            } catch (OfficeException $failure) {
                self::assertSame($error, $failure->getMessage());
            }
            self::assertNotContains('toolInputComplete', $types);
            self::assertNotContains('finish', $types);
        }
    }

    public function test_e2e24_executor_releases_or_finishes_leases_and_revokes_only_on_terminal_outcomes(): void
    {
        $this->inSchool(function () {
            $tenant = $this->school;
            $context = new OfficeContext($tenant, 'school:'.$tenant, 'user:'.FixedActor::ACCOUNT);
            $runs = app(Runs::class);
            $store = app(Ai\RunDelegationStore::class);
            $turns = app(Ai\VaulterAiTurnAttemptStore::class);
            $identity = new Ai\FilesRunDelegationCredentialProvider($store, $this->transport('identity', function ($op) {
                self::assertSame('identity.principals.revoke_delegation', $op->id);

                return $op->examples['response'];
            }));
            $office = $this->createMock(Office::class);
            $office->expects($this->never())->method('handle');
            foreach (['commerce-outage', 'ai-outage', 'denied', 'over-budget', 'unverified-tool', 'lease-lost', 'completed'] as $case) {
                $source = CallContext::uuid();
                $run = $runs->createOrFind($context, Ai\EdufyResumableOfficeExecutor::KEY, $source, '1', ['executor' => Ai\EdufyResumableOfficeExecutor::KEY]);
                $now = new DateTimeImmutable;
                $store->put(new Ai\RunDelegationRecord(CallContext::uuid(), $tenant, $run->runId, $tenant, FixedActor::ACCOUNT,
                    'ai', Ai\FilesRunDelegationCredentialProvider::DEFAULT_OPERATIONS, 'integration-opaque-run-token', $now->modify('+900 seconds'), $now));
                $turns->rememberContext($context, $run->runId);
                $turns->allocateOrGetTurnSeq($tenant, $run->runId, $source);
                $policy = $this->createStub(HostPolicy::class);
                $policy->method('profile')->willReturnCallback(static function () use ($case) {
                    if ($case === 'commerce-outage') {
                        throw OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable');
                    }

                    return new HostProfile('documents', Ai\EdufyResumableOfficeExecutor::KEY, 'fixture', [], ApprovalMode::Human,
                        maxTokens: $case === 'denied' ? 0 : 10, maxCostMicros: $case === 'denied' ? 0 : 100);
                });
                $port = $this->createMock(LlmPort::class);
                $port->expects(in_array($case, ['denied', 'commerce-outage'], true) ? $this->never() : $this->once())->method('stream')
                    ->willReturnCallback(function () use ($case, $run) {
                        if ($case === 'ai-outage') {
                            throw OfficeException::temporarilyUnavailable('ai.runs_events_unavailable');
                        }
                        if ($case === 'lease-lost') {
                            $this->within(fn () => DB::table('v_ai_runs')->where('run_id', $run->runId)->update(['lease_until' => now()->subSecond()]));
                        }
                        if ($case !== 'unverified-tool') {
                            yield ['type' => 'usage', 'inputTokens' => $case === 'over-budget' ? 11 : 1, 'outputTokens' => 0, 'actionKey' => 'usage:1'];
                        }
                        if (in_array($case, ['over-budget', 'unverified-tool'], true)) {
                            yield ['type' => 'toolInputComplete', 'tool' => 'office_prepare', 'input' => []];
                        }
                        yield ['type' => 'finish'];
                    });
                $dispatcher = new Ai\OfficeRunDispatcher($policy, $identity, $turns, app(Ai\OfficeRunQueueDispatcher::class));
                $executor = new Ai\EdufyResumableOfficeExecutor($runs, $policy, app(RunStateReducer::class),
                    $office, app(StepCommitCoordinator::class), fn () => $port, $turns, $identity, $dispatcher);
                if (in_array($case, ['commerce-outage', 'ai-outage', 'lease-lost'], true)) {
                    $expected = match ($case) {
                        'commerce-outage' => 'commerce.entitlements_unavailable',
                        'ai-outage' => 'ai.runs_events_unavailable',
                        'lease-lost' => 'vaulter_ai.lease_lost_on_finish',
                    };
                    $this->assertThrows(fn () => $executor->executeRun($context, $run->runId), OfficeException::class, $expected);
                    self::assertNotNull($store->find($tenant, $run->runId));
                    if ($case !== 'lease-lost') {
                        self::assertSame('reconcile', $runs->find($context, $run->runId)->state);
                        self::assertNull($runs->find($context, $run->runId)->leaseToken);
                    }
                } else {
                    self::assertSame($case === 'completed' ? 'completed' : 'rejected', $executor->executeRun($context, $run->runId)->state);
                    self::assertNull($store->find($tenant, $run->runId));
                }
            }
        });
    }
}

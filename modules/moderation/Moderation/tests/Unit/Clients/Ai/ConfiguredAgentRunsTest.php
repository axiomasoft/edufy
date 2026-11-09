<?php

declare(strict_types=1);

namespace Moderation\Tests\Unit\Clients\Ai;

use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Edufy\Wire\WireConfigurationError;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentRunRequest;
use Moderation\Application\Ports\Ai\AgentTaskReader;
use Moderation\Application\Ports\Ai\CrisisDetectionParser;
use Moderation\Infrastructure\Clients\Ai\HttpAgentRuns;
use Moderation\Infrastructure\Clients\Ai\HttpCrisisDetectionParser;
use Moderation\Infrastructure\Unavailable\AiAgentRunner;
use Moderation\Infrastructure\Unavailable\AiCrisisDetectionParser;

/** Provider composition over authenticated contract HTTP; the producer and delivery remain separate evidence. */
final class ConfiguredAgentRunsTest extends ServiceTestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const TASK = '01920000-0000-7000-8000-000000000002';

    private const ACTOR = '01920000-0000-7000-8000-000000000003';

    private array $saved = [];

    private DoubleServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['MODERATION_AI_URL', 'MODERATION_AI_CREDENTIAL'] as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
        }
        $autoload = dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $this->server = (new DoubleServer($this->root().'/contracts', 'ai', 'moderation',
            sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/configured-moderation-'.bin2hex(random_bytes(4)),
            $autoload))->start();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        parent::tearDown();
    }

    public function test_explicit_context_selects_each_port_without_changing_default_bindings(): void
    {
        $this->configure();
        $this->inSchool(function (): void {
            foreach ([AgentRunner::class, AgentTaskReader::class] as $port) {
                self::assertInstanceOf(HttpAgentRuns::class, app()->makeWith($port, ['context' => $this->context('runs.read')]));
            }
            self::assertInstanceOf(AiAgentRunner::class, app(AgentRunner::class));
        });
    }

    public function test_configured_request_and_read_use_the_callers_context_over_http(): void
    {
        $this->configure();
        $this->server->plan([
            'ai.runs.request' => ['scenario' => 'success', 'data' => ['result' => [
                'task_id' => self::TASK, 'status' => 'queued', 'reused' => false,
            ]]],
            'ai.runs.read' => ['scenario' => 'success', 'data' => ['runs' => [[
                'task_id' => self::TASK, 'status' => 'awaiting_confirmation', 'awaiting_confirmation' => true,
                'attested' => false, 'cancellable' => true, 'output' => ['proposal' => 'review'], 'provenance' => null,
            ]]]],
        ]);
        $this->inSchool(function (): void {
            $context = $this->context('runs.request');
            $runner = app()->makeWith(AgentRunner::class, ['context' => $context]);
            $request = new AgentRunRequest('moderation', self::SCHOOL, [], initiatedBy: self::ACTOR);
            self::assertSame(self::TASK, $runner->run($request)->taskId);
            self::assertSame(self::TASK, $runner->run($request)->taskId);
            // A changed command under the same operation ID must reach the owner's idempotency refusal.
            $this->unavailable(fn () => $runner->run(new AgentRunRequest($request->agentCode, self::SCHOOL,
                ['changed' => true], initiatedBy: self::ACTOR)), 'wire:idempotency_conflict:not_applied');
            $reader = app()->makeWith(AgentTaskReader::class, ['context' => $this->context('runs.read')]);
            self::assertSame('awaiting_confirmation', $reader->status(self::TASK));
            self::assertSame(['proposal' => 'review'], $reader->output(self::TASK));
            self::assertFalse($reader->isAttested(self::TASK));
        });
    }

    public function test_explicit_context_never_falls_back_when_transport_configuration_is_incomplete(): void
    {
        $this->inSchool(function (): void {
            foreach ([[null, null], ['https://ai.invalid', null], [null, str_repeat('s', 40)],
                ['https://ai.invalid', 'short'], ['https://ai.invalid', str_repeat(' ', 40)]] as [$url, $secret]) {
                putenv($url === null ? 'MODERATION_AI_URL' : 'MODERATION_AI_URL='.$url);
                putenv($secret === null ? 'MODERATION_AI_CREDENTIAL' : 'MODERATION_AI_CREDENTIAL='.$secret);
                foreach ([AgentRunner::class, AgentTaskReader::class] as $port) {
                    $this->unavailable(fn () => app()->makeWith($port, ['context' => $this->context('runs.read')]),
                        'wire:unavailable:not_applied');
                }
            }
        });
    }

    public function test_invalid_context_actor_and_tenant_are_refused_before_client_construction(): void
    {
        // No endpoint is configured, so a forbidden outcome proves validation happens before transport construction.
        $this->inSchool(function (): void {
            foreach ([null, 'untrusted', $this->context('runs.read', ['owner' => 'school']),
                $this->context('runs.read', ['type' => 'platform']), $this->context('runs.read', ['id' => self::TASK]),
                $this->context('runs.status'), $this->context('runs.read', credential: null),
                $this->context('runs.read', credential: ' ')] as $context) {
                $this->unavailable(fn () => app()->makeWith(AgentTaskReader::class, ['context' => $context]),
                    'wire:forbidden:not_applied');
            }
        });
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->unavailable(
            fn () => app()->makeWith(AgentTaskReader::class, ['context' => $this->context('runs.read')]),
            'wire:forbidden:not_applied'));
    }

    public function test_retained_client_refuses_after_the_current_school_changes(): void
    {
        $this->configure();
        $reader = $this->inSchool(fn () => app()->makeWith(AgentTaskReader::class, ['context' => $this->context('runs.read')]));
        app(TenantContext::class)->runFor(new TenantKey('school', self::TASK), fn () => $this->unavailable(
            fn () => $reader->status(self::TASK), 'wire:forbidden:not_applied'));
    }

    public function test_wrong_service_credential_is_an_owner_denial_without_legacy_fallback(): void
    {
        $this->configure();
        putenv('MODERATION_AI_CREDENTIAL='.str_repeat('wrong', 8));
        $this->inSchool(function (): void {
            $reader = app()->makeWith(AgentTaskReader::class, ['context' => $this->context('runs.read')]);
            $this->unavailable(fn () => $reader->isAttested(self::TASK), 'wire:unauthenticated:not_applied');
        });
    }

    public function test_production_transport_rejects_http_and_fake_service_credentials(): void
    {
        $this->app->instance('env', 'production');
        foreach ([['http://ai.invalid', str_repeat('s', 40)], ['https://ai.invalid', 'test-'.str_repeat('s', 40)]] as [$url, $secret]) {
            putenv('MODERATION_AI_URL='.$url);
            putenv('MODERATION_AI_CREDENTIAL='.$secret);
            try {
                $this->inSchool(fn () => app()->makeWith(AgentRunner::class, ['context' => $this->context('runs.request')]));
                self::fail('Production must reject an unauthenticated testing transport.');
            } catch (WireConfigurationError) {
                self::assertTrue(true);
            }
        }
    }

    private function configure(): void
    {
        putenv('MODERATION_AI_URL='.$this->server->endpoint()->baseUrl);
        putenv('MODERATION_AI_CREDENTIAL='.substr($this->server->endpoint()->authorization(), 7));
    }

    public function test_configured_crisis_parser_is_the_actual_default_consumer_and_preserves_owner_results(): void
    {
        self::assertInstanceOf(AiCrisisDetectionParser::class, app(CrisisDetectionParser::class));
        $this->configure();
        $this->inSchool(function (): void {
            $parser = app(CrisisDetectionParser::class);
            self::assertInstanceOf(HttpCrisisDetectionParser::class, $parser);
            foreach ([true, false] as $detected) {
                $this->server->plan(['ai.crisis_detection_parser.parse' => ['scenario' => 'success', 'data' => ['result' => [
                    'detected' => $detected, 'category' => 'safety', 'confidence' => 0.75, 'excerpt' => null,
                ]]]]);
                $result = $parser->parse(['detected' => $detected, 'category' => 'safety', 'confidence' => 0.75]);
                self::assertSame($detected, $result->detected);
                self::assertSame('safety', $result->category);
                self::assertSame(0.75, $result->confidence);
                self::assertNull($result->excerpt);
            }
            $this->server->plan(['ai.crisis_detection_parser.parse' => ['scenario' => 'unavailable']]);
            $this->unavailable(fn () => $parser->parse([]), 'wire:unavailable:not_applied');
        });
    }

    public function test_crisis_parser_requires_school_and_correct_service_bearer(): void
    {
        $this->configure();
        $parser = app(CrisisDetectionParser::class);
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->unavailable(
            fn () => $parser->parse([]), 'wire:forbidden:not_applied'));
        putenv('MODERATION_AI_CREDENTIAL='.str_repeat('wrong', 8));
        $this->inSchool(fn () => $this->unavailable(fn () => app(CrisisDetectionParser::class)->parse([]), 'wire:unauthenticated:not_applied'));
    }

    public function test_crisis_parser_sends_only_caller_output_and_current_scope_and_does_not_retry_timeout(): void
    {
        $calls = 0;
        $http = new MockHandler([function ($request) use (&$calls) {
            $calls++;
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('/internal/v1/crisis-detection-parser/parse', $request->getUri()->getPath());
            self::assertNull($body['actor_credential']);
            self::assertSame(['output' => ['detected' => true, 'category' => 'safety', 'confidence' => 0.75]], $body['payload']);
            self::assertSame(['type' => 'school', 'owner' => 'ai', 'id' => self::SCHOOL, 'purpose' => 'crisis_detection_parser.parse'], $body['scope']);
            throw new RequestException('lost response', $request);
        }]);
        $parser = new HttpCrisisDetectionParser(new WireClient(new ContractCatalog($this->root().'/contracts'),
            $this->server->endpoint(), http: new Client(['handler' => HandlerStack::create($http)])), app(TenantContext::class));
        $this->inSchool(fn () => $this->unavailable(fn () => $parser->parse([
            'detected' => true, 'category' => 'safety', 'confidence' => 0.75,
        ]), 'wire:timeout:unknown'));
        self::assertSame(1, $calls);
        self::assertSame(0, $http->count());
        DB::partialMock()->shouldReceive('transactionLevel')->andReturn(1);
        $this->inSchool(fn () => $this->unavailable(fn () => $parser->parse([]), 'wire:unavailable:not_applied'));
        self::assertSame(1, $calls);
    }

    private function context(string $purpose, array $scope = [], ?string $credential = 'actor-credential'): CallContext
    {
        return new CallContext(CallContext::uuid(), CallContext::uuid(),
            array_replace(['type' => 'school', 'owner' => 'ai', 'id' => self::SCHOOL, 'purpose' => $purpose], $scope), $credential);
    }

    private function inSchool(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), $operation);
    }

    private function unavailable(callable $operation, string $reason): void
    {
        try {
            $operation();
            self::fail('AI must fail closed.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('ai', $error->owner);
            self::assertSame($reason, $error->reason);
        }
    }

    private function root(): string
    {
        return dirname(__DIR__, 7);
    }
}

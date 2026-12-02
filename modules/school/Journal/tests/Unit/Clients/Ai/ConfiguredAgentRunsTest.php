<?php

declare(strict_types=1);

namespace Journal\Tests\Unit\Clients\Ai;

use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Testing\DoubleServer;
use Edufy\Wire\WireConfigurationError;
use Journal\Application\Ports\Ai\AgentRunCancellation;
use Journal\Application\Ports\Ai\AgentRunner;
use Journal\Application\Ports\Ai\AgentRunRequest;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Application\Ports\Ai\TaskConfirmation;
use Journal\Infrastructure\Clients\Ai\HttpAgentRuns;
use Journal\Infrastructure\Unavailable\AiAgentRunner;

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
        foreach (['SCHOOL_AI_URL', 'SCHOOL_AI_CREDENTIAL'] as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
        }
        $autoload = dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $this->server = (new DoubleServer($this->root().'/contracts', 'ai', 'school',
            sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/configured-school-'.bin2hex(random_bytes(4)),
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
            foreach ([AgentRunner::class, AgentTaskReader::class, TaskConfirmation::class, AgentRunCancellation::class] as $port) {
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
            $request = new AgentRunRequest('homework_check', self::SCHOOL, [], initiatedBy: self::ACTOR);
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
                putenv($url === null ? 'SCHOOL_AI_URL' : 'SCHOOL_AI_URL='.$url);
                putenv($secret === null ? 'SCHOOL_AI_CREDENTIAL' : 'SCHOOL_AI_CREDENTIAL='.$secret);
                foreach ([AgentRunner::class, AgentTaskReader::class, TaskConfirmation::class, AgentRunCancellation::class] as $port) {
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
        putenv('SCHOOL_AI_CREDENTIAL='.str_repeat('wrong', 8));
        $this->inSchool(function (): void {
            $reader = app()->makeWith(AgentTaskReader::class, ['context' => $this->context('runs.read')]);
            $this->unavailable(fn () => $reader->isAttested(self::TASK), 'wire:unauthenticated:not_applied');
        });
    }

    public function test_production_transport_rejects_http_and_fake_service_credentials(): void
    {
        $this->app->instance('env', 'production');
        foreach ([['http://ai.invalid', str_repeat('s', 40)], ['https://ai.invalid', 'test-'.str_repeat('s', 40)]] as [$url, $secret]) {
            putenv('SCHOOL_AI_URL='.$url);
            putenv('SCHOOL_AI_CREDENTIAL='.$secret);
            try {
                $this->inSchool(fn () => app()->makeWith(AgentRunner::class, ['context' => $this->context('runs.request')]));
                self::fail('Production must reject an unauthenticated testing transport.');
            } catch (WireConfigurationError) {
                self::assertTrue(true);
            }
        }
    }

    public function test_confirmation_and_cancellation_bind_to_explicit_decision_contexts(): void
    {
        $this->configure();
        $this->inSchool(function (): void {
            foreach ([['confirm', TaskConfirmation::class, 'completed'], ['reject', TaskConfirmation::class, 'rejected'],
                ['cancel', AgentRunCancellation::class, 'cancelled']] as [$method, $port, $status]) {
                $this->server->plan(['ai.runs.decide' => ['scenario' => 'success',
                    'data' => ['task_id' => self::TASK, 'status' => $status]]]);
                $adapter = app()->makeWith($port, ['context' => $this->context('runs.decide')]);
                $method === 'reject' ? $adapter->reject(self::TASK, self::ACTOR, 'teacher declined')
                    : $adapter->$method(self::TASK, self::ACTOR);
            }
        });
        self::assertInstanceOf(AiAgentRunner::class, app(AgentRunner::class));
    }

    public function test_confirmation_reuses_its_owner_receipt_after_the_request_context_changes(): void
    {
        $this->configure();
        $this->inSchool(function (): void {
            $operationId = CallContext::uuid();
            $confirm = fn (string $id) => app()->makeWith(TaskConfirmation::class, ['context' => $this->context('runs.decide')])
                ->confirm(self::TASK, self::ACTOR, $id);
            $this->server->plan(['ai.runs.decide' => ['scenario' => 'success', 'data' => ['task_id' => self::TASK, 'status' => 'completed']]]);
            $confirm($operationId);
            $this->server->plan(['ai.runs.decide' => ['scenario' => 'success', 'data' => ['task_id' => self::TASK, 'status' => 'rejected']]]);
            $confirm($operationId);
            $this->unavailable(fn () => $confirm(CallContext::uuid()), 'wire:contract_violation:unknown');
        });
    }

    private function configure(): void
    {
        putenv('SCHOOL_AI_URL='.$this->server->endpoint()->baseUrl);
        putenv('SCHOOL_AI_CREDENTIAL='.substr($this->server->endpoint()->authorization(), 7));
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

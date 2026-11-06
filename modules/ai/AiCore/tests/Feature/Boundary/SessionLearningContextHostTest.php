<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Boundary;

use AiCore\Application\Interactive\CloseSession;
use AiCore\Application\Lessons\SessionLearningContext;
use AiCore\Application\Lifecycle\InteractiveErasureHandler;
use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use AiCore\Domain\Lessons\LearningContext;
use AiCore\Domain\Lessons\LessonIntent;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Existing-session fixtures + actual Identity/School owner HTTP and native Ai persistence; no start/runtime journey. */
final class SessionLearningContextHostTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const STUDENT = '01920000-0000-7000-8000-0000000000b1';

    private OwnerApplications $owners;

    private string $school;

    private array $family;

    private array $credentials;

    private WireClient $writer;

    private AiSession $session;

    private array $saved = [];

    private string $originalBase;

    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        self::assertSame('ai_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->originalBase = base_path();
        $this->owners = new OwnerApplications;
        $this->school = (string) Str::uuid7();
        $this->family = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/transcript-consent.php',
            ['action' => 'family', 'student' => self::STUDENT]);
        $this->credentials = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/material-passage.php',
            ['action' => 'issue', 'actor' => self::STUDENT]);
        $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/material-passage.php',
            ['action' => 'seed', 'school' => $this->school, 'actor' => self::STUDENT]);
        $identitySecret = bin2hex(random_bytes(24));
        $writerSecret = bin2hex(random_bytes(24));
        $schoolSecret = bin2hex(random_bytes(24));
        $identity = $this->owners->serve('identity', [
            $this->grant('ai', $identitySecret, ['identity.principals.validate', 'identity.consent.read']),
            $this->grant('community', $writerSecret, ['identity.consent.grant', 'identity.consent.revoke']),
        ]);
        $school = $this->owners->serve('school', [$this->grant('ai', $schoolSecret, ['school.actor_context.resolve'])]);
        foreach (['AI_IDENTITY_URL' => $identity, 'AI_IDENTITY_CREDENTIAL' => $identitySecret,
            'AI_SCHOOL_URL' => $school, 'AI_SCHOOL_CREDENTIAL' => $schoolSecret] as $name => $value) {
            $this->saved[$name] = getenv($name);
            putenv($name.'='.$value);
        }
        $this->writer = new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'),
            new OwnerEndpoint('community', 'identity', $identity, $writerSecret, testing: true));
        $this->scope(function (): void {
            $this->session = AiSession::query()->create(['student_id' => self::STUDENT, 'school_id' => $this->school,
                'initiated_by' => self::STUDENT, 'status' => 'active', 'kb_topic_id' => (string) Str::uuid7(), 'started_at' => now()]);
        });
        $this->consent('grant');
        $this->nativeCatalog();
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop();
        }
        if (isset($this->owners)) {
            $this->owners->stop();
        }
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        if (isset($this->originalBase)) {
            $this->app->setBasePath($this->originalBase);
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_existing_session_round_trip_revision_conflict_noop_and_independent_topics(): void
    {
        $this->scope(function (): void {
            $store = app(SessionLearningContext::class);
            self::assertSame(['revision' => 0, 'context' => null], $store->read($this->session->id, $this->credentials['ai']));
            $context = $this->context();
            $first = $store->update($this->session->id, $this->credentials['ai'], 0, $context);
            self::assertSame(1, $first['revision']);
            self::assertEquals($context, $first['context']);
            self::assertEquals($context->toArray(), $this->session->refresh()->learning_context);
            self::assertSame(1, $this->session->learning_context_revision);
            self::assertEquals($first, app(SessionLearningContext::class)->read($this->session->id, $this->credentials['ai']));
            $timestamp = $this->session->updated_at;
            self::assertEquals($first, $store->update($this->session->id, $this->credentials['ai'], 1, $context));
            self::assertEquals($timestamp, $this->session->refresh()->updated_at);
            $this->conflict(fn () => $store->update($this->session->id, $this->credentials['ai'], 0,
                new LearningContext(new LessonIntent('Stale editor', 'check'))));
            self::assertSame(1, $this->session->refresh()->learning_context_revision);
            $other = AiSession::query()->create(['student_id' => self::STUDENT, 'school_id' => $this->school,
                'initiated_by' => self::STUDENT, 'status' => 'active', 'kb_topic_id' => (string) Str::uuid7(), 'started_at' => now()]);
            $second = $store->update($other->id, $this->credentials['ai'], 0, new LearningContext(new LessonIntent('Другая тема', 'practice')));
            self::assertSame(1, $second['revision']);
            self::assertSame($context->toArray()['goal'], $store->read($this->session->id, $this->credentials['ai'])['context']->intent->goal);
            $updated = $store->update($this->session->id, $this->credentials['ai'], 1, new LearningContext($context->intent));
            self::assertSame(2, $updated['revision']);
            self::assertNull($updated['context']->checkpoint);
            self::assertNull($updated['context']->nextStep);
            self::assertNull($this->session->refresh()->ai_task_id);
            self::assertNull($this->session->closure_operation_id);
            self::assertSame(0, DB::transactionLevel());
        });
    }

    public function test_machine_only_foreign_audience_actor_school_and_legacy_initiator_cannot_access_context(): void
    {
        $this->scope(function (): void {
            $store = app(SessionLearningContext::class);
            foreach ([null, 'forged', $this->credentials['school'], $this->family['student']['credential']] as $credential) {
                $this->denied(fn () => $store->read($this->session->id, $credential));
                $this->denied(fn () => $store->update($this->session->id, $credential, 0, $this->context()));
            }
            $foreign = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/material-passage.php',
                ['action' => 'issue', 'actor' => '01920000-0000-7000-8000-0000000000b2']);
            $this->denied(fn () => $store->read($this->session->id, $foreign['ai']));
            $legacy = AiSession::query()->create(['student_id' => self::STUDENT, 'school_id' => $this->school,
                'status' => 'active', 'started_at' => now()]);
            $this->denied(fn () => $store->update($legacy->id, $this->credentials['ai'], 0, $this->context()));
            self::assertSame(0, $this->session->refresh()->learning_context_revision);
        });
        app(TenantContext::class)->runFor(new TenantKey('school', (string) Str::uuid7()), function (): void {
            $this->expectException(ModelNotFoundException::class);
            app(SessionLearningContext::class)->read($this->session->id, $this->credentials['ai']);
        });
    }

    public function test_current_consent_revoke_regrant_preserves_context_and_blocks_read_and_new_writes(): void
    {
        $this->scope(function (): void {
            $store = app(SessionLearningContext::class);
            $store->update($this->session->id, $this->credentials['ai'], 0, $this->context());
            $before = $this->session->refresh()->getRawOriginal();
            $this->consent('revoke');
            $metadataReads = [];
            DB::listen(function (QueryExecuted $event) use (&$metadataReads): void {
                if (str_starts_with(strtolower(ltrim($event->sql)), 'select') && str_contains($event->sql, '"ai_sessions"')) {
                    $metadataReads[] = $event->sql;
                }
            });
            $this->denied(fn () => $store->read($this->session->id, $this->credentials['ai']));
            $this->denied(fn () => $store->update($this->session->id, $this->credentials['ai'], 1, $this->context()));
            self::assertNotEmpty($metadataReads);
            foreach ($metadataReads as $sql) {
                self::assertStringNotContainsString('learning_context', $sql);
                self::assertStringNotContainsString('*', $sql);
            }
            self::assertSame($before, $this->session->refresh()->getRawOriginal());
            $this->consent('grant');
            self::assertSame(1, $store->read($this->session->id, $this->credentials['ai'])['revision']);
            self::assertSame(2, $store->update($this->session->id, $this->credentials['ai'], 1,
                new LearningContext(new LessonIntent('Новая цель', 'explain')))['revision']);
        });
    }

    public static function authorityLosses(): array
    {
        return [['enrollment'], ['revoke'], ['credential_expired'], ['principal_revision'], ['blocked']];
    }

    #[DataProvider('authorityLosses')]
    public function test_warm_consumer_rechecks_current_membership_and_principal(string $change): void
    {
        $this->scope(function () use ($change): void {
            $store = app(SessionLearningContext::class);
            $store->update($this->session->id, $this->credentials['ai'], 0, $this->context());
            $before = $this->session->refresh()->getRawOriginal();
            if ($change === 'enrollment') {
                $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/material-passage.php',
                    ['action' => 'leave', 'school' => $this->school, 'actor' => self::STUDENT]);
            } else {
                $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/community-principal.php',
                    ['action' => $change, 'account' => self::STUDENT]);
            }
            try {
                $this->denied(fn () => $store->read($this->session->id, $this->credentials['ai']));
                $this->denied(fn () => $store->update($this->session->id, $this->credentials['ai'], 1, $this->context()));
                self::assertSame($before, $this->session->refresh()->getRawOriginal());
            } finally {
                if ($change === 'blocked') {
                    $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/community-principal.php',
                        ['action' => 'unblock', 'account' => self::STUDENT]);
                }
            }
        });
    }

    public function test_sql_refusal_precedes_http_and_outage_preserves_the_existing_context(): void
    {
        $this->scope(function (): void {
            $store = app(SessionLearningContext::class);
            $store->update($this->session->id, $this->credentials['ai'], 0, $this->context());
            $before = $this->session->refresh()->getRawOriginal();
            $this->owners->stop();
            try {
                DB::transaction(fn () => $store->update($this->session->id, $this->credentials['ai'], 1, $this->context()));
                self::fail('Owner IO happened inside SQL.');
            } catch (LogicException $failure) {
                self::assertSame('Learning context requires owner observations outside a database transaction.', $failure->getMessage());
            }
            try {
                $store->read($this->session->id, $this->credentials['ai']);
                self::fail('Current authority outage returned private context.');
            } catch (CapabilityUnavailable) {
                self::assertSame($before, $this->session->refresh()->getRawOriginal());
            }
        });
    }

    public function test_native_close_wins_against_an_authorized_worker_waiting_on_the_session_lock(): void
    {
        $this->scope(function (): void {
            app(SessionLearningContext::class)->update($this->session->id, $this->credentials['ai'], 0, $this->context());
            $barrier = TestResourceGuard::storageRoot().'/learning-context-'.Str::uuid7();
            $runtime = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR)['identity'];
            $env = array_replace(getenv(), ['EDUFY_TEST_PROVIDERS' => '', 'DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'),
                'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'EDUFY_TEST_DB_OWNER' => $runtime['database_owner']]);
            $worker = new Process([PHP_BINARY, dirname(__DIR__, 2).'/Fixtures/session-learning-context.php',
                json_encode(['school' => $this->school, 'session' => $this->session->id, 'credential' => $this->credentials['ai'],
                    'revision' => 1, 'barrier' => $barrier], JSON_THROW_ON_ERROR)], dirname(__DIR__, 6), $env);
            $worker->setTimeout(25);
            $this->processes[] = $worker;
            DB::transaction(function () use ($worker, $barrier): void {
                AiSession::query()->whereKey($this->session->id)->lockForUpdate()->firstOrFail();
                $worker->start();
                $deadline = microtime(true) + 15;
                while (! is_file($barrier)) {
                    if (! $worker->isRunning() || microtime(true) >= $deadline) {
                        self::fail('Worker did not finish current owner preflight: '.$worker->getErrorOutput());
                    }
                    usleep(10_000);
                }
                self::assertSame([], app(CloseSession::class)->execute($this->session->id, self::STUDENT));
            });
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $reply = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('ai_runtime', $reply['login']);
            self::assertSame('refused', $reply['outcome']);
            self::assertSame('Learning context requires an active session.', $reply['reason']);
            self::assertSame(AiSessionStatus::Ended, $this->session->refresh()->status);
            self::assertSame(1, $this->session->learning_context_revision);
            self::assertEquals($this->context()->toArray(), $this->session->learning_context);
            self::assertSame('pending', $this->session->closure_state);
            self::assertNull($this->session->ai_task_id);
        });
    }

    public function test_native_persistence_failure_never_exposes_private_sql_bindings(): void
    {
        $administrator = DB::connection('fixture_admin');
        $administrator->statement("SET lock_timeout = '5s'");
        $administrator->unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION reject_learning_context_fixture() RETURNS trigger LANGUAGE plpgsql AS $body$
BEGIN
    RAISE EXCEPTION 'Named persistence failure' USING ERRCODE = '23514';
END;
$body$;
CREATE TRIGGER reject_learning_context_fixture BEFORE UPDATE OF learning_context ON ai_sessions
FOR EACH ROW EXECUTE FUNCTION reject_learning_context_fixture();
SQL);
        try {
            $this->scope(function (): void {
                self::assertSame('ai_runtime', DB::selectOne('SELECT session_user AS login')->login);
                $private = 'PRIVATE-LEARNING-CONTEXT-'.Str::uuid7();
                try {
                    app(SessionLearningContext::class)->update($this->session->id, $this->credentials['ai'], 0,
                        new LearningContext(new LessonIntent($private, 'guide'), $private, $private));
                    self::fail('Named native persistence error was hidden.');
                } catch (CapabilityUnavailable $failure) {
                    self::assertSame('persistence_outcome_unavailable', $failure->reason);
                    self::assertNull($failure->getPrevious());
                    self::assertStringNotContainsString($private, (string) $failure);
                }
                self::assertNull($this->session->refresh()->learning_context);
                self::assertSame(0, $this->session->learning_context_revision);
            });
        } finally {
            $administrator->unprepared('DROP TRIGGER reject_learning_context_fixture ON ai_sessions; DROP FUNCTION reject_learning_context_fixture()');
        }
    }

    public function test_existing_erasure_clears_learning_text_advances_revision_and_retains_closure_custody(): void
    {
        $this->scope(function (): void {
            $store = app(SessionLearningContext::class);
            $store->update($this->session->id, $this->credentials['ai'], 0, $this->context());
            app(CloseSession::class)->execute($this->session->id, self::STUDENT);
            $closure = $this->session->refresh()->closure_snapshot;
            $operation = $this->session->closure_operation_id;
            $active = AiSession::query()->create(['student_id' => self::STUDENT, 'school_id' => $this->school,
                'initiated_by' => self::STUDENT, 'status' => 'active', 'started_at' => now()]);
            $store->update($active->id, $this->credentials['ai'], 0, $this->context());
            $registry = \Mockery::mock(DataLifecycleRegistry::class);
            $registry->shouldReceive('forEachContext')->andReturnUsing(fn (callable $operation) => $this->scope($operation));
            app()->instance(DataLifecycleRegistry::class, $registry);
            $report = app(InteractiveErasureHandler::class)->erase(self::STUDENT);
            self::assertSame(2, $report->counts['sessions_anonymized']);
            self::assertNull($this->session->refresh()->learning_context);
            self::assertSame(2, $this->session->learning_context_revision);
            self::assertSame($operation, $this->session->closure_operation_id);
            self::assertSame($closure, $this->session->closure_snapshot);
            self::assertSame('pending', $this->session->closure_state);
            $value = $store->read($this->session->id, $this->credentials['ai']);
            self::assertNull($value['context']);
            self::assertSame(2, $value['revision']);
            self::assertNull($active->refresh()->learning_context);
            self::assertSame(2, $active->learning_context_revision);
            $this->conflict(fn () => $store->update($active->id, $this->credentials['ai'], 1, $this->context()));
            app(InteractiveErasureHandler::class)->erase(self::STUDENT);
            self::assertSame(2, $this->session->refresh()->learning_context_revision);
            try {
                $store->update($this->session->id, $this->credentials['ai'], 1, $this->context());
                self::fail('A closed session restored erased learning text.');
            } catch (LogicException $failure) {
                self::assertSame('Learning context requires an active session.', $failure->getMessage());
            }
        });
    }

    private function scope(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }

    private function context(): LearningContext
    {
        return new LearningContext(new LessonIntent('Понять закон сохранения энергии', 'guide'), 'Моя попытка', 'Проверить пример');
    }

    private function consent(string $action): void
    {
        $reply = $this->writer->call('identity.consent.'.$action, ['request' => ['actor_id' => $this->family['parent']['id'],
            'student_id' => self::STUDENT, 'type' => 'personal_data', 'scope' => 'school', 'school_id' => $this->school,
            'policy_version' => 'learning-context.v1']], new CallContext(CallContext::uuid(), CallContext::uuid(),
                ['type' => 'school', 'owner' => 'identity', 'id' => $this->school, 'purpose' => 'consent.'.$action],
                actorCredential: $this->family['parent']['credential']));
        self::assertTrue($reply->ok());
        self::assertFalse($reply->pending());
    }

    private function grant(string $caller, string $secret, array $operations): array
    {
        return ['caller' => $caller, 'sha256' => hash('sha256', $secret), 'testing' => true, 'operations' => $operations];
    }

    private function denied(callable $operation): void
    {
        try {
            $operation();
            self::fail('An unproven or withdrawn principal accessed private learning context.');
        } catch (AuthorizationException) {
            self::assertTrue(true);
        }
    }

    private function conflict(callable $operation): void
    {
        try {
            $operation();
            self::fail('Stale editor overwrote current learning context.');
        } catch (LogicException $failure) {
            self::assertSame('Learning context revision conflict.', $failure->getMessage());
        }
    }

    private function nativeCatalog(): void
    {
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach (['ai.application.interactive.closesession.execute', 'ai.application.interactive.closesession.transitionAction',
            'ai.application.lifecycle.interactiveerasurehandler.erase'] as $capability) {
            $catalog['capabilities'][$capability]['available'] = true;
            $catalog['capabilities'][$capability]['reason'] = 'Named existing learning-context closure/erasure component only; production gates unchanged.';
        }
        $root = TestResourceGuard::storageRoot().'/learning-context-composition-'.Str::uuid7();
        $base = $root.'/apps/ai';
        mkdir($base.'/bootstrap/catalog', 0700, true);
        foreach (['modules.json', 'data-ownership.json'] as $name) {
            copy(ServiceCatalog::path($name), $base.'/bootstrap/catalog/'.$name);
        }
        file_put_contents($base.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
        symlink(dirname(__DIR__, 6).'/contracts', $root.'/contracts');
        $this->app->setBasePath($base);
    }
}

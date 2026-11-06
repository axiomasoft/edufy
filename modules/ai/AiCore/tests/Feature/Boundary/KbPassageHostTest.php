<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Boundary;

use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\RunId;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Common\TurnId;
use AgenToolsPlatform\Core\Common\UtcInstant;
use AgenToolsPlatform\Core\Context\ContextAccess;
use AgenToolsPlatform\Core\Context\ContextBlock;
use AgenToolsPlatform\Core\Context\ContextSnapshot;
use AgenToolsPlatform\Core\Context\ContextTarget;
use AgenToolsPlatform\Core\Context\DeploymentAccess;
use AgenToolsPlatform\Core\Context\ReadContextCompiler;
use AgenToolsPlatform\Core\Context\SnapshotAccess;
use AgenToolsPlatform\Core\Context\TokenCounter;
use AgenToolsPlatform\Core\Profiles\BundleRef;
use AgenToolsPlatform\Core\Security\Correlation;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Core\Security\HostAuthorization;
use AgenToolsPlatform\Core\Security\HostIdentity;
use AiCore\Application\Lessons\PrepareLesson;
use AiCore\Contracts\MaterialPassageRead;
use AiCore\Contracts\MaterialPassageReader;
use AiCore\Contracts\MaterialPassageStatus;
use AiCore\Domain\Lessons\LessonIntent;
use AiCore\Infrastructure\AgenTools\ContentPassageAccess;
use AiCore\Infrastructure\AgenTools\ContentPassageBlock;
use AiCore\Infrastructure\Clients\Content\HttpMaterialPassageReader;
use AiCore\Tests\Support\AgenToolsContextFixture;
use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Tools\Testing\TransportPublicationFixture;
use Edufy\Wire\Client\CallContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';
require_once dirname(__DIR__, 6).'/tools/testing/TransportPublicationFixture.php';
require_once __DIR__.'/../../Support/AgenToolsContextFixture.php';

/** Actual AiCore binding → Content HTTP → Identity/School/Platform HTTP, each with its own runtime LOGIN. */
final class KbPassageHostTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const ACTOR = '01920000-0000-7000-8000-0000000000b1';

    private string $school;

    private OwnerApplications $owners;

    private array $credentials;

    private array $entry;

    private string $class;

    private string $contentUrl;

    private string $contentSecret;

    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        $this->school = (string) Str::uuid7();
        $this->owners = new OwnerApplications;
        $this->credentials = $this->fixture('identity', 'Identity', ['action' => 'issue']);
        $this->class = $this->fixture('school', 'Contingent', ['action' => 'seed', 'school' => $this->school])['class'];
        $this->owners->run('platform', 'modules/platform/Platform/tests/Fixtures/policy-snapshot.php', ['action' => 'seed']);
        $this->entry = $this->fixture('content', 'ContentStudio', ['action' => 'publish']);

        $env = ['CONTENT_MATERIAL_READ_ENABLED' => 'true'];
        foreach ([
            'identity' => ['identity.principals.validate', 'identity.principal.resolve'],
            'school' => ['school.actor_context.resolve', 'school.enrollment.verify', 'school.structure.read'],
            'platform' => ['platform.scope_level_registry.active_levels_for'],
        ] as $owner => $operations) {
            $secret = bin2hex(random_bytes(24));
            $env['CONTENT_'.strtoupper($owner).'_URL'] = $this->owners->serve($owner, [$this->grant('content', $secret, $operations)]);
            $env['CONTENT_'.strtoupper($owner).'_CREDENTIAL'] = $secret;
        }
        $this->contentSecret = bin2hex(random_bytes(24));
        $this->contentUrl = $this->owners->serve('content', [
            $this->grant('ai', $this->contentSecret, ['content.passages.read']),
            $this->grant('ai', $this->contentSecret.'ungranted', ['content.visibility.check']),
            $this->grant('community', $this->contentSecret.'foreign', ['content.passages.read']),
        ], $env, router: 'modules/content/ContentStudio/tests/Fixtures/material-passage-router.php');
        foreach (['AI_CONTENT_URL' => $this->contentUrl, 'AI_CONTENT_CREDENTIAL' => $this->contentSecret] as $name => $value) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name.'='.$value);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->owners)) {
            $this->owners->stop();
        }
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_current_source_rights_reapproval_preserves_basis_and_denies_explicit_clear_without_effects(): void
    {
        $this->entry = $this->fixture('content', 'ContentStudio', ['action' => 'publish', 'source_type' => 'modern_textbook']);
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
            $reader = $this->reader();
            $first = $this->read($reader);
            self::assertSame(MaterialPassageStatus::Available, $first->status);
            $this->sourceTransition('reopen');
            $this->noText(MaterialPassageStatus::Denied, $this->read($reader));
            $approved = $this->sourceTransition('approve');
            self::assertFalse($approved['refused']);
            self::assertSame('Retained native owner license', $approved['source']['license_basis']);
            $again = $this->read($reader);
            self::assertSame(MaterialPassageStatus::Available, $again->status);
            foreach (['entry_id', 'material_revision', 'publication_basis_id', 'section_hash', 'source_id'] as $field) {
                self::assertSame($first->passage[$field], $again->passage[$field]);
            }
            $this->sourceTransition('reopen');
            $refused = $this->sourceTransition('approve', ['license_basis' => null]);
            self::assertTrue($refused['refused']);
            self::assertTrue($refused['unchanged']);
            self::assertSame(1, $refused['audit_delta']);
            self::assertSame(1, $refused['denied_audits']);
            self::assertSame(0, $refused['outbox_delta']);
            $this->noText(MaterialPassageStatus::Denied, $this->read($reader));
            $this->sourceTransition('reject');
            $this->noText(MaterialPassageStatus::Denied, $this->read($reader));
        });
    }

    public function test_current_source_rights_methodology_review_rejection_and_reopen_never_disclose_old_passage(): void
    {
        $this->entry = $this->fixture('content', 'ContentStudio', ['action' => 'publish', 'source_type' => 'extracted_methodology']);
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
            $reader = $this->reader();
            self::assertSame(MaterialPassageStatus::Available, $this->read($reader)->status);
            $this->sourceTransition('submit');
            $this->noText(MaterialPassageStatus::Denied, $this->read($reader));
            $this->sourceTransition('reject');
            $this->noText(MaterialPassageStatus::Denied, $this->read($reader));
            $this->sourceTransition('reopen');
            $this->noText(MaterialPassageStatus::Denied, $this->read($reader));
            $this->sourceTransition('approve');
            $current = $this->read($reader);
            self::assertSame(MaterialPassageStatus::Available, $current->status);
            self::assertSame($this->entry['material_revision'], $current->passage['material_revision']);
            self::assertSame($this->entry['published_basis_id'], $current->passage['publication_basis_id']);
            self::assertSame($this->entry['source_id'], $current->passage['source_id']);
        });
    }

    private function sourceTransition(string $edge, array $changes = []): array
    {
        return $this->fixture('content', 'ContentStudio', ['action' => 'source_transition',
            'source_id' => $this->entry['source_id'], 'edge' => $edge, 'changes' => $changes]);
    }

    public function test_real_owner_and_bound_consumer_preserve_provenance_private_sections_revision_withdrawal_and_session_revoke(): void
    {
        self::assertSame('ai_runtime', DB::selectOne('SELECT session_user AS login')->login);
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
            $reader = $this->reader();
            self::assertInstanceOf(HttpMaterialPassageReader::class, $reader);
            $read = $this->read($reader);
            self::assertSame(MaterialPassageStatus::Available, $read->status);
            self::assertSame('Разрешённый текст 🌍', $read->passage['text']);
            self::assertSame($this->entry['published_basis_id'], $read->passage['publication_basis_id']);
            self::assertSame($this->entry['material_revision'], $read->passage['material_revision']);
            self::assertSame(self::ACTOR, $read->passage['rights']['actor_id']);
            self::assertSame($this->class, $read->passage['rights']['class_id']);
            self::assertStringNotContainsString('ANSWER-KEY', json_encode($read->passage, JSON_THROW_ON_ERROR));
            $this->noText(MaterialPassageStatus::Denied, $this->read($reader, section: 0));
            $this->noText(MaterialPassageStatus::Stale, $this->read($reader, revision: $this->entry['material_revision'] + 1));
            $event = new EventEnvelopeData((string) Str::uuid7(), 'moderation.verdict.revoked', 1, new DateTimeImmutable,
                null, ['type' => 'system', 'id' => null], ['verdict_id' => $this->entry['verdict_id'], 'owner' => 'content',
                    'object_revision' => $this->entry['material_revision'], 'school_id' => null]);
            TransportPublicationFixture::publish($event, 'moderation', 'content.kb_revision_withdrawal');
            $withdrawal = $this->fixture('content', 'ContentStudio', ['action' => 'withdraw']);
            self::assertSame(1, $withdrawal['consumed']);
            $deliveries = OwnerRuntimeFixture::deliveries($event->eventId);
            self::assertSame('completed', $deliveries[0]->state, json_encode($deliveries, JSON_THROW_ON_ERROR));
            $this->noText(MaterialPassageStatus::Withdrawn, $this->read($reader));
            self::assertGreaterThan(0, $this->fixture('identity', 'Identity', ['action' => 'revoke'])['revoked']);
            $this->refuses('forbidden', fn () => $this->read($reader));
        });
    }

    public function test_service_grants_actor_audience_and_current_enrollment_are_independent_and_never_cached(): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
            foreach (['forged', $this->credentials['school']] as $credential) {
                $this->refuses('forbidden', fn () => $this->read($this->reader($credential)));
            }
            foreach ([str_repeat('wrong', 8) => 'unauthenticated', $this->contentSecret.'ungranted' => 'forbidden',
                $this->contentSecret.'foreign' => 'forbidden'] as $secret => $reason) {
                putenv('AI_CONTENT_CREDENTIAL='.$secret);
                $this->refuses($reason, fn () => $this->read($this->reader()));
            }
            putenv('AI_CONTENT_CREDENTIAL='.$this->contentSecret);
            $reader = $this->reader();
            self::assertSame(MaterialPassageStatus::Available, $this->read($reader)->status);
            $this->refuses('forbidden', fn () => $this->read($reader, actor: (string) Str::uuid7()));
            $this->refuses('forbidden', fn () => $this->read($reader, class: (string) Str::uuid7()));
            self::assertTrue($this->fixture('school', 'Contingent', ['action' => 'leave', 'school' => $this->school])['left']);
            $this->refuses('forbidden', fn () => $this->read($reader));
        });
    }

    public function test_compiler_rechecks_content_on_finalize_and_snapshot_reuse_after_durable_withdrawal(): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
            [$compiler, $plan, $target, $counter, $now, $text] = $this->passageCompiler();
            $compiled = $compiler->finalize($plan, $target, $counter, $now);
            self::assertStringContainsString($text, $compiled->rendered);
            self::assertStringNotContainsString('ANSWER-KEY', $compiled->rendered);
            $snapshotAccess = new class implements SnapshotAccess
            {
                public function permits(ExecutionContext $context, ContextSnapshot $snapshot): bool
                {
                    return true; // Snapshot custody is an explicit fixture; current material access is real.
                }
            };
            $compiler->authorizeReuse($plan, $compiled, $snapshotAccess, $now);
            $manifest = $compiled->manifestJson;
            $this->withdrawPassage();
            $after = $compiler->finalize($plan, $target, $counter, $now);
            self::assertStringNotContainsString($text, $after->rendered);
            self::assertStringContainsString('owner_denied', $after->manifestJson);
            $this->stale(fn () => $compiler->authorizeReuse($plan, $compiled, $snapshotAccess, $now));
            self::assertSame($manifest, $compiled->manifestJson);
        });
    }

    public static function compilerAuthorityLosses(): array
    {
        return [['enrollment'], ['session']];
    }

    #[DataProvider('compilerAuthorityLosses')]
    public function test_compiler_content_access_has_no_positive_cache_after_current_authority_loss(string $change): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($change): void {
            [$compiler, $plan, $target, $counter, $now, $text] = $this->passageCompiler();
            self::assertStringContainsString($text, $compiler->finalize($plan, $target, $counter, $now)->rendered);
            if ($change === 'enrollment') {
                self::assertTrue($this->fixture('school', 'Contingent', ['action' => 'leave', 'school' => $this->school])['left']);
            } else {
                self::assertGreaterThan(0, $this->fixture('identity', 'Identity', ['action' => 'revoke'])['revoked']);
            }
            $this->refuses('forbidden', fn () => $compiler->finalize($plan, $target, $counter, $now));
            $this->refuses('forbidden', fn () => $compiler->finalize($plan, $target, $counter, $now));
        });
    }

    public function test_compiler_refuses_withdrawal_during_counting_before_returning_compiled_bytes(): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
            [$compiler, $plan, $target, $counter, $now] = $this->passageCompiler();
            $late = new class($counter, fn () => $this->withdrawPassage()) implements TokenCounter
            {
                private bool $withdrawn = false;

                public function __construct(private TokenCounter $counter, private \Closure $withdraw) {}

                public function deployment(): Ref
                {
                    return $this->counter->deployment();
                }

                public function version(): string
                {
                    return $this->counter->version();
                }

                public function confidence(): string
                {
                    return $this->counter->confidence();
                }

                public function count(string $rendered): int
                {
                    if (! $this->withdrawn) {
                        $this->withdrawn = true;
                        ($this->withdraw)();
                    }

                    return $this->counter->count($rendered);
                }
            };
            $this->stale(fn () => $compiler->finalize($plan, $target, $late, $now));
        });
    }

    public function test_lesson_preparation_preserves_intent_exact_material_states_and_current_provenance(): void
    {
        self::assertSame('ai_runtime', DB::selectOne('SELECT session_user AS login')->login);
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
            $reader = $this->reader();
            self::assertInstanceOf(HttpMaterialPassageReader::class, $reader);
            $prepare = app()->makeWith(PrepareLesson::class, ['passages' => $reader]);
            $intent = new LessonIntent('Помоги понять закон сохранения энергии.', 'explain');
            $read = fn (int $section = 1, ?int $revision = null, ?string $learner = null) => $prepare->execute(
                $intent, $learner ?? self::ACTOR, $this->class, $this->entry['topic_id'], $this->entry['id'],
                $section, $revision ?? $this->entry['material_revision']);
            $prepared = $read();
            self::assertSame($intent, $prepared->intent);
            self::assertSame(MaterialPassageStatus::Available, $prepared->material->status);
            self::assertSame('Разрешённый текст 🌍', $prepared->material->passage['text']);
            self::assertSame($this->entry['published_basis_id'], $prepared->material->passage['publication_basis_id']);
            self::assertSame($this->entry['material_revision'], $prepared->material->passage['material_revision']);
            self::assertSame(self::ACTOR, $prepared->material->passage['rights']['actor_id']);
            self::assertSame($this->school, $prepared->material->passage['rights']['school_id']);
            self::assertSame($this->class, $prepared->material->passage['rights']['class_id']);
            self::assertSame('lesson.read', $prepared->material->passage['rights']['purpose']);
            self::assertStringNotContainsString('ANSWER-KEY', json_encode($prepared->material->passage, JSON_THROW_ON_ERROR));
            $private = $read(section: 0);
            self::assertSame(MaterialPassageStatus::Denied, $private->material->status);
            self::assertNull($private->material->passage);
            $stale = $read(revision: $this->entry['material_revision'] + 1);
            self::assertSame(MaterialPassageStatus::Stale, $stale->material->status);
            self::assertNull($stale->material->passage);
            $this->refuses('forbidden', fn () => $read(learner: (string) Str::uuid7()));
            $this->withdrawPassage();
            $withdrawn = $read();
            self::assertSame(MaterialPassageStatus::Withdrawn, $withdrawn->material->status);
            self::assertNull($withdrawn->material->passage);
            self::assertSame('Разрешённый текст 🌍', $prepared->material->passage['text']);
        });
    }

    #[DataProvider('compilerAuthorityLosses')]
    public function test_lesson_preparation_rechecks_current_authority_on_the_same_consumer(string $change): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($change): void {
            $prepare = app()->makeWith(PrepareLesson::class, ['passages' => $this->reader()]);
            $read = fn () => $prepare->execute(new LessonIntent('Проверь мой ход рассуждения.', 'check'),
                self::ACTOR, $this->class, $this->entry['topic_id'], $this->entry['id'], 1, $this->entry['material_revision']);
            self::assertSame(MaterialPassageStatus::Available, $read()->material->status);
            if ($change === 'enrollment') {
                self::assertTrue($this->fixture('school', 'Contingent', ['action' => 'leave', 'school' => $this->school])['left']);
            } else {
                self::assertGreaterThan(0, $this->fixture('identity', 'Identity', ['action' => 'revoke'])['revoked']);
            }
            $this->refuses('forbidden', $read);
        });
    }

    public function test_lesson_preparation_refuses_sql_before_owner_io_and_does_not_hide_an_outage_as_missing_material(): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
            $prepare = app()->makeWith(PrepareLesson::class, ['passages' => $this->reader()]);
            $read = fn () => $prepare->execute(new LessonIntent('Предложи упражнение.', 'practice'),
                self::ACTOR, $this->class, $this->entry['topic_id'], $this->entry['id'], 1, $this->entry['material_revision']);
            self::assertSame(MaterialPassageStatus::Available, $read()->material->status);
            $this->owners->stop();
            try {
                DB::transaction($read);
                self::fail('Lesson preparation attempted owner IO inside SQL.');
            } catch (\LogicException $failure) {
                self::assertSame('Lesson preparation requires owner observations outside a database transaction.', $failure->getMessage());
            }
            $this->expectException(CapabilityUnavailable::class);
            $read();
        });
    }

    private function passageCompiler(): array
    {
        self::assertSame('ai_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $reader = $this->reader();
        $read = $this->read($reader);
        self::assertSame(MaterialPassageStatus::Available, $read->status);
        $tenant = new TenantId($this->school);
        $host = new class(self::ACTOR) implements HostAuthorization
        {
            public function __construct(private string $actor) {}

            public function authorize(SessionId $session, string $purpose): HostIdentity
            {
                return new HostIdentity($session->tenant, new Ref($session->tenant, $this->actor), null,
                    new Ref($session->tenant, 'fixture-host-policy'), 'fixture-v1');
            }
        };
        $context = ExecutionContext::fromHost($host, new SessionId($tenant, 'fixture-session'), 'lesson.read', new Correlation('fixture-trace', 'fixture-request'));
        $hasher = app(CanonicalHasher::class);
        $expires = new UtcInstant(now('UTC')->addMinutes(5)->format('Y-m-d\TH:i:s\Z'));
        $now = new UtcInstant(now('UTC')->format('Y-m-d\TH:i:s\Z'));
        $block = app(ContentPassageBlock::class)->from($read, $context, $this->class, $expires);
        $policy = new AgenToolsContextFixture;
        // The base host policy and deployment/counting remain explicit fixtures; Content authority does not.
        $access = app()->makeWith(ContentPassageAccess::class, ['host' => $policy, 'reader' => $reader, 'passage' => $read, 'classId' => $this->class]);
        app()->instance(ContextAccess::class, $access);
        app()->instance(DeploymentAccess::class, $policy);
        $blocks = [];
        foreach (['policy' => 'Keep child safety rules.', 'input' => 'Помоги понять тему.'] as $kind => $text) {
            $ref = new Ref($tenant, $kind);
            $blocks[] = new ContextBlock($ref, $kind, $ref, '1', new Ref($tenant, 'ai'),
                $kind === 'policy' ? 'policy' : 'untrusted', 'restricted', 'lesson.read', $ref, $text, $expires, true, 100, $hasher);
        }
        $compiler = app(ReadContextCompiler::class);
        $plan = $compiler->buildPlan($context, new TurnId($tenant, 'fixture-turn'), new RunId($tenant, 'fixture-run'),
            new BundleRef(new Ref($tenant, 'fixture-profile'), 1, $hasher->hash($tenant, 'fixture-profile', ['version' => 1])), [...$blocks, $block], $now);
        $target = new ContextTarget(new Ref($tenant, 'fixture-deployment'), 4096, 128, 0, 128);

        return [$compiler, $plan, $target, AgenToolsContextFixture::counter($target->deployment), $now, $read->passage['text']];
    }

    private function withdrawPassage(): void
    {
        $event = new EventEnvelopeData((string) Str::uuid7(), 'moderation.verdict.revoked', 1, new DateTimeImmutable,
            null, ['type' => 'system', 'id' => null], ['verdict_id' => $this->entry['verdict_id'], 'owner' => 'content',
                'object_revision' => $this->entry['material_revision'], 'school_id' => null]);
        TransportPublicationFixture::publish($event, 'moderation', 'content.kb_revision_withdrawal');
        self::assertSame(1, $this->fixture('content', 'ContentStudio', ['action' => 'withdraw'])['consumed']);
        self::assertSame('completed', OwnerRuntimeFixture::deliveries($event->eventId)[0]->state);
    }

    private function stale(callable $operation): void
    {
        try {
            $operation();
            self::fail('Stale Content must not release pinned compiled bytes.');
        } catch (ContractViolation $error) {
            self::assertSame(ErrorCode::StaleContext, $error->errorCode);
        }
    }

    private function reader(?string $credential = null): MaterialPassageReader
    {
        return app()->makeWith(MaterialPassageReader::class, ['context' => new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'school', 'owner' => 'content', 'id' => $this->school, 'purpose' => 'passages.read'], $credential ?? $this->credentials['ai'])]);
    }

    private function read(MaterialPassageReader $reader, int $section = 1, ?int $revision = null, ?string $actor = null, ?string $class = null): MaterialPassageRead
    {
        return $reader->read($actor ?? self::ACTOR, $class ?? $this->class, $this->entry['topic_id'], $this->entry['id'],
            $section, $revision ?? $this->entry['material_revision']);
    }

    private function noText(MaterialPassageStatus $status, MaterialPassageRead $read): void
    {
        self::assertSame($status, $read->status);
        self::assertNull($read->passage);
    }

    private function refuses(string $reason, callable $call): void
    {
        try {
            $call();
            self::fail('The actual owner must refuse the read.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('wire:'.$reason.':not_applied', $error->reason);
        }
    }

    private function fixture(string $owner, string $module, array $input): array
    {
        $result = $this->owners->run($owner, 'modules/'.$owner.'/'.$module.'/tests/Fixtures/material-passage.php', $input + ['actor' => self::ACTOR]);
        self::assertSame($owner.'_runtime', $result['login']);

        return $result;
    }

    private function grant(string $caller, string $secret, array $operations): array
    {
        return ['caller' => $caller, 'sha256' => hash('sha256', $secret), 'testing' => true, 'operations' => $operations];
    }
}

<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit\Clients\Content;

use AiCore\Contracts\MaterialPassageRead;
use AiCore\Contracts\MaterialPassageReader;
use AiCore\Contracts\MaterialPassageStatus;
use AiCore\Contracts\SessionKnowledgePort;
use AiCore\Infrastructure\Clients\Content\HttpMaterialPassageReader;
use AiCore\Infrastructure\Unavailable\ContentSessionKnowledgeUnavailable;
use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** Consumer through real HTTP and the owner schema; producer authorization is covered by KbPassageWireTest. */
final class HttpMaterialPassageReaderTest extends ServiceTestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const LEARNER = '01920000-0000-7000-8000-000000000002';

    private const CLASS_ID = '01920000-0000-7000-8000-000000000003';

    private const ENTRY = '01920000-0000-7000-8000-000000000004';

    private const TOPIC = '01920000-0000-7000-8000-000000000005';

    private DoubleServer $server;

    private ContractCatalog $catalog;

    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        DB::partialMock()->shouldReceive('transactionLevel')->andReturn(0)->byDefault();
        foreach (['AI_CONTENT_URL', 'AI_CONTENT_CREDENTIAL'] as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
        }
        $this->catalog = new ContractCatalog(dirname(__DIR__, 7).'/contracts');
        $autoload = dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $this->server = (new DoubleServer($this->catalog->contractsDir, 'content', 'ai',
            sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/material-'.bin2hex(random_bytes(4)), $autoload))->start();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        parent::tearDown();
    }

    public function test_explicit_provider_context_reads_a_bounded_passage_without_changing_legacy_knowledge_bindings(): void
    {
        $this->plan($this->available());
        $endpoint = $this->server->endpoint();
        putenv('AI_CONTENT_URL='.$endpoint->baseUrl);
        putenv('AI_CONTENT_CREDENTIAL='.substr($endpoint->authorization(), 7));
        $this->school(function (): void {
            $reader = app()->makeWith(MaterialPassageReader::class, ['context' => $this->context()]);
            self::assertInstanceOf(HttpMaterialPassageReader::class, $reader);
            $result = $this->read($reader);
            self::assertSame(MaterialPassageStatus::Available, $result->status);
            self::assertSame('Разрешённый фрагмент.', $result->passage['text']);
            self::assertSame(self::ENTRY, $result->passage['entry_id']);
            self::assertInstanceOf(ContentSessionKnowledgeUnavailable::class, app(SessionKnowledgePort::class));
        });
    }

    #[DataProvider('noTextStatuses')]
    public function test_nonavailability_keeps_its_exact_status_and_never_becomes_a_passage(string $status): void
    {
        $this->plan(['status' => $status, 'passage' => null]);
        $this->school(function () use ($status): void {
            $result = $this->read($this->reader());
            self::assertSame($status, $result->status->value);
            self::assertNull($result->passage);
        });
    }

    public static function noTextStatuses(): iterable
    {
        foreach (['missing', 'unpublished', 'withdrawn', 'stale', 'denied', 'empty'] as $status) {
            yield $status => [$status];
        }
    }

    #[DataProvider('wrongBindings')]
    public function test_schema_valid_but_wrong_content_or_audience_binding_is_rejected(string $field): void
    {
        $result = $this->available();
        if ($field === 'hash') {
            $result['passage']['section_hash'] = 'sha-256:'.str_repeat('0', 64);
        } elseif ($field === 'bytes') {
            $result['passage']['text'] = str_repeat('я', 2049);
            $result['passage']['section_hash'] = 'sha-256:'.hash('sha256', $result['passage']['text']);
        } elseif (str_starts_with($field, 'rights.')) {
            $result['passage']['rights'][substr($field, 7)] = '01920000-0000-7000-8000-000000000099';
        } else {
            $result['passage'][$field] = in_array($field, ['material_revision', 'section_index'], true)
                ? 99 : '01920000-0000-7000-8000-000000000099';
        }
        $this->plan($result);
        $this->school(function (): void {
            $this->expectException(CapabilityUnavailable::class);
            $this->expectExceptionMessage('wire:contract_violation:not_applied');
            $this->read($this->reader());
        });
    }

    public static function wrongBindings(): iterable
    {
        foreach (['entry_id', 'topic_id', 'material_revision', 'section_index', 'rights.actor_id',
            'rights.school_id', 'rights.class_id', 'hash', 'bytes'] as $field) {
            yield $field => [$field];
        }
    }

    public function test_same_query_is_reauthorized_instead_of_reusing_a_positive_result(): void
    {
        $this->school(function (): void {
            $reader = $this->reader();
            $this->plan($this->available());
            self::assertSame(MaterialPassageStatus::Available, $this->read($reader)->status);
            $this->plan(['status' => 'withdrawn', 'passage' => null]);
            self::assertSame(MaterialPassageStatus::Withdrawn, $this->read($reader)->status);
        });
    }

    public function test_owner_refusal_outage_and_timeout_never_fall_back_to_empty_material(): void
    {
        $this->school(function (): void {
            foreach (['reject', 'unavailable', 'timeout'] as $scenario) {
                $this->server->plan([HttpMaterialPassageReader::OPERATION => ['scenario' => $scenario]]);
                try {
                    $this->read($this->reader(['default' => 0.1, 'sensitive' => 0.1]));
                    self::fail('Owner failure became a material result.');
                } catch (CapabilityUnavailable $error) {
                    self::assertStringStartsWith('wire:', $error->reason);
                }
            }
        });
    }

    public function test_missing_context_configuration_and_tenant_mismatch_refuse_before_owner_io(): void
    {
        $this->school(function (): void {
            try {
                app(MaterialPassageReader::class);
                self::fail('Missing actor context was accepted.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('actor_context_required', $error->reason);
            }
            try {
                app()->makeWith(MaterialPassageReader::class, ['context' => $this->context()]);
                self::fail('Missing Content endpoint was accepted.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('owning_protocol_not_configured', $error->reason);
            }
            $context = new CallContext(CallContext::uuid(), CallContext::uuid(),
                ['type' => 'school', 'owner' => 'content', 'id' => self::SCHOOL, 'purpose' => 'passages.read']);
            try {
                $this->read(new HttpMaterialPassageReader(new WireClient($this->catalog, $this->server->endpoint()),
                    app(TenantContext::class), $context));
                self::fail('Machine-only context was accepted.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('actor_context_required', $error->reason);
            }
            $reader = $this->reader();
            app(TenantContext::class)->runFor(new TenantKey('school', self::ENTRY), function () use ($reader): void {
                $this->expectException(CapabilityUnavailable::class);
                $this->expectExceptionMessage('actor_context_required');
                $this->read($reader);
            });
        });
    }

    private function reader(array $budgets = WireClient::BUDGETS): HttpMaterialPassageReader
    {
        return new HttpMaterialPassageReader(new WireClient($this->catalog, $this->server->endpoint(), $budgets),
            app(TenantContext::class), $this->context());
    }

    private function context(): CallContext
    {
        return new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'school', 'owner' => 'content', 'id' => self::SCHOOL, 'purpose' => 'passages.read'], 'actor-proof');
    }

    private function read(MaterialPassageReader $reader): MaterialPassageRead
    {
        return $reader->read(self::LEARNER, self::CLASS_ID, self::TOPIC, self::ENTRY, 1, 4);
    }

    private function school(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), $operation);
    }

    private function plan(array $result): void
    {
        $this->server->plan([HttpMaterialPassageReader::OPERATION => ['scenario' => 'success', 'data' => ['result' => $result]]]);
    }

    private function available(): array
    {
        $text = 'Разрешённый фрагмент.';

        return ['status' => 'available', 'passage' => [
            'entry_id' => self::ENTRY, 'topic_id' => self::TOPIC, 'version' => 1, 'material_revision' => 4,
            'publication_basis_id' => '01920000-0000-7000-8000-000000000006', 'source_id' => null,
            'section_index' => 1, 'text' => $text, 'section_hash' => 'sha-256:'.hash('sha256', $text),
            'observed_at' => '2026-11-04T00:00:00Z', 'rights' => ['decision' => 'allowed',
                'actor_id' => self::LEARNER, 'school_id' => self::SCHOOL, 'class_id' => self::CLASS_ID,
                'purpose' => 'lesson.read', 'audience_proof' => 'sha-256:'.str_repeat('0', 64)],
        ]];
    }
}

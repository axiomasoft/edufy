<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Closure;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Files\Application\Permissions\CanonicalActor;
use Files\Domain\Retention\StatutoryRetentionCalculator;
use Files\Infrastructure\Vaulter\DeterministicTestScanner;
use Files\Tests\Support\FixedActor;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Content\ScanInput;
use Vaulter\Media\Content\ScanResult;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Contracts\Cas\ContentStore;

abstract class DocumentVaultWireCase extends ServiceTestCase
{
    protected const string PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";

    protected string $school;

    protected int $requests = 0;

    private bool $runtimeSwitched = false;

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::scalar('SELECT session_user') !== 'files_runtime') {
            if (DB::scalar("SELECT to_regclass('files.att_legal_holds')") === null
                || DB::scalar("SELECT to_regclass('files.v_ai_run_delegations')") === null) {
                $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            }
            OwnerRuntimeFixture::connect();
            $this->runtimeSwitched = true;
        }
        self::assertSame('files_runtime', DB::scalar('SELECT session_user'));

        $this->school = CallContext::uuid();
        $this->app->instance(CanonicalActor::class, new FixedActor);
        Storage::fake('files');
        config(['files.vaulter.retention.accounting_min_years' => 2]);
        $operations = array_keys(app(ContractCatalog::class)->operations('files'));
        $credentials = [];
        foreach (['commerce', 'school', 'admin'] as $caller) {
            $this->tokens[$caller] = bin2hex(random_bytes(24));
            $credentials[] = ['caller' => $caller, 'operations' => $operations, 'testing' => true,
                'sha256' => hash('sha256', $this->tokens[$caller])];
        }
        config(['files.wire.credentials' => $credentials]);
    }

    protected function tearDown(): void
    {
        if ($this->runtimeSwitched) {
            OwnerRuntimeFixture::restore();
        }
        parent::tearDown();
    }

    protected function client(string $caller): WireClient
    {
        $catalog = app(ContractCatalog::class);
        $http = new Client(['handler' => function (RequestInterface $request) use ($catalog) {
            $this->requests++;
            $path = $request->getUri()->getPath();
            $operation = $catalog->byPath('files', $path);
            self::assertNotNull($operation);
            $body = (string) $request->getBody();
            self::assertSame([], $catalog->validator()->validate(json_decode($body, flags: JSON_THROW_ON_ERROR), $operation->requestSchemaId));
            $response = $this->call($request->getMethod(), $this->path($request->getUri()), server: [
                'HTTP_AUTHORIZATION' => $request->getHeaderLine('Authorization'),
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ], content: $body);
            $wireResponse = (string) $response->getContent();
            $schema = $response->status() === 200 ? $operation->responseSchemaId : 'https://contracts.edufy.internal/_shared/error.schema.json';
            self::assertSame([], $catalog->validator()->validate(json_decode($wireResponse, flags: JSON_THROW_ON_ERROR), $schema), $wireResponse);

            return Create::promiseFor(new Response($response->status(), $response->headers->all(), $wireResponse));
        }]);

        return new WireClient($catalog, new OwnerEndpoint($caller, 'files', 'http://localhost', $this->tokens[$caller], testing: true), http: $http);
    }

    protected function wire(string $operation, array $payload, string $caller = 'commerce', string $environment = 'live', ?string $tenant = null): WireResult
    {
        return $this->client($caller)->call(operationId: $operation, payload: $payload, context: $this->context($operation, $environment, $tenant));
    }

    protected function context(string $operation, string $environment = 'live', ?string $tenant = null): CallContext
    {
        $purpose = substr($operation, strlen('files.')).($environment === 'test' ? '.test' : '');

        return new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'school', 'owner' => 'files', 'id' => $tenant ?? $this->school, 'purpose' => $purpose],
            FixedActor::SECRET);
    }

    protected function payload(string $bytes = self::PDF, string $filename = 'invoice.pdf', string $profile = 'billing-legal-docs', string $env = 'live'): array
    {
        return [
            'drive_profile' => $profile, 'folder_path' => '/'.$env.'/invoice/2026', 'filename' => $filename,
            'content_type' => 'application/pdf', 'document_category' => 'invoice', 'reporting_year' => 2026,
            'legal_hold' => ['reason' => 'statutory_accounting_402fz', 'requested_until' => '2032-01-01T00:00:00Z'],
            'properties' => ['owner_ref' => $this->owner($profile), 'environment' => $env],
            'content_base64' => base64_encode($bytes), 'expected_sha256' => hash('sha256', $bytes),
        ];
    }

    protected function stage(string $bytes, string $filename = 'large.pdf', string $caller = 'commerce', string $profile = 'billing-legal-docs'): array
    {
        $operation = 'files.documents.uploads.init';
        $upload = $this->success($this->wire($operation, [
            'drive_profile' => $profile, 'owner_ref' => $this->owner($profile),
            'filename' => $filename, 'content_type' => 'application/pdf',
            'total_size_bytes' => strlen($bytes), 'expected_sha256' => hash('sha256', $bytes),
            'chunk_size_bytes' => 4_194_304,
        ], caller: $caller));
        self::assertSame(524_288_000, $upload['max_bytes']);
        foreach (str_split($bytes, 4_194_304) as $part => $chunk) {
            $offset = $part * 4_194_304;
            $this->requestUrl('PATCH', $upload['upload_chunk_url'], caller: $caller, body: $chunk,
                headers: ['HTTP_UPLOAD_OFFSET' => (string) $offset])->assertOk()->assertHeader('Upload-Offset', (string) ($offset + strlen($chunk)));
        }
        $this->requestUrl('POST', $upload['complete_url'], caller: $caller)->assertOk()->assertJsonPath('status', 'assembled');
        $session = $this->within(fn () => DB::table('v_upload_sessions')->where('upload_id', $upload['staged_upload_id'])->first());
        self::assertSame($this->school, $session->tenant_id);
        self::assertSame($upload['drive_id'], $session->drive_id);
        self::assertSame(FixedActor::ACCOUNT, $session->created_by);
        self::assertSame('assembled', $session->status);
        self::assertSame(strlen($bytes), (int) $session->received_bytes);
        self::assertGreaterThan(new DateTimeImmutable, new DateTimeImmutable($session->expires_at));

        $payload = $this->payload($bytes, $filename, $profile);
        unset($payload['content_base64']);

        return $payload + ['staged_upload_id' => $upload['staged_upload_id']];
    }

    protected function success(WireResult $result): array
    {
        self::assertTrue($result->ok(), json_encode([$result->httpStatus, $result->error, $result->details], JSON_THROW_ON_ERROR));
        self::assertSame(200, $result->httpStatus);

        return $result->data['result'];
    }

    protected function within(Closure $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school),
            fn () => app(VaulterDatabase::class)->transaction($operation));
    }

    protected function owner(string $profile = 'billing-legal-docs'): string
    {
        return ($profile === 'billing-legal-docs' ? 'billing_account:' : 'school:').$this->school;
    }

    protected function requestUrl(string $method, string $url, string $caller = 'commerce', string $body = '', array $headers = []): TestResponse
    {
        return $this->call($method, $this->path(new Uri($url)), server: $headers + [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens[$caller], 'HTTP_X_ACTOR_CREDENTIAL' => FixedActor::SECRET,
            'CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json',
        ], content: $body);
    }

    private function path(UriInterface $uri): string
    {
        return $uri->getPath().($uri->getQuery() === '' ? '' : '?'.$uri->getQuery());
    }

    protected function expire(string $id): void
    {
        $this->within(fn () => DB::table('v_upload_sessions')->where('upload_id', $id)->update(['expires_at' => now()->subHour()]));
    }
}

final class DocumentVaultWireTest extends DocumentVaultWireCase
{
    public function test_staged_store_uses_vaulter_and_replays_after_expiry(): void
    {
        $legacyQueries = [];
        DB::listen(static function (QueryExecuted $event) use (&$legacyQueries): void {
            if (str_contains($event->sql, 'att_uploads')) {
                $legacyQueries[] = $event->sql;
            }
        });
        $scanner = new class implements ContentScanner
        {
            public function key(): string
            {
                return 'deterministic-test';
            }

            public function version(): string
            {
                return '1';
            }

            public function scan(ScanInput $input): ScanResult
            {
                DocumentVaultWireTest::assertSame(0, DB::transactionLevel());

                return (new DeterministicTestScanner)->scan($input);
            }
        };
        $this->app->instance(ContentScanner::class, $scanner);
        $content = app(ContentStore::class);
        $blobs = app(BlobStore::class);
        $this->mock(ContentStore::class)->shouldReceive('stage')->once()->andReturnUsing(static function ($stream) use ($content) {
            self::assertSame(0, DB::transactionLevel());

            return $content->stage($stream);
        });
        $this->mock(BlobStore::class)->shouldReceive('commitStaged')->once()->andReturnUsing(static function ($staged, $scope, $disk) use ($blobs) {
            self::assertSame(0, DB::transactionLevel());

            return $blobs->commitStaged($staged, $scope, $disk);
        });
        $bytes = self::PDF.str_repeat(' ', 15_728_641);
        $staged = $this->stage($bytes);
        $id = $staged['staged_upload_id'];
        $operation = 'files.documents.store_immutable';
        $context = $this->context($operation);
        $client = $this->client('commerce');

        $foreignDrive = $staged;
        $foreignDrive['properties']['owner_ref'] = 'billing_account:'.CallContext::uuid();
        self::assertSame(ErrorCode::Forbidden, $this->wire($operation, $foreignDrive)->error);
        $this->within(fn () => DB::table('v_upload_sessions')->where('upload_id', $id)->update(['created_by' => CallContext::uuid()]));
        self::assertSame(ErrorCode::Forbidden, $this->wire($operation, $staged)->error);
        $this->within(fn () => DB::table('v_upload_sessions')->where('upload_id', $id)->update(['created_by' => FixedActor::ACCOUNT]));

        $first = $client->call($operation, $staged, $context);
        $data = $this->success($first);
        self::assertFalse($first->replayed);
        self::assertCount(12, $data);
        self::assertSame(hash('sha256', $bytes), $data['sha256']);
        self::assertSame(strlen($bytes), $data['size_bytes']);
        self::assertSame('2032-01-01T00:00:00Z', $data['statutory_floor_until']);
        self::assertTrue($data['encrypted']);

        $this->expire($id);
        $replay = $client->call($operation, $staged, $context);
        self::assertTrue($replay->replayed);
        self::assertEquals($data, $this->success($replay));
        self::assertSame(1, $this->within(fn () => DB::table('v_nodes')->where('drive_id', $data['drive_id'])->where('kind', 'file')->count()));

        $conflict = $client->call($operation, array_replace($staged, ['filename' => 'other.pdf']), $context);
        self::assertSame(ErrorCode::IdempotencyConflict, $conflict->error);
        self::assertSame(409, $conflict->httpStatus);
        $expired = $this->wire($operation, $staged);
        self::assertSame(ErrorCode::Invalid, $expired->error);
        self::assertSame(422, $expired->httpStatus);
        self::assertFalse($expired->retryable);
        self::assertSame([['pointer' => '/payload/staged_upload_id', 'reason' => 'files.staged_upload_expired']], $expired->details);
        self::assertSame([], $legacyQueries);
    }

    public function test_admin_and_school_can_complete_staged_uploads(): void
    {
        $bytes = self::PDF.str_repeat('x', 15_728_641);
        foreach (['admin' => 'billing-legal-docs', 'school' => 'school-materials'] as $caller => $profile) {
            $staged = $this->stage($bytes, caller: $caller, profile: $profile);
            $stored = $this->success($this->wire('files.documents.store_immutable', $staged, caller: $caller));
            self::assertSame($staged['expected_sha256'], $stored['sha256']);
        }
    }

    public function test_inline_admission_rejects_bad_hash_malware_and_closed_payload_violations(): void
    {
        $operation = 'files.documents.store_immutable';
        $payload = $this->payload();
        $result = $this->wire($operation, array_replace($payload, ['expected_sha256' => str_repeat('a', 64)]));
        self::assertSame(422, $result->httpStatus);
        self::assertSame('sha256_mismatch', $result->details[0]['reason']);
        $eicar = $this->wire($operation, $this->payload(self::PDF.'EICAR-STANDARD-ANTIVIRUS-TEST-FILE'));
        self::assertSame(422, $eicar->httpStatus);
        self::assertSame('virus_detected', $eicar->details[0]['reason']);

        $calls = $this->requests;
        foreach ([$payload + ['byte_size' => 1], $payload + ['upload_key' => 'old'],
            array_replace($payload, ['properties' => ['nested' => ['invalid']]])] as $invalid) {
            self::assertSame(ErrorCode::Invalid, $this->wire($operation, $invalid)->error);
        }
        self::assertSame($calls, $this->requests);
    }

    public function test_billing_upload_reserves_up_to_the_wire_limit(): void
    {
        $payload = [
            'drive_profile' => 'billing-legal-docs', 'owner_ref' => $this->owner(),
            'filename' => 'maximum.pdf', 'content_type' => 'application/pdf',
            'total_size_bytes' => 524_288_000, 'expected_sha256' => hash('sha256', self::PDF),
        ];
        self::assertSame(ErrorCode::Forbidden, $this->wire('files.documents.uploads.init', $payload, caller: 'school')->error);
        $upload = $this->success($this->wire('files.documents.uploads.init', $payload));
        $recorded = $this->within(fn () => DB::table('v_upload_sessions')
            ->where('upload_id', $upload['staged_upload_id'])->value('total_size_bytes'));
        self::assertSame(524_288_000, (int) $recorded);
        $oversize = $this->wire('files.documents.uploads.init', array_replace($payload, ['total_size_bytes' => 524_288_001]));
        self::assertSame(ErrorCode::Invalid, $oversize->error);
    }

    public function test_accounting_floor_covers_the_last_fractional_second_of_the_reporting_period(): void
    {
        $calculator = new StatutoryRetentionCalculator(2);
        foreach (['invoice', 'act', 'upd', 'credit_note', 'correction'] as $category) {
            self::assertSame('accounting_primary', $calculator->category($category));
            $floor = $calculator->floor($category, 2026, new DateTimeImmutable('2026-01-10T12:00:00Z'));
            self::assertSame('2032-01-01T00:00:00Z', StatutoryRetentionCalculator::timestamp($floor));
            self::assertGreaterThan(new DateTimeImmutable('2031-12-31T23:59:59.500Z'), $floor);
        }
    }
}

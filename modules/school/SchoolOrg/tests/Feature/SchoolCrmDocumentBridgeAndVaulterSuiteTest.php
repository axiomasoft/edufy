<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\DeferredIntent;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use SchoolOrg\Application\Ports\Files\SchoolCrmVaultPort;
use SchoolOrg\Application\Processes\CrmDocumentBridge;
use SchoolOrg\Application\Processes\SchoolCrmWorkspaceCoordinator;
use SchoolOrg\Domain\Models\ProcessInstance;
use SchoolOrg\Infrastructure\Clients\Files\HttpSchoolCrmVaultClient;

final class SchoolCrmDocumentBridgeAndVaulterSuiteTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_deferred_activation_creates_one_process_and_provisions_its_folder_outside_delivery(): void
    {
        $schoolId = (string) Str::uuid7();
        $actorId = (string) Str::uuid7();
        $payload = $this->activationPayload($schoolId);
        $folder = (string) Str::uuid7();
        $vault = $this->createMock(SchoolCrmVaultPort::class);
        $vault->expects(self::once())->method('allowsCrm')->with($schoolId, $actorId)->willReturn(true);
        $vault->expects(self::once())->method('ensureProcessFolder')->willReturnCallback(
            static function (string $school, string $process, string $operation, string $actor) use ($schoolId, $actorId, $folder): string {
                self::assertSame($schoolId, $school);
                self::assertSame($actorId, $actor);
                self::assertSame(0, DB::transactionLevel());
                self::assertTrue(Str::isUuid($process));
                self::assertTrue(Str::isUuid($operation));

                return $folder;
            },
        );
        $this->app->instance(SchoolCrmVaultPort::class, $vault);
        $event = $this->activationEvent($schoolId, $actorId, $payload);
        $handle = app(EventRegistry::class)->subscriber(CrmDocumentBridge::CONSUMER_KEY);

        app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($handle, $event, $folder): void {
            $deferred = DB::transaction(fn () => $handle($event));
            self::assertInstanceOf(DeferredIntent::class, $deferred);
            self::assertSame('workspace_pending', ProcessInstance::query()->sole()->status);
            $handle($event);
            $handle($event);
            $process = ProcessInstance::query()->sole();
            self::assertSame('draft', $process->status);
            self::assertSame($folder, $process->source_bindings['process_folder_node_id']);
            self::assertSame($event->payload['vault_folder_node_id'], $process->source_bindings['lead_folder_node_id']);
        });
    }

    public function test_s4_rejects_mismatched_event_scope_and_sensitive_input(): void
    {
        $schoolId = (string) Str::uuid7();
        $actorId = (string) Str::uuid7();
        $payload = $this->activationPayload($schoolId);
        $bridge = app(CrmDocumentBridge::class);
        app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $actorId, $payload, $bridge): void {
            $this->assertThrows(
                fn () => $bridge->handle($this->activationEvent((string) Str::uuid7(), $actorId, $payload)),
                LogicException::class,
            );
            $this->assertThrows(
                fn () => $bridge->handle($this->activationEvent($schoolId, $actorId, $payload + ['consent_text' => 'private'])),
                LogicException::class,
            );
            self::assertSame(0, ProcessInstance::query()->count());
        });
    }

    public function test_s4_folder_uuid_goes_through_file_authorization_and_entitlement_denial_stops_files_call(): void
    {
        $schoolId = (string) Str::uuid7();
        $actorId = (string) Str::uuid7();
        $folderId = (string) Str::uuid7();
        $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
        $calls = [];
        $fixture = static function (RequestInterface $request) use (&$calls, $schoolId, $folderId): Response {
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $calls[] = $request->getUri()->getPath();
            self::assertSame($schoolId, $body['scope']['id']);
            self::assertSame($folderId, $body['payload']['file_id']);

            return new Response(200, [], json_encode([
                'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => null],
            ], JSON_THROW_ON_ERROR));
        };
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([$fixture]))]);
        $wire = new WireClient($catalog, new OwnerEndpoint('school', 'files', 'http://localhost', str_repeat('x', 32), true), http: $http);
        $tenant = app(TenantContext::class);
        $workspace = new SchoolCrmWorkspaceCoordinator(
            new HttpSchoolCrmVaultClient(fn () => $wire, $tenant, fn () => 'test-actor-credential', static function () use (&$calls): bool { return $calls === []; }),
            $tenant,
        );
        $tenant->runFor(new TenantKey('school', $schoolId), function () use ($workspace, $schoolId, $actorId, $folderId): void {
            self::assertNull($workspace->authorizeAttachment($schoolId, $folderId, $actorId));
            $this->assertThrows(fn () => $workspace->authorizeAttachment($schoolId, $folderId, $actorId), AuthorizationException::class);
        });
        self::assertSame(['/internal/v1/downloads/authorize'], $calls);
    }

    /** @return array<string, string|null> */
    private function activationPayload(string $schoolId): array
    {
        $payload = ['school_id' => $schoolId, 'paid_service_ref' => null];
        foreach (['enrollment_request_id', 'enrollment_id', 'student_id', 'vault_folder_node_id', 'order_operation_id', 'invoice_operation_id'] as $key) {
            $payload[$key] = (string) Str::uuid7();
        }

        return $payload;
    }

    /** @param array<string, mixed> $payload */
    private function activationEvent(string $schoolId, string $actorId, array $payload): EventEnvelopeData
    {
        return new EventEnvelopeData((string) Str::uuid7(), CrmDocumentBridge::EVENT, 1, new DateTimeImmutable,
            $schoolId, ['type' => 'user', 'id' => $actorId], $payload);
    }
}

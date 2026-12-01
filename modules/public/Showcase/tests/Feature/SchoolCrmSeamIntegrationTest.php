<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Showcase\Application\Enrollment\ActivateRequest;
use Showcase\Application\Enrollment\ApproveRequest;
use Showcase\Application\Ports\Files\CrmVaultPort;
use Showcase\Application\Ports\School\EnrollmentService;
use Showcase\Application\Ports\School\SchoolMembershipData;
use Showcase\Application\Ports\School\SchoolMembershipReader;
use Showcase\Domain\Enums\EnrollmentRequestStatus;
use Showcase\Domain\Models\EnrollmentRequest;
use Showcase\Domain\Models\Site;
use Showcase\Infrastructure\Clients\Files\HttpCrmVaultClient;
use Showcase\Infrastructure\Clients\School\HttpEnrollmentService;

uses(ServiceTestCase::class, CommittedDatabase::class);

function admitCrmApproval(?string $denied = null): Closure
{
    $app = app();
    $base = $app->basePath();
    $catalog = ServiceCatalog::read('capabilities.json');
    $root = storage_path('approval-'.Str::uuid7());
    File::ensureDirectoryExists($root.'/bootstrap/catalog');
    File::copyDirectory($base.'/bootstrap/catalog', $root.'/bootstrap/catalog');
    foreach (['state_machine_execution', 'enrollment_authorization'] as $name) {
        $catalog['capabilities']['public.showcase.'.$name]['available'] = $name !== $denied;
    }
    File::put($root.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
    $app->setBasePath($root);

    return static function () use ($app, $base, $root): void {
        $app->setBasePath($base);
        File::deleteDirectory($root);
    };
}

beforeEach(function (): void {
    $this->catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $this->school = (string) Str::uuid7();
    $this->actor = (string) Str::uuid7();
    $this->student = (string) Str::uuid7();
    $this->folder = (string) Str::uuid7();
    $this->drive = (string) Str::uuid7();
    $this->enrollment = (string) Str::uuid7();
    $this->tenant = app(TenantContext::class);
    $this->withinSchool = fn (Closure $work) => $this->tenant->runFor(new TenantKey('school', $this->school), $work);
    $this->app->instance(SchoolMembershipReader::class, new class implements SchoolMembershipReader
    {
        public function inSchool(string $userId, string $schoolId): SchoolMembershipData
        {
            expect(DB::transactionLevel())->toBe(0);

            return new SchoolMembershipData(false, false, ['admin'], []);
        }
    });
    $this->requestId = ($this->withinSchool)(function (): string {
        $site = Site::factory()->create(['school_id' => $this->school]);

        return EnrollmentRequest::factory()->create([
            'site_id' => $site->id, 'school_id' => $this->school, 'student_user_id' => $this->student,
            'status' => EnrollmentRequestStatus::Contacted, 'child_grade' => 6,
        ])->id;
    });
});

it('retries Files and School 503 responses with the approval-pinned operation IDs and emits one activation', function (bool $twoArguments): void {
    $this->travelTo(now()->setDate(2026, 12, 1)->startOfDay());
    $this->beforeApplicationDestroyed(admitCrmApproval());
    $calls = ['files' => [], 'school' => []];
    $validator = $this->catalog->validator();
    foreach (['files', 'school'] as $owner) {
        $response = function (RequestInterface $request) use (&$calls, $owner, $validator): Response {
            expect(DB::transactionLevel())->toBe(0);
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $calls[$owner][] = $body;
            if ($owner === 'files') {
                $schema = $this->catalog->operation('files.crm_vault.ensure_folder')->requestSchemaId;
                expect($validator->validate(json_decode((string) $request->getBody()), $schema))->toBe([])
                    ->and($body['payload']['drive_profile'])->toBe('crm-school-vault')
                    ->and($body['actor_credential'])->toBeNull();
            }
            if (count($calls[$owner]) === 1) {
                return new Response(503, [], json_encode([
                    'code' => 'unavailable', 'operation_id' => $body['operation_id'], 'correlation_id' => $body['correlation_id'],
                    'retryable' => true, 'outcome' => 'not_applied', 'details' => [],
                ], JSON_THROW_ON_ERROR));
            }
            $result = $owner === 'files'
                ? ['node_id' => $this->folder, 'drive_id' => $this->drive, 'folder_path' => '/leads/'.$this->requestId, 'created' => true]
                : ['enrollment_id' => $this->enrollment, 'school_id' => $this->school, 'student_id' => $this->student,
                    'education_form' => 'full_time', 'enrolled_at' => '2026-12-01', 'entry_basis' => 'initial', 'class_enrollment_id' => null];

            return new Response(200, [], json_encode([
                'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $result],
            ], JSON_THROW_ON_ERROR));
        };
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([$response, $response]))]);
        $wire = new WireClient($this->catalog, new OwnerEndpoint('public', $owner, 'http://localhost', str_repeat('x', 32), true), http: $http);
        if ($owner === 'files') {
            $this->app->instance(CrmVaultPort::class, new HttpCrmVaultClient(fn () => $wire, $this->tenant, fn () => null));
        } else {
            $this->app->instance(EnrollmentService::class, new HttpEnrollmentService($wire, $this->tenant));
        }
    }

    ($this->withinSchool)(function () use (&$calls, $twoArguments): void {
        $args = [$this->requestId, $this->student, 'full_time', '2026-12-01', $this->actor];
        $paidService = $twoArguments ? null : 'edufy.lesson:paid';
        if ($twoArguments) {
            app(ApproveRequest::class)->execute($this->requestId, $this->actor);
            expect($calls['files'])->toBeEmpty();
            $this->travel(1)->day();
            app(ActivateRequest::class)->resumePending();
        } else {
            expect(fn () => app(ApproveRequest::class)->execute($this->requestId, $this->actor, $paidService,
                $this->student, 'full_time', '2026-12-01'))->toThrow(CapabilityUnavailable::class);
        }
        $sagas = DB::table('shw_enrollment_order_sagas')->where('enrollment_request_id', $this->requestId);
        $saga = $sagas->sole();
        expect($saga->status)->toBe('approved')->and($saga->vault_folder_node_id)->toBeNull()
            ->and(EnrollmentRequest::query()->findOrFail($this->requestId)->status)->toBe(EnrollmentRequestStatus::Approved)
            ->and($calls['school'])->toBe([]);

        app(ActivateRequest::class)->resumePending();
        expect($sagas->value('vault_folder_node_id'))->toBe($this->folder);
        app(ActivateRequest::class)->resumePending();
        expect($sagas->value('status'))->toBe('activated');
        app(ActivateRequest::class)->execute(...$args);

        expect(array_column($calls['files'], 'operation_id'))->toBe(array_fill(0, 2, $saga->folder_operation_id))
            ->and(array_column($calls['school'], 'operation_id'))->toBe(array_fill(0, 2, $saga->activation_operation_id));

        $event = DB::table('carrier_outbox')->where('name', ActivateRequest::EVENT)->sole();
        $payload = json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR);
        expect($payload)->toMatchArray([
            'enrollment_request_id' => $this->requestId, 'enrollment_id' => $this->enrollment, 'vault_folder_node_id' => $this->folder,
            'order_operation_id' => $saga->order_operation_id, 'invoice_operation_id' => $saga->invoice_operation_id,
            'paid_service_ref' => $paidService,
        ]);
        $id = 'https://contracts.edufy.internal/public/events/'.ActivateRequest::EVENT.'/v1.schema.json';
        $example = json_decode(file_get_contents($this->catalog->contractsDir.'/public/events/'.ActivateRequest::EVENT.'/v1.schema.json'), true)['examples'][0];
        $example['scope']['id'] = $this->school;
        $example['payload'] = $payload;
        expect($this->catalog->validator()->validate($example, $id))->toBe([])
            ->and(app(EventRegistry::class)->definition(ActivateRequest::EVENT, 1)['subscribers'])
            ->toBe(['school.crm_document_bridge', 'commerce.crm_enrollment_orders']);
    });
})->with(['two-argument approval' => [true], 'activation supplied at approval' => [false]]);

it('keeps an unlinked request in review when approval lacks an explicit student', function (): void {
    $this->beforeApplicationDestroyed(admitCrmApproval());
    ($this->withinSchool)(function (): void {
        $request = EnrollmentRequest::factory()->create([
            'site_id' => EnrollmentRequest::query()->findOrFail($this->requestId)->site_id, 'school_id' => $this->school,
            'status' => EnrollmentRequestStatus::Contacted, 'child_grade' => 6, 'student_user_id' => null,
        ]);
        expect(fn () => app(ApproveRequest::class)->execute($request->id, $this->actor))
            ->toThrow(InvalidArgumentException::class, 'Approval requires a linked student or explicit activation input.');
        expect($request->refresh()->status)->toBe(EnrollmentRequestStatus::Contacted)
            ->and(DB::table('shw_enrollment_order_sagas')->where('enrollment_request_id', $request->id)->exists())->toBeFalse();
    });
});

it('rejects approval in a caller transaction before resolving the School membership port', function (): void {
    $this->app->bind(SchoolMembershipReader::class, static fn () => throw new RuntimeException('Unexpected membership lookup'));
    ($this->withinSchool)(function (): void {
        expect(fn () => DB::transaction(fn () => app(ApproveRequest::class)->execute($this->requestId, $this->actor)))
            ->toThrow(LogicException::class, 'Approval requires no enclosing transaction.');
        expect(DB::table('shw_enrollment_order_sagas')->count())->toBe(0);
    });
});

it('preserves both approval admissions before resolving membership', function (string $denied): void {
    $this->beforeApplicationDestroyed(admitCrmApproval($denied));
    $this->app->bind(SchoolMembershipReader::class, static fn () => throw new RuntimeException('Unexpected membership lookup'));
    ($this->withinSchool)(function () use ($denied): void {
        try {
            app(ApproveRequest::class)->execute($this->requestId, $this->actor);
            $this->fail('Approval passed an unavailable capability.');
        } catch (CapabilityUnavailable $failure) {
            expect($failure->operation)->toBe('public.showcase.'.$denied);
        }
        expect(DB::table('shw_enrollment_order_sagas')->count())->toBe(0);
    });
})->with(['state_machine_execution', 'enrollment_authorization']);

it('S13 rejects a transaction in both the CRM adapter and Wire before transport', function (): void {
    $http = new Client(['handler' => HandlerStack::create(new MockHandler)]);
    $wire = new WireClient($this->catalog, new OwnerEndpoint('public', 'files', 'http://localhost', str_repeat('x', 32), true), http: $http);
    $adapter = new HttpCrmVaultClient(fn () => $wire, $this->tenant, fn () => null);
    ($this->withinSchool)(function () use ($adapter, $wire): void {
        $operation = (string) Str::uuid7();
        expect(fn () => DB::transaction(fn () => $adapter->ensureLeadFolder($this->school, $this->requestId, $operation, $this->actor)))
            ->toThrow(LogicException::class, 'requires no enclosing transaction');
        $reply = DB::transaction(fn () => $wire->call('files.crm_vault.ensure_folder', [
            'drive_profile' => 'crm-school-vault', 'owner_ref' => 'school_crm:'.$this->school,
            'folder_path' => '/leads/'.$this->requestId, 'properties' => ['school_id' => $this->school],
        ], new CallContext($operation, CallContext::uuid(), [
            'type' => 'school', 'owner' => 'files', 'id' => $this->school, 'purpose' => 'crm_vault.ensure_folder',
        ])));
        expect($reply->details)->toBe([['reason' => 'wire.in_transaction']]);
    });
});

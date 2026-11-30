<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Contracts\Segments\ActorSegment;
use Billing\Contracts\Segments\ActorSegmentRequest;
use Billing\Contracts\Segments\ActorSegmentResolver;
use Billing\Contracts\Segments\InsufficientSegmentEvidenceException;
use Billing\Contracts\Segments\InsufficientTutorProofException;
use Billing\Contracts\Segments\ServiceContext;
use Billing\Contracts\Segments\VerifiedAuthorPort;
use Billing\Infrastructure\Segments\EdufyActorSegmentResolver;
use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

final class ActorSegmentResolverTest extends TestCase
{
    // The wire guard must see real transaction levels, including zero on the positive paths.
    use DatabaseMigrations;

    private const ACTOR = '01920000-0000-7000-8000-000000000001';
    private const SCHOOL = '01920000-0000-7000-8000-000000000002';
    private const MINISTRY = '01920000-0000-7000-8000-000000000003';
    private const CHILD = '01920000-0000-7000-8000-000000000004';
    private const REGION = '01920000-0000-7000-8000-000000000005';
    private const NETWORK = '01920000-0000-7000-8000-000000000006';

    private array $answers = [];
    private array $calls = [];
    private ?string $unavailable = null;
    private bool $author = true;
    private ActorSegmentResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $catalog = new ContractCatalog(getenv('EDUFY_WIRE_CONTRACTS') ?: dirname(__DIR__, 5).'/contracts');
        foreach (['identity', 'school', 'government'] as $owner) {
            foreach ($catalog->operations($owner) as $operation) {
                $this->answers[$operation->id] = json_decode(json_encode($operation->examples['response']), true)['data']['result'] ?? null;
            }
        }
        $this->answers['identity.principal.resolve']['accounts'][0]['age'] = ['years' => 30, 'band' => 'adult', 'minor' => false];
        $this->answers['identity.guardianship.read']['links'] = [['student_id' => self::CHILD, 'parent_id' => self::ACTOR]];
        $this->answers['school.billing_profile.read'] = [
            'school_id' => self::SCHOOL, 'is_active' => true, 'billing_classification_status' => 'classified',
            'billing_profile_revision' => 1, 'billing_profile_classified_at' => '2026-11-30T00:00:00Z',
            'ownership_kind' => 'public_federal', 'billing_mode' => 'ministry_delegated',
            'ministry_id' => self::MINISTRY, 'region_id' => self::REGION, 'network_id' => self::NETWORK,
        ];
        $this->answers['school.actor_context.resolve'] = [
            'actor_id' => self::ACTOR, 'roles' => [], 'decision_version' => '1', 'memberships' => [[
                'school_id' => self::SCHOOL, 'staff' => true, 'staff_verified' => true, 'parent' => false,
                'student' => false, 'positions' => ['teacher'], 'teaching_class_ids' => [], 'homeroom_class_ids' => [],
            ]],
        ];
        $this->answers['school.structure.read']['school']['id'] = self::SCHOOL;
        $this->answers['school.structure.read']['school']['region_id'] = self::REGION;
        $this->answers['government.jurisdictions.read']['authority_id'] = self::MINISTRY;

        $port = $this->createStub(VerifiedAuthorPort::class);
        $port->method('isVerifiedAuthorForUser')->willReturnCallback(fn (string $id): bool => $id === self::ACTOR && $this->author);
        $this->app->instance(VerifiedAuthorPort::class, $port);
        $this->app->when(EdufyActorSegmentResolver::class)->needs(Closure::class)->give(
            fn () => fn (string $owner): WireClient => $this->client($catalog, $owner),
        );
        $this->resolver = $this->app->make(ActorSegmentResolver::class);
    }

    private function client(ContractCatalog $catalog, string $owner): WireClient
    {
        $http = new Client(['handler' => function (RequestInterface $request) use ($owner, $catalog) {
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $operation = $owner.'.'.$body['scope']['purpose'];
            self::assertSame($catalog->operation($operation)->path, $request->getUri()->getPath());
            self::assertSame($owner, $body['scope']['owner']);
            self::assertSame($owner === 'identity' ? null : self::SCHOOL, $body['scope']['id']);
            $this->calls[] = $operation;
            if ($owner === $this->unavailable) {
                return Create::promiseFor(new Response(503));
            }

            return Create::promiseFor(new Response(200, [], json_encode([
                'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null,
                'data' => ['result' => $this->answers[$operation]],
            ], JSON_THROW_ON_ERROR)));
        }]);

        return new WireClient($catalog, new OwnerEndpoint('commerce', $owner, 'http://owner.test', str_repeat('x', 32), true), http: $http);
    }

    private function tutorEntity(string $status): void
    {
        DB::table('bil_legal_entities')->insert([
            'id' => self::CHILD, 'owner_type' => 'tutor', 'owner_id' => self::ACTOR, 'entity_kind' => 'self_employed_npd',
            'legal_name' => 'Tutor', 'inn' => '500100732259', 'tax_regime' => 'npd', 'status' => $status,
            'verified_at' => $status === 'verified' ? now() : null, 'verified_by' => $status === 'verified' ? self::MINISTRY : null,
        ]);
    }

    public function test_same_actor_uses_three_separate_budgets(): void
    {
        $this->tutorEntity('verified');
        foreach ([
            [ServiceContext::SchoolLesson, ActorSegment::SchoolTutor, 'school', self::SCHOOL, 'acct:ministry:'.self::MINISTRY],
            [ServiceContext::TutorWorkspace, ActorSegment::PrivateTutor, 'person', self::ACTOR, 'acct:tutor:'.self::ACTOR],
            [ServiceContext::HomeHomework, ActorSegment::Parent, 'person', self::ACTOR, 'acct:parent:'.self::ACTOR],
        ] as [$context, $segment, $scope, $id, $payer]) {
            $result = $this->resolver->resolve(new ActorSegmentRequest(self::ACTOR, $context, self::SCHOOL, self::CHILD));
            self::assertSame([$segment, $scope, $id, $payer], [$result->segment, $result->tenantKey->type, $result->tenantKey->id, $result->payerRef]);
            self::assertSame($context->value, $result->hierarchyRefs['serviceContext']);
        }
    }

    public static function incompleteProof(): iterable
    {
        yield 'author only' => [true, null, false];
        yield 'legal entity only' => [false, 'verified', false];
        yield 'draft entity' => [true, 'draft', false];
        yield 'suspended entity' => [true, 'suspended', false];
        yield 'minor' => [true, 'verified', true];
    }

    #[DataProvider('incompleteProof')]
    public function test_tutor_denied_for_incomplete_proof(bool $author, ?string $status, bool $minor): void
    {
        $this->author = $author;
        if ($status !== null) {
            $this->tutorEntity($status);
        }
        $this->answers['identity.principal.resolve']['accounts'][0]['age']['minor'] = $minor;
        $this->expectException(InsufficientTutorProofException::class);
        $this->resolver->resolve(new ActorSegmentRequest(self::ACTOR, ServiceContext::TutorWorkspace, self::SCHOOL));
    }

    public static function schoolProfiles(): iterable
    {
        yield ['public_regional', 'ministry_delegated', ActorSegment::PublicSchool];
        yield ['public_federal', 'delegated_plus_topup', ActorSegment::PublicSchool];
        yield ['public_municipal', 'self_pay', null];
        yield ['autonomous', 'ministry_delegated', ActorSegment::PublicSchool];
        yield ['autonomous', 'delegated_plus_topup', ActorSegment::PublicSchool];
        yield ['autonomous', 'self_pay', ActorSegment::PublicSchool];
        yield ['private', 'self_pay', ActorSegment::PrivateSchool];
        yield ['private', 'ministry_delegated', null];
    }

    #[DataProvider('schoolProfiles')]
    public function test_portal_school_payers(string $ownership, string $mode, ?ActorSegment $segment): void
    {
        $profile = &$this->answers['school.billing_profile.read'];
        $profile['ownership_kind'] = $ownership;
        $profile['billing_mode'] = $mode;
        if ($segment === null) {
            $this->expectException(InsufficientSegmentEvidenceException::class);
        }
        $result = $this->resolver->resolve(new ActorSegmentRequest(self::ACTOR, ServiceContext::PortalCommerce, self::SCHOOL));
        self::assertSame($segment, $result->segment);
        self::assertSame($mode === 'self_pay' ? 'acct:school:'.self::SCHOOL : 'acct:ministry:'.self::MINISTRY, $result->payerRef);
    }

    public function test_pending_classification_denies_lessons(): void
    {
        $this->answers['school.billing_profile.read']['billing_classification_status'] = 'pending_classification';
        $this->expectException(InsufficientSegmentEvidenceException::class);
        $this->resolver->resolve(new ActorSegmentRequest(self::ACTOR, ServiceContext::SchoolLesson, self::SCHOOL));
    }

    public function test_student_enrollment_and_guardian_select_distinct_payers(): void
    {
        $membership = &$this->answers['school.actor_context.resolve']['memberships'][0];
        $membership['staff'] = false;
        $membership['student'] = true;
        $this->answers['school.enrollment.verify']['students'][0]['enrolled'] = true;
        $lesson = $this->resolver->resolve(new ActorSegmentRequest(self::ACTOR, ServiceContext::SchoolLesson, self::SCHOOL));
        self::assertSame(ActorSegment::Student, $lesson->segment);
        self::assertSame('acct:ministry:'.self::MINISTRY, $lesson->payerRef);
        $this->answers['identity.guardianship.read']['links'] = [['student_id' => self::ACTOR, 'parent_id' => self::CHILD]];
        $home = $this->resolver->resolve(new ActorSegmentRequest(self::ACTOR, ServiceContext::HomeHomework));
        self::assertSame(ActorSegment::Student, $home->segment);
        self::assertSame('person', $home->tenantKey->type);
        self::assertSame('acct:parent:'.self::CHILD, $home->payerRef);
    }

    public function test_jurisdiction_and_grant_bind_hierarchy_to_ministry(): void
    {
        config(['commerce.wire.billing_profile_grants' => [self::ACTOR => [[
            'scope' => 'ministry', 'id' => self::MINISTRY, 'role' => 'ministry_finance_officer',
        ]]]]);
        foreach ([[null, null, ActorSegment::Ministry], [self::REGION, null, ActorSegment::Region], [null, self::NETWORK, ActorSegment::SchoolNetwork]] as [$region, $network, $segment]) {
            $request = new ActorSegmentRequest(self::ACTOR, ServiceContext::PortalCommerce, self::SCHOOL,
                ministryId: self::MINISTRY, regionId: $region, networkId: $network);
            $result = $this->resolver->resolve($request);
            self::assertSame($segment, $result->segment);
            self::assertSame(self::MINISTRY, $result->tenantKey->id);
            self::assertSame($result->subjectRef->toBilliumAccountRef(), $result->payerRef);
        }
        $this->answers['government.jurisdictions.read']['authority_id'] = self::CHILD;
        $this->expectException(InsufficientSegmentEvidenceException::class);
        $this->resolver->resolve($request);
    }

    public function test_platform_overview_requires_a_current_global_grant(): void
    {
        $request = new ActorSegmentRequest(self::ACTOR, ServiceContext::PlatformAdmin, self::SCHOOL, regionId: self::REGION);
        $this->answers['identity.global_grants.evaluate']['allowed'] = true;
        $result = $this->resolver->resolve($request);
        self::assertSame(ActorSegment::Region, $result->segment);
        self::assertTrue($result->tenantKey->isPlatform());
        self::assertSame(self::REGION, $result->hierarchyRefs['regionId']);
        config(['files.vaulter.edufy_platform_tenant_uuid' => self::NETWORK]);
        $seller = $this->resolver->resolve(new ActorSegmentRequest(self::ACTOR, ServiceContext::PlatformAdmin));
        self::assertSame(ActorSegment::PlatformSeller, $seller->segment);
        self::assertSame('acct:platform_seller:'.self::NETWORK, $seller->payerRef);

        $this->answers['identity.global_grants.evaluate']['allowed'] = false;
        $this->expectException(InsufficientSegmentEvidenceException::class);
        $this->resolver->resolve($request);
    }

    public function test_minor_without_guardian_has_no_home_payer(): void
    {
        $this->answers['identity.guardianship.read']['links'] = [];
        $this->answers['identity.principal.resolve']['accounts'][0]['age'] = ['years' => 12, 'band' => 'child', 'minor' => true];
        $this->expectException(InsufficientSegmentEvidenceException::class);
        $this->resolver->resolve(new ActorSegmentRequest(self::ACTOR, ServiceContext::HomeHomework, self::SCHOOL));
    }

    public static function owners(): iterable
    {
        yield ['identity'];
        yield ['school'];
        yield ['government'];
    }

    #[DataProvider('owners')]
    public function test_required_owner_unavailable_denies_resolution(string $owner): void
    {
        $this->unavailable = $owner;
        try {
            $this->resolver->resolve(new ActorSegmentRequest(self::ACTOR, ServiceContext::SchoolLesson, self::SCHOOL));
            self::fail('Owner outage admitted a school payer');
        } catch (CapabilityUnavailable $error) {
            self::assertSame($owner, $error->owner);
        }
    }

    public function test_open_transaction_sends_zero_http_requests(): void
    {
        try {
            DB::transaction(fn () => $this->resolver->resolve(new ActorSegmentRequest(self::ACTOR, ServiceContext::SchoolLesson, self::SCHOOL)));
            self::fail('Resolution under a SQL lock succeeded');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('wire.in_transaction', $error->reason);
            self::assertSame([], $this->calls);
        }
    }
}

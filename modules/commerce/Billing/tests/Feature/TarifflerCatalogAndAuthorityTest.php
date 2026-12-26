<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Contracts\Segments\VerifiedAuthorPort;
use Billing\Database\Seeders\TarifflerCatalogSeeder;
use Billing\Infrastructure\Tariffler\AuthorityRevocationConsumer;
use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use Billing\Infrastructure\Tariffler\EdufyCoverageEvidence;
use Billing\Infrastructure\Tariffler\TutorSecondsMeterDefinition;
use Billing\Tests\Support\CommercePgFixture;
use ControLlm\TarifflerBridge\Laravel\ControLlmTarifflerBridgeServiceProvider;
use ControLlm\TarifflerBridge\Meters\AiCreditsMeterDefinition;
use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Outbox\Relay;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Plugins\Contracts\Contributions\Extensions;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\RequestInterface;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Sponsorship\SponsorshipServiceProvider;

final class TarifflerCatalogAndAuthorityTest extends ServiceTestCase
{
    public function test_real_providers_keep_migrations_host_managed_and_register_the_meters_once(): void
    {
        foreach ([TarifflerServiceProvider::class, SponsorshipServiceProvider::class, QuotasServiceProvider::class,
            ControLlmTarifflerBridgeServiceProvider::class] as $provider) {
            self::assertNotEmpty($this->app->getProviders($provider));
        }
        self::assertFalse(config('packman.schema.auto_load_migrations'));
        foreach (app('migrator')->paths() as $path) {
            self::assertDoesNotMatchRegularExpression('~/(?:vendor/axiomasoft/|\.private/)tariffler~i', $path);
        }

        $plugins = app(Extensions::class);
        $ai = $plugins->handler(MeterDefinition::class, 'ai.credits');
        $tutor = $plugins->handler(MeterDefinition::class, 'tutor.seconds@v1');
        self::assertInstanceOf(AiCreditsMeterDefinition::class, $ai);
        self::assertSame('controllm.ai_credits', $ai->id());
        self::assertSame('1', $ai->version());
        self::assertInstanceOf(TutorSecondsMeterDefinition::class, $tutor);
        self::assertSame('v1', $tutor->version());
        self::assertSame('second', $tutor->describe()['unit']);
        self::assertIsCallable(app(EventRegistry::class)->subscriber(AuthorityRevocationConsumer::KEY));
    }

    public function test_catalog_replays_and_grant_ledger_accepts_the_default_postgres_uuid(): void
    {
        $fixture = new TarifflerP61Fixture;
        $fixture->install();
        $space = config('tariffler.space_id');
        self::assertSame(TarifflerCatalogSeeder::SPACE, $space);
        self::assertSame('edufy_prod', DB::table('trf_spaces')->where('id', $space)->value('space_key'));
        $epoch = DB::table('trf_spaces')->where('id', $space)->value('policy_epoch');
        app()->call([new TarifflerCatalogSeeder, 'run']);
        self::assertSame($epoch, DB::table('trf_spaces')->where('id', $space)->value('policy_epoch'));
        self::assertEqualsCanonicalizing([
            'platform.journal', 'platform.school_portal', 'platform.school_crm', 'community.messenger', 'community.social',
            'vaulter.ai.documents', 'vaulter.ai.sheets', 'vaulter.collab.realtime', 'vaulter.editor_pro.review', 'vaulter.sheets.realtime',
            'tutoring.school_homework_assist', 'tutoring.private_tutor_access', 'tutoring.live_sessions',
            'seats.schools', 'seats.teachers', 'seats.students', 'seats.children', 'storage.vault_bytes', 'ai.credits',
        ], DB::table('trf_features')->where('space_id', $space)->pluck('feature_key')->all());
        self::assertEqualsCanonicalizing(['b2g_ministry', 'b2b_public_school', 'b2b_private_school', 'b2c_parent', 'b2c_tutor'],
            DB::table('trf_plans')->where('space_id', $space)->pluck('family_key')->all());
        $pool = $fixture->grant(new Ref('edufy', 'tutor', $fixture->actor), 'tutor.seconds', '3600');
        self::assertSame('3600', app(GrantLedger::class)->remaining($space, $pool, new DateTimeImmutable)['available']);
    }

    public function test_school_role_and_classification_are_verified_against_the_owner_wire_shapes(): void
    {
        $fixture = new TarifflerP61Fixture;
        $fixture->install();
        $query = $fixture->query('school_lesson', 'student', $fixture->student);
        $authority = app(EdufyAuthorityVerifier::class);
        $allow = $authority->verify($query, DecideAccess::ACTION);
        self::assertCount(5, $allow->evidences);
        self::assertNull(app(AuthorityHeads::class)->check(DB::connection(), $query->space->externalId,
            $allow->evidences, DecideAccess::ACTION, new DateTimeImmutable));
        $actor = $fixture->calls['/internal/v1/actor-context/resolve'];
        self::assertSame($fixture->school, $actor['payload']['school_id']);
        self::assertSame(['app.ai.lesson.use'], $actor['payload']['permissions']);
        self::assertSame(['type' => 'school', 'owner' => 'government', 'id' => $fixture->school, 'purpose' => 'jurisdictions.read'],
            $fixture->calls['/internal/v1/jurisdictions/read']['scope']);

        $fixture->role = null;
        self::assertSame(EvidenceOutcome::Deny, $authority->verify($query, DecideAccess::ACTION)->evidences[0]->outcome);
        $fixture->role = 'school_teacher';
        $fixture->classified = false;
        self::assertSame(EvidenceOutcome::Deny, $authority->verify($query, DecideAccess::ACTION)->evidences[0]->outcome);
        $withoutSchool = new AccessQuery($query->space, $query->actor, $query->beneficiary, $query->featureKey, $query->serviceContext);
        self::assertSame(EvidenceOutcome::Deny, $authority->verify($withoutSchool, DecideAccess::ACTION)->evidences[0]->outcome);
    }

    public function test_revocations_are_monotone_and_stopped_relay_fails_closed_at_spend_time(): void
    {
        $fixture = new TarifflerP61Fixture;
        $fixture->install();
        $receiver = app(EventRegistry::class)->subscriber(AuthorityRevocationConsumer::KEY);
        self::assertSame(0, app(Relay::class)->consumeLocal(AuthorityRevocationConsumer::KEY));
        foreach (AuthorityRevocationConsumer::EVENTS as $name => $kind) {
            $case = new TarifflerP61Fixture;
            $case->bindOwners();
            $query = $case->query($kind === 'guardianship' ? 'home_homework' : 'school_lesson', 'student', $case->student);
            $payload = match ($kind) {
                'jurisdiction' => ['school_id' => $case->school, 'revision' => 5, 'ministry_id' => $case->ministry],
                'billing_profile' => ['school_id' => $case->school, 'billing_profile_revision' => 5],
                'enrollment' => ['student_id' => $case->student, 'enrollment_id' => (string) Str::uuid7(),
                    'left_at' => (new DateTimeImmutable)->format('Y-m-d'), 'exit_basis' => 'transfer'],
                'guardianship' => ['parent_id' => $case->actor, 'student_id' => $case->student, 'link_revision' => 5],
            };
            $proof = app(EdufyAuthorityVerifier::class)->verify($query, 'authorize_dispatch');
            self::assertNull(app(AuthorityHeads::class)->check(DB::connection(), $query->space->externalId,
                $proof->evidences, 'authorize_dispatch', new DateTimeImmutable));
            $event = $case->event($name, $payload);
            self::assertSame('applied', $receiver($event));
            self::assertSame('duplicate', $receiver($event));
            if ($kind === 'jurisdiction') {
                $payload['revision'] = 4;
                self::assertSame('stale', $receiver($case->event($name, $payload)));
            }
            if ($kind === 'enrollment') {
                $case->enrolled = false;
            }
            self::assertSame('authority_revoked', $case->reserve($query)->reason);
            foreach (['authorize_dispatch', 'settle_usage'] as $action) {
                $proof = app(EdufyAuthorityVerifier::class)->verify($query, $action);
                self::assertSame(DecisionReason::AuthorityRevoked, app(AuthorityHeads::class)->check(
                    DB::connection(), $query->space->externalId, $proof->evidences, $action, new DateTimeImmutable,
                ));
            }
            if ($kind === 'enrollment') {
                $case->enrolled = true;
                $restoredAt = $event->occurredAt->modify('+1 second')->setMicrosecond(100_000);
                $this->travelTo($restoredAt);
                $proof = app(EdufyAuthorityVerifier::class)->verify($query, 'authorize_dispatch');
                self::assertNull(app(AuthorityHeads::class)->check(DB::connection(), $query->space->externalId,
                    $proof->evidences, 'authorize_dispatch', new DateTimeImmutable));
                self::assertSame('stale', $receiver($case->event($name, $payload, $event->occurredAt)));
                self::assertNull(app(AuthorityHeads::class)->check(DB::connection(), $query->space->externalId,
                    $proof->evidences, 'authorize_dispatch', new DateTimeImmutable));

                // A second closure at .900 arrives with the carrier's whole-second occurred_at.
                $this->travelTo($restoredAt->setMicrosecond(900_000));
                $payload['enrollment_id'] = (string) Str::uuid7();
                $close = $case->event($name, $payload, $restoredAt->setMicrosecond(0));
                self::assertSame('applied', $receiver($close));
                self::assertSame('duplicate', $receiver($close));
                self::assertSame(DecisionReason::AuthorityRevoked, app(AuthorityHeads::class)->check(
                    DB::connection(), $query->space->externalId, $proof->evidences, 'authorize_dispatch', new DateTimeImmutable,
                ));
                $proof = app(EdufyAuthorityVerifier::class)->verify($query, 'authorize_dispatch');
                self::assertSame(DecisionReason::AuthorityRevoked, app(AuthorityHeads::class)->check(
                    DB::connection(), $query->space->externalId, $proof->evidences, 'authorize_dispatch', new DateTimeImmutable,
                ));
                $this->travelBack();
            }
        }

        $isolated = new TarifflerP61Fixture;
        $isolated->bindOwners();
        $query = $isolated->query('school_lesson', 'student', $isolated->student);
        $heartbeat = DB::table('trf_feed_cursors')->where('space_id', $query->space->externalId)
            ->where('feed_key', AuthorityRevocationConsumer::KEY);
        self::assertSame(1, $heartbeat->update(['observed_at' => (new DateTimeImmutable('-61 seconds'))->format('Y-m-d H:i:s.uP')]));
        self::assertTrue(array_all(app(EdufyAuthorityVerifier::class)->verify($query, DecideAccess::ACTION)->evidences,
            static fn ($evidence): bool => $evidence->outcome === EvidenceOutcome::Allow));
        self::assertSame('authority_revoked', $isolated->reserve($query)->reason);
        $proof = app(EdufyAuthorityVerifier::class)->verify($query, 'authorize_dispatch');
        self::assertSame(DecisionReason::AuthorityRevoked, app(AuthorityHeads::class)->check(
            DB::connection(), $query->space->externalId, $proof->evidences, 'authorize_dispatch', new DateTimeImmutable,
        ));
        self::assertSame(0, app(Relay::class)->consumeLocal(AuthorityRevocationConsumer::KEY));
        $proof = app(EdufyAuthorityVerifier::class)->verify($query, 'authorize_dispatch');
        self::assertNull(app(AuthorityHeads::class)->check(DB::connection(), $query->space->externalId,
            $proof->evidences, 'authorize_dispatch', new DateTimeImmutable));
    }

    public function test_tutor_principal_requires_an_active_verified_adult_and_ministry_explanation_hides_student_refs(): void
    {
        $fixture = new TarifflerP61Fixture;
        $fixture->install();
        $authority = app(EdufyAuthorityVerifier::class);
        $tutor = $fixture->query('tutor_workspace', 'tutor', $fixture->actor);
        self::assertSame(EvidenceOutcome::Allow, $authority->verify($tutor, DecideAccess::ACTION)->evidences[0]->outcome);
        $fixture->tutorVerified = false;
        self::assertSame(EvidenceOutcome::Deny, $authority->verify($tutor, DecideAccess::ACTION)->evidences[0]->outcome);
        $fixture->active = false;
        self::assertSame(EvidenceOutcome::Deny, $authority->verify($tutor, DecideAccess::ACTION)->evidences[0]->outcome);
        $fixture->active = true;

        $query = $fixture->query('school_lesson', 'student', $fixture->student);
        config(['commerce.wire.billing_profile_grants.'.$fixture->actor => [[
            'scope' => 'ministry', 'id' => $fixture->ministry, 'role' => 'ministry_official',
        ]]]);
        $space = $query->space->externalId;
        $plan = DB::table('trf_plans')->where(['space_id' => $space, 'plan_key' => 'b2b_public_school'])->value('id');
        $version = DB::table('trf_plan_versions')->where(['space_id' => $space, 'plan_id' => $plan, 'version' => 1])->value('id');
        $from = new DateTimeImmutable('-1 minute');
        $evidence = new Ref('edufy', 'test', 'explain');
        $input = AssignPlan::input($version, $query->beneficiary, $from, null, $evidence, 'school_lesson');
        $proof = $fixture->proof(AssignPlan::ACTION, (string) Str::uuid7(), 0, $input);
        self::assertNull(app(AssignPlan::class)->assign($space, $proof->resource, $version, $query->beneficiary, $from, null, 0,
            $proof->operationKey, $proof, $evidence, 'school_lesson')->rejection);
        $view = $authority->explainForMinistry($query, $query->actor, new Ref('edufy', 'ministry', $fixture->ministry));
        self::assertSame(DecisionOutcome::Allow, $view->outcome);
        self::assertSame([], $view->verifiedEvidences);
        self::assertNull($view->scopeRef);
        self::assertStringNotContainsString($fixture->student, json_encode($view, JSON_THROW_ON_ERROR));
    }
}

/** A real owner app with schema-valid foreign HTTP responses and run-owned PostgreSQL. */
final class TarifflerP61Fixture
{
    public readonly string $actor;

    public readonly string $school;

    public readonly string $student;

    public readonly string $ministry;

    public array $calls = [];

    public ?string $role = 'school_teacher';

    public bool $classified = true;

    public bool $delegated = true;

    public bool $active = true;

    public ?string $credentialSchool = null;

    public bool $enrolled = true;

    public bool $tutorVerified = true;

    public int $revision = 2;

    public function __construct()
    {
        $this->actor = (string) Str::uuid7();
        $this->school = (string) Str::uuid7();
        $this->student = (string) Str::uuid7();
        $this->ministry = (string) Str::uuid7();
    }

    public function install(bool $schoolSpace = false): void
    {
        CommercePgFixture::install();
        DB::setDefaultConnection('commerce');
        $seeder = new TarifflerCatalogSeeder;
        if ($schoolSpace) {
            $space = (string) Str::uuid7();
            config(['tariffler.space_id' => $space]);
            $seeder = new TarifflerCatalogSeeder($space, new Ref('edufy', 'school', $this->school));
        }
        app()->call([$seeder, 'run']);
        $this->bindOwners();
    }

    public function bindOwners(): void
    {
        $tutors = new class($this) implements VerifiedAuthorPort
        {
            public function __construct(private TarifflerP61Fixture $fixture) {}

            public function isVerifiedAuthorForUser(string $userId): bool
            {
                return $userId === $this->fixture->actor && $this->fixture->tutorVerified;
            }
        };
        $verifier = new EdufyAuthorityVerifier($this->ownerClient(...), $tutors, app(EdufyCoverageEvidence::class));
        app()->instance(EdufyAuthorityVerifier::class, $verifier);
        app()->instance(AuthorityVerifier::class, $verifier);
        // ReserveUsage retains the verifier from its first resolution in this worker.
        app()->forgetInstance(ReserveUsage::class);
    }

    public function query(string $context, string $type, string $subject): AccessQuery
    {
        return new AccessQuery(new Ref('edufy', 'space', config('tariffler.space_id')),
            new Ref('edufy', 'user', $this->actor), new Ref('edufy', $type, $subject), 'ai.credits', $context,
            seller: $context === 'school_lesson' && $type === 'student' ? new Ref('edufy', 'school', $this->school) : null);
    }

    public function event(string $name, array $payload, ?DateTimeImmutable $occurredAt = null): EventEnvelopeData
    {
        return new EventEnvelopeData((string) Str::uuid7(), $name, 1, $occurredAt ?? new DateTimeImmutable,
            str_starts_with($name, 'identity.') ? null : $this->school, ['type' => 'system', 'id' => null], $payload);
    }

    public function reserve(AccessQuery $query): ReservationReceipt
    {
        $meter = DB::table('trf_meters')->where(['space_id' => $query->space->externalId, 'meter_key' => 'ai.credits'])->value('id');
        $id = CommandIdentity::fromPayload($query->space, new Ref('edufy', 'service', 'ai'), ReserveUsage::ACTION,
            (string) Str::uuid7(), ReserveUsage::input($query, $meter, '100'));

        return app(EdufyAuthorityVerifier::class)->forCommand($id, fn () => app(ReserveUsage::class)->reserve($id, $query, $meter, '100'));
    }

    public function proof(string $action, string $resource, int $revision, array $input): AdminProof
    {
        $space = config('tariffler.space_id');
        $actor = new Ref('edufy', 'user', $this->actor);
        $source = new Ref('edufy', 'service', 'test');
        $key = (string) Str::uuid7();

        return new AdminProof($actor, $source, $space, $action, $resource, $key,
            AdminProof::digest($actor, $source, $space, $action, $resource, $key, $revision, $input), new DateTimeImmutable('+60 seconds'));
    }

    public function grant(Ref $beneficiary, string $meterKey, string $amount): string
    {
        $funding = app(ConfigureFunding::class);
        $space = config('tariffler.space_id');
        $calendar = new FundingCalendar(new Ref('edufy', 'calendar', 'monthly'), '1', 'Europe/Moscow');
        $meter = DB::table('trf_meters')->where(['space_id' => $space, 'meter_key' => $meterKey])->value('id');
        $args = [$beneficiary, $meter, PoolMode::FiniteGrants, $calendar];
        $proof = $this->proof(ConfigureFunding::REGISTER_POOL, (string) Str::uuid7(), 0, ConfigureFunding::poolInput(...$args));
        $pool = $funding->registerPool($proof, ...$args);
        Assert::assertSame(CommandResultCode::Succeeded, $pool->resultCode);
        $args = [(string) Str::uuid7(), $beneficiary, '1', $amount, new DateTimeImmutable('-1 minute'), null, $proof->actor];
        $proof = $this->proof(GrantLedger::ISSUE_GRANT, $pool->resultRef, 0, GrantLedger::issueInput(...$args));
        $grant = app(GrantLedger::class)->issueGrant($proof, ...$args);
        Assert::assertSame(CommandResultCode::Succeeded, $grant->resultCode);

        return $pool->resultRef;
    }

    private function ownerClient(string $owner): WireClient
    {
        $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
        $client = new Client(['handler' => function (RequestInterface $request) {
            Assert::assertSame(0, DB::transactionLevel());
            $call = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $path = $request->getUri()->getPath();
            $this->calls[$path] = $call;
            $id = $this->actor;
            $school = $this->school;
            $result = match ($path) {
                '/internal/v1/principals/validate' => ['account_id' => $id, 'session_revision' => 1, 'principal_revision' => 1,
                    'expires_at' => (new DateTimeImmutable('+10 minutes'))->format(DATE_ATOM)] + ($this->credentialSchool === null ? [] : [
                        'credential_type' => 'school_source', 'school_id' => $this->credentialSchool, 'operation' => null,
                    ]),
                '/internal/v1/global-grants/evaluate' => ['allowed' => $this->active, 'basis' => $this->active ? 'platform_admin' : null,
                    'decision_version' => '1'],
                '/internal/v1/principal/resolve' => ['accounts' => [[
                    'account_id' => $id, 'exists' => true, 'canonical_id' => $id, 'history_ids' => [],
                    'status' => $this->active ? 'active' : 'suspended', 'writable' => $this->active,
                    'platform_administrator' => true, 'notifiable' => true, 'age' => ['years' => 27, 'minor' => false, 'band' => 'adult'],
                ]]],
                '/internal/v1/guardianship/read' => ['links' => [['parent_id' => $id, 'student_id' => $this->student]]],
                '/internal/v1/actor-context/resolve' => ['actor_id' => $id, 'memberships' => [[
                    'school_id' => $school, 'student' => false, 'parent' => false, 'staff' => true, 'staff_verified' => true,
                    'positions' => [], 'homeroom_class_ids' => [], 'teaching_class_ids' => [],
                ]], 'roles' => [['permission' => 'app.ai.lesson.use', 'role' => $this->role]], 'decision_version' => 'v1:'.str_repeat('a', 64)],
                '/internal/v1/enrollment/verify' => ['students' => [['student_id' => $this->student, 'enrolled' => $this->enrolled, 'class_ids' => []]]],
                '/internal/v1/billing-profile/read' => ['school_id' => $school,
                    'billing_classification_status' => $this->classified ? 'classified' : 'pending_classification',
                    'ownership_kind' => $this->delegated ? 'public_regional' : 'private',
                    'billing_mode' => $this->delegated ? 'delegated_plus_topup' : 'self_pay',
                    'billing_profile_revision' => $this->revision, 'billing_profile_classified_at' => '2026-11-30T00:00:00Z',
                    'is_active' => true, 'ministry_id' => $this->delegated ? $this->ministry : null, 'region_id' => null, 'network_id' => null],
                '/internal/v1/jurisdictions/read' => ['authority_id' => $this->ministry, 'revision' => $this->revision],
                default => throw new \LogicException('Unexpected owner path '.$path),
            };

            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'operation_id' => $call['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $result],
            ], JSON_THROW_ON_ERROR)));
        }]);

        return new WireClient($catalog, new OwnerEndpoint('commerce', $owner, 'https://owner.test', str_repeat('x', 32)), http: $client);
    }
}
